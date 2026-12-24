<?php

declare(strict_types=1);

namespace AlexandreBulete\DddStripeBridge;

use AlexandreBulete\DddPaymentBundle\Application\Exception\InvalidNotificationException;
use AlexandreBulete\DddPaymentBundle\Application\Exception\OnlinePaymentUnavailableException;
use AlexandreBulete\DddPaymentBundle\Application\Port\CheckoutPage;
use AlexandreBulete\DddPaymentBundle\Application\Port\GatewayCapabilities;
use AlexandreBulete\DddPaymentBundle\Application\Port\IssuedRefund;
use AlexandreBulete\DddPaymentBundle\Application\Port\Notification;
use AlexandreBulete\DddPaymentBundle\Application\Port\OpenedCheckout;
use AlexandreBulete\DddPaymentBundle\Application\Port\PaymentGatewayInterface;
use AlexandreBulete\DddPaymentBundle\Application\Port\PaymentOutcome;
use AlexandreBulete\DddPaymentBundle\Application\Port\PaymentReport;
use AlexandreBulete\DddPaymentBundle\Application\Port\RefundReport;
use AlexandreBulete\DddPaymentBundle\Domain\Model\Payment;
use AlexandreBulete\DddPaymentBundle\Domain\Model\Refund;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\Buyer;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\RefundReason;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\RefundStatus;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stripe as a payment method: a Stripe Checkout page, refunds through the
 * API, the webhook checked by its signature. Plain HTTP calls, no SDK.
 *
 * Webhook events to send to /payment/stripe/webhook:
 * checkout.session.completed, checkout.session.async_payment_succeeded,
 * checkout.session.async_payment_failed, checkout.session.expired,
 * refund.created, refund.updated, refund.failed.
 */
