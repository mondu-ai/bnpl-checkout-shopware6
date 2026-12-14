<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\Checkout\Service;

use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Mondu\MonduPayment\Components\Order\Model\OrderDataEntity;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Symfony\Component\Lock\LockFactory;

/**
 * Finalizes a storefront order the buyer paid on the Mondu hosted checkout: confirms it in
 * Mondu with the order number, stores the Mondu order data and sets the payment state.
 *
 * Two callers reach it for the same order: the buyer's return to the shop and the
 * order/authorized webhook, which also covers a buyer who never returns. The lock per
 * Mondu order makes them run one after the other, and the second one finds the work done.
 */
class HostedCheckoutFinalizer
{
    public const STATE_CONFIRMED = 'confirmed';
    public const STATE_PENDING = 'pending';

    private const ORDER_TRANSACTION_STATE_AUTHORIZED = 'authorized';
    private const PAY_NOW_HANDLER = 'MonduPayNowHandler';
    private const LOCK_TTL_SECONDS = 60;

    public function __construct(
        private readonly MonduClient $monduClient,
        private readonly EntityRepository $orderDataRepository,
        private readonly OrderTransactionStateHandler $transactionStateHandler,
        private readonly ConfigService $configService,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * @param OrderTransactionEntity $orderTransaction Loaded with its order and payment method.
     *
     * @return bool False when Mondu did not confirm the order.
     */
    public function finalize(OrderTransactionEntity $orderTransaction, string $monduUuid, Context $context): bool
    {
        $lock = $this->lockFactory->createLock('mondu-hosted-checkout-' . $monduUuid, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            return $this->finalizeLocked($orderTransaction, $monduUuid, $context);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether this Mondu order was already finalized for the given Shopware order.
     */
    public function isFinalized(string $orderId, string $monduUuid, Context $context): bool
    {
        return $this->hasOrderData($orderId, $monduUuid, true, $context);
    }

    /**
     * Stores the Mondu order data of a finalized order and drops the data of earlier attempts.
     */
    public function storeOrderData(OrderEntity $order, string $transactionId, string $monduUuid, Context $context): void
    {
        $monduOrder = $this->monduClient->setSalesChannelId($order->getSalesChannelId())->getMonduOrder($monduUuid);

        if (!$monduOrder) {
            throw PaymentException::asyncProcessInterrupted($transactionId, 'Could not fetch Mondu Order.');
        }

        $this->orderDataRepository->upsert([
            [
                OrderDataEntity::FIELD_ORDER_ID => $order->getId(),
                OrderDataEntity::FIELD_ORDER_VERSION_ID => $order->getVersionId(),
                OrderDataEntity::FIELD_REFERENCE_ID => $monduOrder['uuid'],
                OrderDataEntity::FIELD_ORDER_STATE => $monduOrder['state'],
                OrderDataEntity::FIELD_VIBAN => $monduOrder['bank_account']['iban'],
                OrderDataEntity::FIELD_DURATION => $monduOrder['authorized_net_term'],
                OrderDataEntity::FIELD_EXTERNAL_REFERENCE_ID => $monduOrder['external_reference_id'] ?? null,
                OrderDataEntity::FIELD_IS_SUCCESSFUL => true,
            ]
        ], $context);

        $this->deleteStaleOrderData($order->getId(), $monduOrder['uuid'], $context);
    }

    private function finalizeLocked(OrderTransactionEntity $orderTransaction, string $monduUuid, Context $context): bool
    {
        $order = $orderTransaction->getOrder();
        $transactionId = $orderTransaction->getId();
        $salesChannelId = $order->getSalesChannelId();
        $extendedLogs = $this->configService->setSalesChannelId($salesChannelId)->isExtendedLogsEnabled();

        if ($this->isFinalized($order->getId(), $monduUuid, $context)) {
            if ($extendedLogs) {
                $this->logger->info('mondu.INFO: Order is already finalized, nothing to do', [
                    'order_number' => $order->getOrderNumber(),
                    'order_uuid' => $monduUuid,
                ]);
            }

            return true;
        }

        // The Mondu order is stored with the Shopware order when the buyer is sent to Mondu.
        // An order that has such data is finalized only with one of its own Mondu orders.
        $isOwnMonduOrder = $this->hasOrderData($order->getId(), $monduUuid, false, $context);
        if (!$isOwnMonduOrder && $this->hasOrderData($order->getId(), null, false, $context)) {
            $this->logger->error('mondu.ERROR: Mondu order does not belong to the order', [
                'order_number' => $order->getOrderNumber(),
                'order_uuid' => $monduUuid,
            ]);

            return false;
        }

        $client = $this->monduClient->setSalesChannelId($salesChannelId);
        $reference = ['external_reference_id' => $order->getOrderNumber()];

        $state = $client->confirmOrder($monduUuid, $reference);

        // A confirm whose answer was lost leaves the order confirmed in Mondu, so the state is
        // read back before giving up.
        $confirmedBefore = false;
        if (!$this->isConfirmed($state) && $isOwnMonduOrder) {
            $state = $client->getMonduOrder($monduUuid)['state'] ?? $state;
            $confirmedBefore = $this->isConfirmed($state);
        }

        if (!$this->isConfirmed($state)) {
            $this->logger->error('mondu.ERROR: Order confirmation failed', [
                'order_number' => $order->getOrderNumber(),
                'order_uuid' => $monduUuid,
                'confirmResponseState' => $state,
                'expected' => 'confirmed or pending'
            ]);

            return false;
        }

        $client->updateExternalInfo($monduUuid, $reference);

        $this->storeOrderData($order, $transactionId, $monduUuid, $context);

        $this->applyTransactionState($orderTransaction, (string) $state, $context, $extendedLogs, $confirmedBefore);

        return true;
    }

    private function applyTransactionState(
        OrderTransactionEntity $orderTransaction,
        string $monduState,
        Context $context,
        bool $extendedLogs,
        bool $confirmedBefore
    ): void {
        $order = $orderTransaction->getOrder();
        $transactionId = $orderTransaction->getId();

        $orderTransactionState = $this->configService
            ->setSalesChannelId($order->getSalesChannelId())
            ->orderTransactionState();

        $paymentHandlerIdentifier = $orderTransaction->getPaymentMethod()?->getHandlerIdentifier() ?? '';
        $isPayNow = str_contains($paymentHandlerIdentifier, self::PAY_NOW_HANDLER);

        try {
            if ($monduState === self::STATE_PENDING) {
                // Mondu reviews the order: always "Unconfirmed", whatever state is configured.
                if ($extendedLogs) {
                    $this->logger->info('mondu.INFO: Mondu returned pending - setting to processUnconfirmed', [
                        'order_number' => $order->getOrderNumber(),
                        'confirmResponseState' => $monduState,
                        'orderTransactionState' => $orderTransactionState,
                        'isPayNow' => $isPayNow
                    ]);
                }
                $this->transactionStateHandler->processUnconfirmed($transactionId, $context);
            } elseif ($isPayNow) {
                if ($extendedLogs) {
                    $this->logger->info('mondu.INFO: Pay Now with confirmed - setting to paid', [
                        'order_number' => $order->getOrderNumber(),
                        'confirmResponseState' => $monduState
                    ]);
                }
                $this->transactionStateHandler->paid($transactionId, $context);
            } elseif ($orderTransactionState == self::ORDER_TRANSACTION_STATE_AUTHORIZED) {
                $this->transactionStateHandler->authorize($transactionId, $context);
            } else {
                $this->transactionStateHandler->paid($transactionId, $context);
            }
        } catch (\Throwable $e) {
            if ($confirmedBefore && stripos($e->getMessage(), 'Illegal transition') !== false) {
                // The run that confirmed the order before has set the payment state already.
                $this->logger->warning('mondu.WARNING: Payment state was already set for the confirmed order', [
                    'order_number' => $order->getOrderNumber(),
                    'error' => $e->getMessage()
                ]);
            } elseif (strpos($e->getMessage(), 'cannot be edited') !== false ||
                strpos($e->getMessage(), 'was cancelled') !== false) {
                $this->logger->warning('mondu.WARNING: Order was cancelled during transaction state change, this should not affect the customer', [
                    'order_id' => $order->getId(),
                    'order_number' => $order->getOrderNumber(),
                    'error' => $e->getMessage()
                ]);
            } else {
                throw $e;
            }
        }
    }

    private function isConfirmed(?string $state): bool
    {
        return in_array($state, [self::STATE_CONFIRMED, self::STATE_PENDING], true);
    }

    /**
     * @param string|null $monduUuid Null for the data of any Mondu order of the Shopware order.
     */
    private function hasOrderData(string $orderId, ?string $monduUuid, bool $successfulOnly, Context $context): bool
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $orderId));
        if ($monduUuid !== null) {
            $criteria->addFilter(new EqualsFilter('referenceId', $monduUuid));
        }
        if ($successfulOnly) {
            $criteria->addFilter(new EqualsFilter('successful', true));
        }
        $criteria->setLimit(1);

        return $this->orderDataRepository->searchIds($criteria, $context)->firstId() !== null;
    }

    private function deleteStaleOrderData(string $orderId, string $activeReferenceId, Context $context): void
    {
        try {
            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter('orderId', $orderId));
            $criteria->addFilter(new EqualsFilter('successful', false));
            $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [
                new EqualsFilter('referenceId', $activeReferenceId),
            ]));

            $ids = $this->orderDataRepository->searchIds($criteria, $context)->getIds();

            if (empty($ids)) {
                return;
            }

            $this->orderDataRepository->delete(array_map(fn ($id) => ['id' => $id], $ids), $context);

            if ($this->configService->isExtendedLogsEnabled()) {
                $this->logger->info('mondu.INFO: Deleted stale order data entries', [
                    'order_id' => $orderId,
                    'active_reference_id' => $activeReferenceId,
                    'deleted_count' => count($ids),
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('mondu.WARNING: Failed to delete stale order data', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
