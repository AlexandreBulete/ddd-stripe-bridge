<?php

declare(strict_types=1);

namespace AlexandreBulete\DddStripeBridge\Tests;

use AlexandreBulete\DddFoundation\Domain\ValueObject\LocaleVO;
use AlexandreBulete\DddPaymentBundle\Application\Exception\InvalidNotificationException;
use AlexandreBulete\DddPaymentBundle\Application\Port\CheckoutPage;
use AlexandreBulete\DddPaymentBundle\Application\Port\Notification;
use AlexandreBulete\DddPaymentBundle\Application\Port\PaymentOutcome;
use AlexandreBulete\DddPaymentBundle\Application\Port\PaymentReport;
use AlexandreBulete\DddPaymentBundle\Application\Port\RefundReport;
use AlexandreBulete\DddPaymentBundle\Domain\Model\Payment;
use AlexandreBulete\DddPaymentBundle\Domain\Model\Refund;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\Buyer;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\PaymentId;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\Purchase;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\RefundId;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\RefundReason;
use AlexandreBulete\DddPaymentBundle\Domain\ValueObject\RefundStatus;
use AlexandreBulete\DddStripeBridge\StripeGateway;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StripeGatewayTest extends TestCase
{
    private const string SECRET = 'whsec_test';
    private const int NOW = 1_800_000_000;

    /** @var list<array{method: string, url: string, body: string, headers: list<string>}> */
    private array $requests = [];

    #[Test]
    public function without_a_secret_key_stripe_is_not_offered(): void
    {
        self::assertFalse($this->gateway([], secretKey: '')->available());
        self::assertTrue($this->gateway([])->available());
    }

    #[Test]
    public function a_payment_page_is_opened_at_the_site_s_price_once_per_payment(): void
    {
        $payment = self::payment();
        $opened = $this->gateway([['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']])
            ->open($payment, new CheckoutPage('https://example.com/thanks', 'https://example.com/back', collectBillingAddress: true, collectTaxId: true));

        self::assertSame('cs_test_1', $opened->reference);
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $opened->url);
        $request = $this->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.stripe.com/v1/checkout/sessions', $request['url']);
        parse_str($request['body'], $body);
        self::assertSame('49000', self::at($body, 'line_items', '0', 'price_data', 'unit_amount'));
        self::assertSame('eur', self::at($body, 'line_items', '0', 'price_data', 'currency'));
        self::assertSame('required', $body['billing_address_collection'] ?? null);
        self::assertSame('fr', $body['locale'] ?? null);
        self::assertSame((string) $payment->id, self::at($body, 'metadata', 'payment_id'));
        self::assertContains('Idempotency-Key: '.$payment->id, $request['headers']);
    }

    #[Test]
    public function a_refund_gives_back_the_payment_intent_s_money_once_per_refund(): void
    {
        $payment = self::paidPayment('pi_1');
        $refund = Refund::request(RefundId::generate(), $payment, 49000, RefundReason::Duplicate, null, new \DateTimeImmutable());

        $issued = $this->gateway([['id' => 're_1', 'status' => 'succeeded']])->refund($payment, $refund);

        self::assertSame('re_1', $issued->reference);
        self::assertSame(RefundStatus::Succeeded, $issued->status);
        $request = $this->requests[0];
        self::assertSame('https://api.stripe.com/v1/refunds', $request['url']);
        parse_str($request['body'], $body);
        self::assertSame('pi_1', $body['payment_intent'] ?? null);
        self::assertSame('49000', $body['amount'] ?? null);
        self::assertSame('duplicate', $body['reason'] ?? null);
        self::assertSame((string) $refund->id, self::at($body, 'metadata', 'refund_id'));
        self::assertContains('Idempotency-Key: refund-'.$refund->id, $request['headers']);
    }

    #[Test]
    public function a_payment_recorded_without_its_payment_intent_asks_stripe_for_it(): void
    {
        $payment = self::paidPayment(null);
        $refund = Refund::request(RefundId::generate(), $payment, 1000, RefundReason::Other, null, new \DateTimeImmutable());

        $issued = $this->gateway([['id' => 'cs_test_1', 'payment_intent' => 'pi_9'], ['id' => 're_2', 'status' => 'pending']])->refund($payment, $refund);

        self::assertSame(RefundStatus::Pending, $issued->status);
        self::assertSame('GET', $this->requests[0]['method']);
        self::assertSame('https://api.stripe.com/v1/checkout/sessions/cs_test_1', $this->requests[0]['url']);
        parse_str($this->requests[1]['body'], $body);
        self::assertSame('pi_9', $body['payment_intent'] ?? null);
        self::assertArrayNotHasKey('reason', $body);
    }

    #[Test]
    public function an_unsigned_notification_is_refused(): void
    {
        $this->expectException(InvalidNotificationException::class);

        $this->gateway([])->read(new Notification('{"type":"checkout.session.completed"}', ['stripe-signature' => 't=1,v1=bad']));
    }

    #[Test]
    public function a_paid_checkout_reports_the_money_the_buyer_and_the_payment_intent(): void
    {
        $reports = $this->gateway([])->read(self::signed([
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_1',
                'payment_status' => 'paid',
                'amount_total' => 49000,
                'payment_intent' => 'pi_1',
                'customer_details' => ['email' => 'jo@example.com', 'name' => 'Jo', 'address' => ['line1' => '1 rue de la Paix', 'postal_code' => '75002', 'city' => 'Paris', 'country' => 'FR']],
            ]],
        ]));

        self::assertCount(1, $reports);
        $report = $reports[0];
        self::assertInstanceOf(PaymentReport::class, $report);
        self::assertSame(PaymentOutcome::Paid, $report->outcome);
        self::assertSame('cs_test_1', $report->reference);
        self::assertSame(49000, $report->amount);
        self::assertSame('pi_1', $report->paymentReference);
        $buyer = $report->buyer;
        self::assertNotNull($buyer);
        self::assertSame('jo@example.com', $buyer->email);
        self::assertSame("1 rue de la Paix\n75002 Paris\nFR", $buyer->address);
    }

    #[Test]
    public function an_unpaid_completed_checkout_waits_for_its_delayed_payment(): void
    {
        self::assertSame([], $this->gateway([])->read(self::signed([
            'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => 'cs_test_1', 'payment_status' => 'unpaid']],
        ])));
    }

    #[Test]
    public function an_expired_checkout_is_reported_expired(): void
    {
        $reports = $this->gateway([])->read(self::signed(['type' => 'checkout.session.expired', 'data' => ['object' => ['id' => 'cs_test_1']]]));

        self::assertInstanceOf(PaymentReport::class, $reports[0]);
        self::assertSame(PaymentOutcome::Expired, $reports[0]->outcome);
    }

    #[Test]
    public function a_refund_event_reports_the_refund_with_the_site_s_id(): void
    {
        $reports = $this->gateway([])->read(self::signed([
            'type' => 'refund.updated',
            'data' => ['object' => ['id' => 're_1', 'amount' => 1000, 'status' => 'failed', 'payment_intent' => 'pi_1', 'metadata' => ['refund_id' => 'abc']]],
        ]));

        $report = $reports[0];
        self::assertInstanceOf(RefundReport::class, $report);
        self::assertSame('re_1', $report->reference);
        self::assertSame('pi_1', $report->paymentReference);
        self::assertSame(1000, $report->amount);
        self::assertSame(RefundStatus::Failed, $report->status);
        self::assertSame('abc', $report->refundId);
    }

    #[Test]
    public function a_refund_made_in_the_dashboard_is_reported_without_a_site_id(): void
    {
        $reports = $this->gateway([])->read(self::signed([
            'type' => 'refund.created',
            'data' => ['object' => ['id' => 're_2', 'amount' => 500, 'status' => 'succeeded', 'payment_intent' => 'pi_1', 'metadata' => []]],
        ]));

        self::assertInstanceOf(RefundReport::class, $reports[0]);
        self::assertNull($reports[0]->refundId);
        self::assertSame(RefundStatus::Succeeded, $reports[0]->status);
    }

    #[Test]
    public function another_event_is_ignored(): void
    {
        self::assertSame([], $this->gateway([])->read(self::signed(['type' => 'customer.created', 'data' => ['object' => ['id' => 'cus_1']]])));
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function gateway(array $responses, string $secretKey = 'sk_test_x'): StripeGateway
    {
        $this->requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $body = $options['body'] ?? '';
            $headers = $options['headers'] ?? [];
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'body' => \is_string($body) ? $body : '',
                'headers' => array_values(array_filter(\is_array($headers) ? $headers : [], 'is_string')),
            ];

            return new MockResponse((string) json_encode(array_shift($responses) ?? []));
        });
        $clock = new class(self::NOW) implements ClockInterface {
            public function __construct(private int $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@'.$this->now);
            }
        };

        return new StripeGateway($http, $clock, $secretKey, self::SECRET);
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function signed(array $event): Notification
    {
        $payload = (string) json_encode($event);
        $signature = hash_hmac('sha256', self::NOW.'.'.$payload, self::SECRET);

        return new Notification($payload, ['stripe-signature' => 't='.self::NOW.',v1='.$signature]);
    }

    /**
     * @param array<mixed> $data
     */
    private static function at(array $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    private static function payment(): Payment
    {
        return Payment::start(PaymentId::generate(), new Purchase('diagnosis', 'Diagnosis', 49000), Buyer::unknown(), LocaleVO::fromString('fr'), [], new \DateTimeImmutable());
    }

    private static function paidPayment(?string $paymentIntent): Payment
    {
        $payment = self::payment();
        $payment->openedAt(StripeGateway::NAME, 'cs_test_1');
        $payment->markPaid(49000, Buyer::unknown(), new \DateTimeImmutable(), $paymentIntent);

        return $payment;
    }
}
