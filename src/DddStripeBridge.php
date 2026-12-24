<?php

declare(strict_types=1);

namespace AlexandreBulete\DddStripeBridge;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Stripe as a payment method of ddd-payment-bundle. Without a secret key the
 * method is unavailable: the site does not offer it, and boots all the same.
 *
 * @phpstan-type StripeConfig array{secret_key: string, webhook_secret: string}
 */
final class DddStripeBridge extends AbstractBundle
{
    protected string $extensionAlias = 'stripe';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('secret_key')
                    ->defaultValue('%env(STRIPE_SECRET_KEY)%')
                    ->info('The Stripe secret key (sk_live_…, sk_test_…), or a restricted key allowed Checkout Sessions and Refunds. Empty: Stripe is not offered.')
                ->end()
                ->scalarNode('webhook_secret')
                    ->defaultValue('%env(STRIPE_WEBHOOK_SECRET)%')
                    ->info('The signing secret of the webhook endpoint /payment/stripe/webhook (whsec_…). Empty: every notification is refused.')
                ->end()
            ->end();
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var StripeConfig $config */
        $config = $config;
        // Unset in the environment: Stripe is not offered, rather than a boot failure.
        foreach (['STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET'] as $variable) {
            if (!$builder->hasParameter('env('.$variable.')')) {
                $builder->setParameter('env('.$variable.')', '');
            }
        }
        $builder->setParameter('stripe.secret_key', $config['secret_key']);
        $builder->setParameter('stripe.webhook_secret', $config['webhook_secret']);

        $container->import($this->getPath().'/config/services.php');
    }
}
