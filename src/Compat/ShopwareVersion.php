<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Compat;

use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ShopwareVersion
{
    public static function isBelow67(ContainerBuilder $container): bool
    {
        return version_compare((string) $container->getParameter('kernel.shopware_version'), '6.7.0', '<');
    }

    public static function isAtLeast(ContainerBuilder $container, string $version): bool
    {
        return version_compare((string) $container->getParameter('kernel.shopware_version'), $version, '>=');
    }
}