final readonly class StripeGateway implements PaymentGatewayInterface
{
    public const string NAME = 'stripe';
    private const string API = 'https://api.stripe.com/v1';
    /** The page languages Stripe offers that a site is likely to use; any other: Stripe guesses. */
    private const array LOCALES = ['bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fil', 'fr', 'hr', 'hu', 'id', 'it', 'ja', 'ko', 'lt', 'lv', 'ms', 'mt', 'nb', 'nl', 'pl', 'pt', 'ro', 'ru', 'sk', 'sl', 'sv', 'th', 'tr', 'vi', 'zh'];

    public function __construct(
        private HttpClientInterface $http,
        private ClockInterface $clock,
        #[\SensitiveParameter]
        private string $secretKey,
        #[\SensitiveParameter]
        private string $webhookSecret,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function available(): bool
    {
        return '' !== $this->secretKey;
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(
            collectsBillingAddress: true,
            collectsTaxId: true,
            collectsPhone: true,
            refunds: true,
        );
    }

    public function open(Payment $payment, CheckoutPage $page): OpenedCheckout
    {
        if (!$this->available()) {
            throw new OnlinePaymentUnavailableException();
        }

        $metadata = ['payment_id' => (string) $payment->id, 'product' => $payment->product] + array_filter([
            'buyer_company' => $payment->buyerCompany,
            'buyer_registration_number' => $payment->buyerRegistrationNumber,
        ], static fn (?string $value): bool => null !== $value) + $payment->metadata;

        $body = [
            'mode' => 'payment',
            'locale' => self::locale($payment->locale),
            'success_url' => $page->successUrl,
            'cancel_url' => $page->cancelUrl,
            'client_reference_id' => (string) $payment->id,
            'line_items' => [[
                'quantity' => $payment->quantity,
                'price_data' => [
                    'currency' => strtolower($payment->currency),
                    'unit_amount' => $payment->unitAmount,
                    'product_data' => ['name' => $payment->label],
                ],
            ]],
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
        ];
        if (null !== $payment->buyerEmail) {
            $body['customer_email'] = $payment->buyerEmail;
        }
        if ($page->collectPhone) {
            $body['phone_number_collection'] = ['enabled' => 'true'];
        }
        if ($page->collectBillingAddress) {
            $body['billing_address_collection'] = 'required';
        }
        if ($page->collectTaxId) {
            $body['tax_id_collection'] = ['enabled' => 'true'];
        }

        $session = $this->call('POST', '/checkout/sessions', $body, (string) $payment->id);
        if (!\is_string($session['id'] ?? null) || !\is_string($session['url'] ?? null)) {
            throw new \RuntimeException('Stripe returned no payment page.');
        }

        return new OpenedCheckout($session['id'], $session['url']);
    }

    public function refund(Payment $payment, Refund $refund): IssuedRefund
    {
        $body = [
            'payment_intent' => $payment->providerPaymentReference ?? $this->paymentIntentOf($payment),
            'amount' => $refund->amount,
            'metadata' => ['refund_id' => (string) $refund->id, 'payment_id' => (string) $payment->id],
        ];
        $reason = match ($refund->reason) {
            RefundReason::Duplicate => 'duplicate',
            RefundReason::RequestedByCustomer => 'requested_by_customer',
            RefundReason::Other => null,
        };
        if (null !== $reason) {
            $body['reason'] = $reason;
        }

        $issued = $this->call('POST', '/refunds', $body, 'refund-'.$refund->id);
        if (!\is_string($issued['id'] ?? null)) {
            throw new \RuntimeException('Stripe returned no refund.');
        }

        return new IssuedRefund($issued['id'], self::refundStatus($issued['status'] ?? null));
    }

    public function read(Notification $notification): array
    {
        if (!StripeSignature::isValid($notification->body, $notification->header('Stripe-Signature') ?? '', $this->webhookSecret, $this->clock->now()->getTimestamp())) {
            throw new InvalidNotificationException('Bad or missing Stripe signature.');
        }

        $event = json_decode($notification->body, true);
        $object = \is_array($event) && \is_array($event['data'] ?? null) && \is_array($event['data']['object'] ?? null) ? $event['data']['object'] : null;
        $type = \is_array($event) && \is_string($event['type'] ?? null) ? $event['type'] : null;
        if (null === $object || null === $type || !\is_string($object['id'] ?? null)) {
            return [];
        }
        $id = $object['id'];

        $report = match ($type) {
            // A delayed method (a bank debit) completes unpaid: async_payment_succeeded follows.
            'checkout.session.completed' => \in_array($object['payment_status'] ?? null, ['paid', 'no_payment_required'], true) ? self::paid($object) : null,
            'checkout.session.async_payment_succeeded' => self::paid($object),
            'checkout.session.async_payment_failed' => new PaymentReport($id, PaymentOutcome::Failed),
            'checkout.session.expired' => new PaymentReport($id, PaymentOutcome::Expired),
            'refund.created', 'refund.updated', 'refund.failed' => self::refunded($object),
            default => null,
        };

        return null === $report ? [] : [$report];
    }

    /**
     * A payment recorded before its PaymentIntent was kept: asked to Stripe
     * from the Checkout page.
     */
    private function paymentIntentOf(Payment $payment): string
    {
        if (null === $payment->providerReference) {
            throw new \LogicException('A payment that never reached Stripe has nothing to refund.');
        }
        $session = $this->call('GET', '/checkout/sessions/'.rawurlencode($payment->providerReference));
        $intent = self::id($session['payment_intent'] ?? null);

        return $intent ?? throw new \LogicException('Stripe knows no payment for this page.');
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function call(string $method, string $path, array $body = [], ?string $idempotencyKey = null): array
    {
        if (!$this->available()) {
            throw new OnlinePaymentUnavailableException();
        }
        $options = ['auth_bearer' => $this->secretKey];
        if ([] !== $body) {
            $options['body'] = $body;
        }
        if (null !== $idempotencyKey) {
            $options['headers'] = ['Idempotency-Key' => $idempotencyKey];
        }

        return $this->http->request($method, self::API.$path, $options)->toArray();
    }

    /**
     * @param array<mixed> $session
     */
    private static function paid(array $session): PaymentReport
    {
        return new PaymentReport(
            \is_string($session['id'] ?? null) ? $session['id'] : '',
            PaymentOutcome::Paid,
            \is_int($session['amount_total'] ?? null) ? $session['amount_total'] : 0,
            self::buyer($session),
            self::id($session['payment_intent'] ?? null),
        );
    }

    /**
     * @param array<mixed> $refund
     */
    private static function refunded(array $refund): ?RefundReport
    {
        $intent = self::id($refund['payment_intent'] ?? null);
        if (null === $intent || !\is_string($refund['id'] ?? null)) {
            // A refund of a bare charge: not a Checkout payment.
            return null;
        }
        $metadata = \is_array($refund['metadata'] ?? null) ? $refund['metadata'] : [];

        return new RefundReport(
            $refund['id'],
            $intent,
            \is_int($refund['amount'] ?? null) ? $refund['amount'] : 0,
            self::refundStatus($refund['status'] ?? null),
            \is_string($metadata['refund_id'] ?? null) ? $metadata['refund_id'] : null,
        );
    }

    private static function refundStatus(mixed $status): RefundStatus
    {
        return match ($status) {
            'succeeded' => RefundStatus::Succeeded,
            'failed', 'canceled' => RefundStatus::Failed,
            default => RefundStatus::Pending,
        };
    }

    /**
     * An object Stripe gives as its id, or expanded.
     */
    private static function id(mixed $value): ?string
    {
        if (\is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @param array<mixed> $session
     */
    private static function buyer(array $session): Buyer
    {
        $details = \is_array($session['customer_details'] ?? null) ? $session['customer_details'] : [];
        $text = static fn (mixed $value): ?string => \is_string($value) && '' !== trim($value) ? $value : null;
        $address = null;
        if (\is_array($details['address'] ?? null)) {
            $a = $details['address'];
            $lines = array_filter([
                $text($a['line1'] ?? null),
                $text($a['line2'] ?? null),
                trim(($text($a['postal_code'] ?? null) ?? '').' '.($text($a['city'] ?? null) ?? '')),
                $text($a['state'] ?? null),
                $text($a['country'] ?? null),
            ], static fn (?string $line): bool => null !== $line && '' !== $line);
            $address = [] === $lines ? null : implode("\n", $lines);
        }

        return new Buyer(
            $text($details['email'] ?? null),
            $text($details['name'] ?? null),
            $address,
            $text($details['business_name'] ?? null),
        );
    }

    private static function locale(string $locale): string
    {
        $language = strtolower(explode('_', str_replace('-', '_', $locale))[0]);

        return \in_array($language, self::LOCALES, true) ? $language : 'auto';
    }
}
