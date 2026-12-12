<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Compat;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Feature;

final class OrderTransactions
{
    public static function primary(OrderEntity $order): ?OrderTransactionEntity
    {
        if (method_exists($order, 'getPrimaryOrderTransaction') && Feature::isActive('v6.8.0.0')) {
            return $order->getPrimaryOrderTransaction();
        }

        return $order->getTransactions()?->last();
    }
}
