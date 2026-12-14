<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Tests\Checkout;

use Mondu\MonduPayment\Components\Checkout\Service\HostedCheckoutFinalizer;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Mondu\MonduPayment\Components\Order\Model\OrderDataEntity;
use Mondu\MonduPayment\Components\PaymentMethod\PaymentHandler\MonduHandler;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The buyer's return to the shop and the order/authorized webhook finalize the same order.
 * Whoever comes second must find the work done and not confirm the order again.
 */
class HostedCheckoutFinalizerTest extends TestCase
{
    private const ORDER = 'order-1';
    private const TRANSACTION = 'transaction-1';
    private const UUID = 'mondu-uuid-1';

    private MonduClient&MockObject $monduClient;
    private OrderTransactionStateHandler&MockObject $stateHandler;
    private EntityRepository&MockObject $orderData;

    public function testConfirmsStoresTheOrderDataAndSetsThePaymentState(): void
    {
        $finalizer = $this->finalizer([$this->row(false)]);

        $this->monduClient->expects(static::once())->method('confirmOrder')
            ->with(self::UUID, ['external_reference_id' => '10001'])
            ->willReturn('confirmed');
        $this->monduClient->expects(static::once())->method('updateExternalInfo')
            ->with(self::UUID, ['external_reference_id' => '10001']);
        $this->monduClient->method('getMonduOrder')->willReturn($this->monduOrder('confirmed'));

        $this->orderData->expects(static::once())->method('upsert')->with(static::callback(
            static fn (array $data): bool => $data[0][OrderDataEntity::FIELD_ORDER_ID] === self::ORDER
                && $data[0][OrderDataEntity::FIELD_REFERENCE_ID] === self::UUID
                && $data[0][OrderDataEntity::FIELD_ORDER_STATE] === 'confirmed'
                && $data[0][OrderDataEntity::FIELD_IS_SUCCESSFUL] === true
        ));
        $this->stateHandler->expects(static::once())->method('paid')->with(self::TRANSACTION);

        static::assertTrue($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testAnOrderUnderReviewGoesToUnconfirmed(): void
    {
        $finalizer = $this->finalizer([$this->row(false)]);

        $this->monduClient->method('confirmOrder')->willReturn('pending');
        $this->monduClient->method('getMonduOrder')->willReturn($this->monduOrder('pending'));

        $this->stateHandler->expects(static::once())->method('processUnconfirmed')->with(self::TRANSACTION);
        $this->stateHandler->expects(static::never())->method('paid');

        static::assertTrue($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testAFinalizedOrderIsNotConfirmedAgain(): void
    {
        $finalizer = $this->finalizer([$this->row(false), $this->row(true)]);

        $this->monduClient->expects(static::never())->method('confirmOrder');
        $this->monduClient->expects(static::never())->method('updateExternalInfo');
        $this->orderData->expects(static::never())->method('upsert');
        $this->stateHandler->expects(static::never())->method('paid');

        static::assertTrue($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testAnOrderMonduDoesNotConfirmIsNotFinalized(): void
    {
        $finalizer = $this->finalizer([$this->row(false)]);

        $this->monduClient->method('confirmOrder')->willReturn(null);
        $this->monduClient->method('getMonduOrder')->willReturn($this->monduOrder('authorized'));

        $this->monduClient->expects(static::never())->method('updateExternalInfo');
        $this->orderData->expects(static::never())->method('upsert');
        $this->stateHandler->expects(static::never())->method('paid');

        static::assertFalse($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testAnOrderConfirmedBeforeIsFinalizedFromItsStateInMondu(): void
    {
        $finalizer = $this->finalizer([$this->row(false)]);

        // Mondu refuses a second confirm, and the payment state is set already.
        $this->monduClient->method('confirmOrder')->willReturn(null);
        $this->monduClient->method('getMonduOrder')->willReturn($this->monduOrder('confirmed'));
        $this->stateHandler->method('paid')
            ->willThrowException(new \RuntimeException('Illegal transition "paid" from state "paid".'));

        $this->orderData->expects(static::once())->method('upsert');

        static::assertTrue($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testAnOrderIsNotFinalizedWithAMonduOrderOfAnotherOrder(): void
    {
        // The Shopware order went to Mondu as another Mondu order.
        $finalizer = $this->finalizer([['orderId' => self::ORDER, 'referenceId' => 'mondu-uuid-2', 'successful' => false]]);

        $this->monduClient->expects(static::never())->method('confirmOrder');
        $this->orderData->expects(static::never())->method('upsert');
        $this->stateHandler->expects(static::never())->method('paid');

        static::assertFalse($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testWithoutStoredDataTheStateInMonduIsNotReadBack(): void
    {
        // Storing the data failed when the buyer was sent to Mondu.
        $finalizer = $this->finalizer([]);

        $this->monduClient->method('confirmOrder')->willReturn(null);
        $this->monduClient->expects(static::never())->method('getMonduOrder');
        $this->orderData->expects(static::never())->method('upsert');
        $this->stateHandler->expects(static::never())->method('paid');

        static::assertFalse($finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext()));
    }

    public function testAnIllegalTransitionAfterAFreshConfirmIsNotHidden(): void
    {
        $finalizer = $this->finalizer([$this->row(false)]);

        $this->monduClient->method('confirmOrder')->willReturn('confirmed');
        $this->monduClient->method('getMonduOrder')->willReturn($this->monduOrder('confirmed'));
        $this->stateHandler->method('paid')
            ->willThrowException(new \RuntimeException('Illegal transition "paid" from state "cancelled".'));

        $this->expectException(\RuntimeException::class);
        $finalizer->finalize($this->transaction(), self::UUID, Context::createDefaultContext());
    }

    /**
     * @param list<array{orderId: string, referenceId: string, successful: bool}> $rows
     */
    private function finalizer(array $rows): HostedCheckoutFinalizer
    {
        $this->monduClient = $this->createMock(MonduClient::class);
        $this->monduClient->method('setSalesChannelId')->willReturnSelf();

        $this->stateHandler = $this->createMock(OrderTransactionStateHandler::class);

        $config = $this->createMock(ConfigService::class);
        $config->method('setSalesChannelId')->willReturnSelf();
        $config->method('isExtendedLogsEnabled')->willReturn(false);
        $config->method('orderTransactionState')->willReturn('paid');

        $this->orderData = $this->createMock(EntityRepository::class);
        $this->orderData->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($rows): IdSearchResult {
                $ids = [];
                foreach ($rows as $index => $row) {
                    foreach ($criteria->getFilters() as $filter) {
                        if ($filter instanceof EqualsFilter && $row[$filter->getField()] !== $filter->getValue()) {
                            continue 2;
                        }
                        if (!$filter instanceof EqualsFilter) {
                            // The clean-up of earlier attempts finds nothing here.
                            continue 2;
                        }
                    }
                    $ids['row-' . $index] = ['primaryKey' => 'row-' . $index, 'data' => []];
                }

                return new IdSearchResult(count($ids), $ids, $criteria, $context);
            }
        );

        return new HostedCheckoutFinalizer(
            $this->monduClient,
            $this->orderData,
            $this->stateHandler,
            $config,
            new LockFactory(new InMemoryStore()),
            new NullLogger()
        );
    }

    /**
     * @return array{orderId: string, referenceId: string, successful: bool}
     */
    private function row(bool $successful): array
    {
        return ['orderId' => self::ORDER, 'referenceId' => self::UUID, 'successful' => $successful];
    }

    private function monduOrder(string $state): array
    {
        return [
            'uuid' => self::UUID,
            'state' => $state,
            'bank_account' => ['iban' => 'DE00123'],
            'authorized_net_term' => 30,
            'external_reference_id' => '10001',
        ];
    }

    private function transaction(): OrderTransactionEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER);
        $order->setVersionId('version-1');
        $order->setOrderNumber('10001');
        $order->setSalesChannelId('sales-channel-1');

        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId('payment-method-1');
        $paymentMethod->setHandlerIdentifier(MonduHandler::class);

        $transaction = new OrderTransactionEntity();
        $transaction->setId(self::TRANSACTION);
        $transaction->setOrder($order);
        $transaction->setPaymentMethod($paymentMethod);

        return $transaction;
    }
}
