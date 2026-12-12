<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Compat;

use Mondu\MonduPayment\Components\Checkout\Decorator\CachedPaymentMethodRouteDecorator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The one place where service wiring differs between Shopware 6.6 and 6.7.
 *
 * Shopware 6.6 wraps PaymentMethodRoute in CachedPaymentMethodRoute; decorating the inner route
 * there would put the Mondu filter result into the shared cache. 6.7 has no cached route.
 */
class ShopwareCompatPass implements CompilerPassInterface
{
    private const CACHED_ROUTE = 'Shopware\Core\Checkout\Payment\SalesChannel\CachedPaymentMethodRoute';

    public function process(ContainerBuilder $container): void
    {
        if ($container->has(self::CACHED_ROUTE) && $container->hasDefinition(CachedPaymentMethodRouteDecorator::class)) {
            $container->getDefinition(CachedPaymentMethodRouteDecorator::class)
                ->setDecoratedService(self::CACHED_ROUTE);
        }
    }
}
