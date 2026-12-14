<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\MonduApi\Service;

use Mondu\MonduPayment\Components\Order\Model\OrderDataEntity;
use Mondu\MonduPayment\Components\PaymentMethod\Util\MethodHelper;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

class MonduOperationService
{
    public function __construct(
        private readonly MonduClient $monduClient,
        private readonly EntityRepository $orderDataRepository,
        private readonly CacheItemPoolInterface $cache
    ) {}

    public function syncOrder(OrderDataEntity $orderData, Context $context, $salesChannelId = null)
    {
        $order = $this->monduClient->setSalesChannelId($salesChannelId)->getMonduOrder($orderData->getReferenceId());

        // Mondu did not answer: keep the state we know rather than writing an empty one.
        if (!isset($order['state'])) {
            return $orderData->getOrderState();
        }

        $this->orderDataRepository->update([
            [
                OrderDataEntity::FIELD_ID => $orderData->getId(),
                OrderDataEntity::FIELD_VIBAN => null,
                OrderDataEntity::FIELD_ORDER_STATE => $order['state'],
            ]
        ], $context);

        return $order['state'];
    }

    public function getAllowedPaymentMethods($salesChannelId = null): array
    {
        // Sales channels may use their own API token, so each one caches its own list.
        $cacheItem = $this->cache->getItem('mondu_payment_methods_' . ($salesChannelId ?: 'default'));
        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $paymentMethods = $this->monduClient->setSalesChannelId($salesChannelId)->getPaymentMethods();
        if($paymentMethods) {
            $result = [];

            foreach ($paymentMethods['payment_methods'] as $value) {
                $result[] = $value['identifier'];
            }
        } else {
            $result = MethodHelper::MONDU_PAYMENT_METHODS;
        }

        $cacheItem->set($result);
        $cacheItem->expiresAfter(3600);
        $this->cache->save($cacheItem);
        $this->cache->commit();

        return $result;
    }
}
