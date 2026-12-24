<?php

declare(strict_types=1);

use AlexandreBulete\DddStripeBridge\StripeGateway;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * The gateway joins the payment methods by autoconfiguration
 * (ddd-payment-bundle tags every PaymentGatewayInterface).
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(StripeGateway::class)
            ->autowire()
            ->autoconfigure()
            ->arg('$secretKey', '%stripe.secret_key%')
            ->arg('$webhookSecret', '%stripe.webhook_secret%');
};
