<?php declare(strict_types=1);

namespace Mondu\MonduPayment\Components\PaymentMethod\PaymentHandler;

use Shopware\Core\Checkout\Payment\PaymentException;
use Mondu\MonduPayment\Components\Order\Model\OrderDataEntity;
use Mondu\MonduPayment\Components\Events\MonduOrderCancelledEvent;
use Mondu\MonduPayment\Components\Events\MonduOrderDeclinedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Mondu\MonduPayment\Services\OrderServices\AbstractOrderLinesService;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Mondu\MonduPayment\Components\Checkout\Service\NetTermOfferService;
use Mondu\MonduPayment\Components\PaymentMethod\Util\MethodHelper;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Framework\Context;
use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Psr\Log\LoggerInterface;
use Mondu\MonduPayment\Util\AddressLines;
use Mondu\MonduPayment\Components\AsyncOrder\AsyncOrderStates;

class MonduHandler extends AbstractPaymentHandler
{
    const PAYMENT_STATE_SUCCESS = 'success';
    const RESPONSE_STATE_CONFIRMED = 'confirmed';
    const RESPONSE_STATE_PENDING = 'pending';
    const ORDER_TRANSACTION_STATE_PAID = 'paid';
    const ORDER_TRANSACTION_STATE_AUTHORIZED = 'authorized';

    /**
     * Languages the Mondu hosted checkout is translated into. Sending anything else makes the API
     * fall back to English, which is worse than sending nothing: without the field the API derives
     * the language from the billing country instead, and that mapping covers more languages.
     */
    const SUPPORTED_LANGUAGES = ['de', 'en', 'nl', 'fr', 'el'];

    /**
     * Checkout form field carrying the net term the buyer picked.
     */
    public const NET_TERM_FIELD = 'monduNetTerm';

    public function __construct(
        private readonly OrderTransactionStateHandler $transactionStateHandler,
        private readonly MonduClient $monduClient,
        private readonly EntityRepository $productRepository,
        private readonly EntityRepository $orderDataRepository,
        private readonly ConfigService $configService,
        private readonly AbstractOrderLinesService $orderLinesService,
        private readonly EntityRepository $orderRepository,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly NetTermOfferService $netTermOfferService,
        private readonly ?BuyerOnboardingService $buyerOnboardingService = null
    ) {}

    public function supports(
        PaymentHandlerType $type,
        string $paymentMethodId,
        Context $context
    ): bool {
        return false;
    }

    public function pay(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
        ?Struct $validateStruct
    ): ?RedirectResponse {
        try {
            $redirectUrl = $this->createOrder($transaction, $context, $request->request->get(self::NET_TERM_FIELD));
        } catch (\Exception $e) {
            throw PaymentException::asyncProcessInterrupted(
                $transaction->getOrderTransactionId(),
                'An error occurred during the communication with external payment gateway' . PHP_EOL . $e->getMessage()
            );
        }

        return new RedirectResponse($redirectUrl);
    }

    public function finalize(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context
    ): void {
        $transactionId = $transaction->getOrderTransactionId();
        $paymentState = $request->query->getAlpha('payment');
        $order = null;

        try {
            $orderTransaction = $this->getOrderTransaction($transactionId, $context);
            $order = $orderTransaction->getOrder();
            $salesChannelId = $order->getSalesChannelId();

            if ($this->configService->setSalesChannelId($salesChannelId)->isExtendedLogsEnabled()) {
                $this->logger->info('mondu.INFO: finalize() called with paymentState', [
                    'paymentState' => $paymentState,
                    'order_id' => $order->getId(),
                    'order_number' => $order->getOrderNumber(),
                    'transaction_id' => $transactionId,
                    'all_query_params' => $request->query->all()
                ]);
            }

            if ($paymentState === self::PAYMENT_STATE_SUCCESS) {
                $paymentOrderUuid = $request->query->get('order_uuid');

                $confirmResponseState = $this->monduClient->setSalesChannelId($salesChannelId)->confirmOrder(
                    $paymentOrderUuid,
                    ['external_reference_id' => $order->getOrderNumber()]
                );

                if (!$this->isOrderConfirmed($confirmResponseState)) {
                    $this->logger->error('mondu.ERROR: Order confirmation failed', [
                        'order_number' => $order->getOrderNumber(),
                        'order_uuid' => $paymentOrderUuid,
                        'confirmResponseState' => $confirmResponseState,
                        'expected' => 'confirmed or pending'
                    ]);

                    throw PaymentException::customerCanceled(
                        $transactionId,
                        'Order not confirmed.'
                    );
                }

                $this->monduClient
                     ->setSalesChannelId($salesChannelId)
                     ->updateExternalInfo(
                         $paymentOrderUuid,
                         ['external_reference_id' => $order->getOrderNumber()]
                     );

                $this->createLocalOrder($transaction, $paymentOrderUuid, $context);

                $orderTransactionState = $this->configService->setSalesChannelId($salesChannelId)->orderTransactionState();

                $paymentMethod = $orderTransaction->getPaymentMethod();
                $paymentHandlerIdentifier = $paymentMethod ? $paymentMethod->getHandlerIdentifier() : '';
                $isPayNow = str_contains($paymentHandlerIdentifier, 'MonduPayNowHandler');

                try {
                    if ($confirmResponseState == self::RESPONSE_STATE_PENDING) {
                        // Mondu requires manual review — always set to "Unconfirmed" regardless of configured state
                        if ($this->configService->isExtendedLogsEnabled()) {
                            $this->logger->info('mondu.INFO: Mondu returned pending - setting to processUnconfirmed', [
                                'order_number' => $order->getOrderNumber(),
                                'confirmResponseState' => $confirmResponseState,
                                'orderTransactionState' => $orderTransactionState,
                                'isPayNow' => $isPayNow
                            ]);
                        }
                        $this->transactionStateHandler->processUnconfirmed($transactionId, $context);
                    } elseif ($isPayNow) {
                        if ($this->configService->isExtendedLogsEnabled()) {
                            $this->logger->info('mondu.INFO: Pay Now with confirmed - setting to paid', [
                                'order_number' => $order->getOrderNumber(),
                                'confirmResponseState' => $confirmResponseState
                            ]);
                        }
                        $this->transactionStateHandler->paid($transactionId, $context);
                    } elseif ($orderTransactionState == self::ORDER_TRANSACTION_STATE_AUTHORIZED) {
                        $this->transactionStateHandler->authorize($transactionId, $context);
                    } else {
                        $this->transactionStateHandler->paid($transactionId, $context);
                    }
                } catch (\Throwable $e) {
                    if (strpos($e->getMessage(), 'cannot be edited') !== false ||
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
            } else {
                try {
                    // Go via process first (required by SW state machine), then:
                    // - declined → fail ("Fehlgeschlagen") so merchant can distinguish from cancelled
                    // - cancelled → cancel ("Abgebrochen")
                    $this->transactionStateHandler->process($transactionId, $context);
                    if ($paymentState === 'declined') {
                        $this->transactionStateHandler->fail($transactionId, $context);
                    } else {
                        $this->transactionStateHandler->cancel($transactionId, $context);
                    }
                } catch (\Throwable $e) {
                    if (strpos($e->getMessage(), 'cannot be edited') !== false ||
                        strpos($e->getMessage(), 'was cancelled') !== false ||
                        stripos($e->getMessage(), 'Illegal transition') !== false) {
                        return;
                    } else {
                        throw $e;
                    }
                }

                $paymentOrderUuid = $request->query->get('order_uuid');

                if ($paymentState === 'declined') {
                    $request->getSession()->set('mondu_payment_declined', true);

                    $event = new MonduOrderDeclinedEvent(
                        $order,
                        $paymentOrderUuid,
                        'declined',
                        $context
                    );
                    $this->eventDispatcher->dispatch($event, $event->getName());

                    if ($this->configService->isExtendedLogsEnabled()) {
                        $this->logger->info('mondu.INFO: Dispatched MonduOrderDeclinedEvent from finalize()', [
                            'order_id' => $order->getId(),
                            'order_number' => $order->getOrderNumber(),
                            'mondu_id' => $paymentOrderUuid,
                            'event_name' => $event->getName()
                        ]);
                    }
                } elseif ($paymentState === 'cancelled') {
                    $event = new MonduOrderCancelledEvent(
                        $order,
                        $paymentOrderUuid,
                        'cancelled',
                        $context
                    );
                    $this->eventDispatcher->dispatch($event, $event->getName());

                    if ($this->configService->isExtendedLogsEnabled()) {
                        $this->logger->info('mondu.INFO: Dispatched MonduOrderCancelledEvent from finalize()', [
                            'order_id' => $order->getId(),
                            'order_number' => $order->getOrderNumber(),
                            'mondu_id' => $paymentOrderUuid,
                            'event_name' => $event->getName()
                        ]);
                    }
                }

                throw PaymentException::customerCanceled(
                    $transactionId,
                    'Canceled/declined payment in Mondu Checkout.'
                );
            }
        } catch (\Throwable $globalEx) {
            if ($paymentState === 'declined' || $paymentState === 'cancelled') {
                if ($this->configService->isExtendedLogsEnabled()) {
                    $this->logger->info('mondu.INFO: Payment cancelled/declined by user', [
                        'paymentState' => $paymentState,
                        'order_id' => $order?->getId() ?? 'unknown',
                        'order_number' => $order?->getOrderNumber() ?? 'unknown',
                        'exception' => get_class($globalEx),
                        'message' => $globalEx->getMessage(),
                        'code' => $globalEx->getCode(),
                        'file' => $globalEx->getFile(),
                        'line' => $globalEx->getLine(),
                        'trace' => $globalEx->getTraceAsString()
                    ]);
                }
            } else {
                $this->logger->error('mondu.ERROR: Unexpected exception in finalize()', [
                    'exception' => get_class($globalEx),
                    'message' => $globalEx->getMessage(),
                    'code' => $globalEx->getCode(),
                    'file' => $globalEx->getFile(),
                    'line' => $globalEx->getLine(),
                    'order_id' => $order?->getId() ?? 'unknown',
                    'order_number' => $order?->getOrderNumber() ?? 'unknown',
                    'paymentState' => $paymentState ?? 'unknown',
                    'trace' => $globalEx->getTraceAsString()
                ]);
            }

            throw $globalEx;
        }
    }

    private function createOrder(PaymentTransactionStruct $transaction, Context $context, mixed $requestedNetTerm = null): string
    {
        $this->assertNotAsyncOrder($transaction, $context);

        $orderData = $this->getOrderData($transaction, $context, $requestedNetTerm);
        $orderTransaction = $this->getOrderTransaction($transaction->getOrderTransactionId(), $context);
        $order = $orderTransaction->getOrder();
        $salesChannelId = $order->getSalesChannelId();

        // Pay on account works only on the Mondu account of a buyer approved through the Digital Trade Account,
        // the same rule as the payment method list (a Store API client can pick any method).
        if (($orderData['payment_method'] ?? null) === BuyerOnboardingService::PAY_ON_ACCOUNT_METHOD
            && (empty($orderData['buyer']['uuid'])
                || !$this->buyerOnboardingService?->isPayOnAccountBuyer(
                    $order->getOrderCustomer()?->getCustomerId(),
                    $salesChannelId,
                    $context
                ))
        ) {
            $this->logger->error('mondu.ERROR: Pay on account without an approved Mondu buyer', [
                'order_number' => $order->getOrderNumber(),
            ]);
            throw PaymentException::asyncProcessInterrupted(
                $transaction->getOrderTransactionId(),
                'Pay on account needs an approved Mondu account'
            );
        }

        $monduOrder = $this->monduClient->setSalesChannelId($salesChannelId)->createOrder($orderData);

        if ($monduOrder === null || !isset($monduOrder['hosted_checkout_url'])) {
            $this->logger->error('mondu.ERROR: Failed to create Mondu order - invalid response', [
                'order_id' => $order->getId(),
                'order_number' => $order->getOrderNumber(),
                'mondu_response' => $monduOrder
            ]);
            throw PaymentException::asyncProcessInterrupted(
                $transaction->getOrderTransactionId(),
                'Failed to create Mondu order: Invalid response from Mondu API'
            );
        }

        $this->saveEarlyOrderData($order, $monduOrder, $context, $orderData['net_term'] ?? 0);

        return $monduOrder['hosted_checkout_url'];
    }

    /**
     * @param int $netTerm The term the buyer picked, shown to the merchant until Mondu authorizes one.
     */
    private function saveEarlyOrderData($order, $monduOrder, Context $context, int $netTerm = 0): void
    {
        try {
            if ($monduOrder === null || !isset($monduOrder['uuid'])) {
                $this->logger->error('mondu.ERROR: Failed to save early order data - missing uuid in Mondu response', [
                    'order_id' => $order->getId(),
                    'order_number' => $order->getOrderNumber(),
                    'mondu_response' => $monduOrder
                ]);
                return;
            }

            $this->orderDataRepository->upsert([
                [
                    OrderDataEntity::FIELD_ORDER_ID => $order->getId(),
                    OrderDataEntity::FIELD_ORDER_VERSION_ID => $order->getVersionId(),
                    OrderDataEntity::FIELD_REFERENCE_ID => $monduOrder['uuid'],
                    OrderDataEntity::FIELD_EXTERNAL_REFERENCE_ID => $monduOrder['external_reference_id'] ?? null,
                    OrderDataEntity::FIELD_ORDER_STATE => $monduOrder['state'] ?? 'pending',
                    OrderDataEntity::FIELD_VIBAN => null,
                    OrderDataEntity::FIELD_DURATION => $netTerm,
                    OrderDataEntity::FIELD_IS_SUCCESSFUL => false,
                ]
            ], $context);

            if ($this->configService->isExtendedLogsEnabled()) {
                $this->logger->info('mondu.INFO: Early order data saved', [
                    'order_id' => $order->getId(),
                    'mondu_uuid' => $monduOrder['uuid'],
                    'external_reference_id' => $monduOrder['external_reference_id'] ?? null,
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error('mondu.ERROR: Failed to save early order data', [
                'error' => $e->getMessage(),
                'mondu_uuid' => $monduOrder['uuid'] ?? null,
            ]);
        }
    }

    protected function getOrderData(PaymentTransactionStruct $transaction, Context $context, mixed $requestedNetTerm = null)
    {
        $orderTransaction = $this->getOrderTransaction($transaction->getOrderTransactionId(), $context);
        $order = $orderTransaction->getOrder();
        $returnUrl = $transaction->getReturnUrl();

        $paymentMethod = MethodHelper::shortNameToMonduName($orderTransaction->getPaymentMethod()->getShortName());

        $externalReferenceId = uniqid('M_SW6_');
        $salesChannelId = $order->getSalesChannelId();

        if ($this->configService->setSalesChannelId($salesChannelId)->isExtendedLogsEnabled()) {
            $this->logger->info('mondu.INFO: Generated external_reference_id for Mondu order', [
                'external_reference_id' => $externalReferenceId,
                'order_id' => $order->getId(),
                'order_number' => $order->getOrderNumber(),
                'payment_method' => $paymentMethod,
                'total_amount' => $order->getPrice()->getTotalPrice(),
            ]);
        }

        $addressAdditionHandling1 = $this->configService->getHandlingAddressAdditionalField1();
        $addressAdditionHandling2 = $this->configService->getHandlingAddressAdditionalField2();

        $billingAddress = $order->getBillingAddress();
        [$addressLine1, $addressLine2] = AddressLines::build($billingAddress, $addressAdditionHandling1, $addressAdditionHandling2);

        $shippingAddress = $order->getDeliveries()->first()?->getShippingOrderAddress();
        // Use billing address as fallback if shipping address is not available
        $addressForShipping = $shippingAddress ?? $billingAddress;

        if ($this->configService->isExtendedLogsEnabled()) {
            $this->logger->info('mondu.INFO: Shipping address resolved', [
                'order_id'              => $order->getId(),
                'order_number'          => $order->getOrderNumber(),
                'using_fallback'        => $shippingAddress === null,
                'shipping_street'       => $addressForShipping->getStreet(),
                'shipping_city'         => $addressForShipping->getCity(),
                'shipping_zip'          => $addressForShipping->getZipCode(),
                'shipping_country'      => $addressForShipping->getCountry()?->getIso(),
                'billing_street'        => $billingAddress->getStreet(),
                'billing_city'          => $billingAddress->getCity(),
                'billing_zip'           => $billingAddress->getZipCode(),
                'addresses_match'       => $addressForShipping->getStreet() === $billingAddress->getStreet()
                    && $addressForShipping->getZipCode() === $billingAddress->getZipCode(),
            ]);
        }
        [$shippingAddressLine1, $shippingAddressLine2] = AddressLines::build($addressForShipping, $addressAdditionHandling1, $addressAdditionHandling2);

        $orderData = [
            'currency' => $order->getCurrency()->getIsoCode(),
            'state_flow' => 'authorization_flow',
            'payment_method' => $paymentMethod,
            'success_url' => $returnUrl . '&payment=success',
            'cancel_url' => $returnUrl . '&payment=cancelled',
            'declined_url' => $returnUrl . '&payment=declined',
            'external_reference_id' => $externalReferenceId,
            'gross_amount_cents' => round($order->getPrice()->getTotalPrice() * 100),
            'buyer' => $this->buildBuyerPayload($order, $addressLine1, $addressLine2, $context),
            'billing_address' => [
                'address_line1' => $addressLine1,
                'address_line2' => $addressLine2,
                'city' => $billingAddress->getCity(),
                'country_code' => $billingAddress->getCountry()->getIso(),
                'zip_code' => $billingAddress->getZipCode(),
            ],
            'shipping_address' => [
                'address_line1' => $shippingAddressLine1,
                'address_line2' => $shippingAddressLine2,
                'city' => $addressForShipping->getCity(),
                'country_code' => $addressForShipping->getCountry()->getIso(),
                'zip_code' => $addressForShipping->getZipCode(),
            ],
            'lines' => $this->orderLinesService->getLines($order, $context)
        ];

        $netTerm = $this->netTermOfferService->resolve(
            $salesChannelId,
            $paymentMethod,
            $billingAddress->getCountry()?->getIso(),
            $requestedNetTerm
        );

        if ($netTerm !== null) {
            $orderData['net_term'] = $netTerm;
        }

        $language = $this->resolveLanguageCode($order);

        if ($language !== null) {
            $orderData['language'] = $language;
        }

        return $orderData;
    }

    /**
     * The language the buyer saw the storefront in, as a two letter code for the Mondu API.
     *
     * Without this field the API derives the language from the billing country, and Belgium is
     * mapped to Dutch there, so a French speaking Belgian buyer was sent to a Dutch hosted
     * checkout. The storefront language is what the buyer actually chose, so it wins.
     *
     * Returns null when the language cannot be resolved or Mondu does not translate it. The field
     * is then left out and the API keeps its country based behaviour, which is the old behaviour.
     */
    private function resolveLanguageCode(object $order): ?string
    {
        // The locale arrives through the language.locale association added where the order loads.
        $locale = $order->getLanguage()?->getLocale()?->getCode();

        if ($locale === null || $locale === '') {
            return null;
        }

        // Shopware stores locales as 'fr-FR' or 'de-DE'; Mondu expects the language part alone.
        $language = strtolower(substr($locale, 0, 2));

        return in_array($language, self::SUPPORTED_LANGUAGES, true) ? $language : null;
    }

    private function buildBuyerPayload($order, string $addressLine1, ?string $addressLine2, Context $context): array
    {
        $orderCustomer = $order->getOrderCustomer();
        $billingAddress = $order->getBillingAddress();
        $customer = $orderCustomer->getCustomer();

        $buyer = [
            'email' => $orderCustomer->getEmail(),
            'first_name' => $orderCustomer->getFirstname(),
            'last_name' => $orderCustomer->getLastName(),
            'company_name' => $orderCustomer->getCompany(),
            'phone' => $billingAddress->getPhoneNumber(),
            'address_line1' => $addressLine1,
            'address_line2' => $addressLine2,
            'zip_code' => $billingAddress->getZipCode(),
            'is_registered' => !$customer->getGuest(),
            'external_reference_id' => $customer->getCustomerNumber(),
            'account_created_at' => $customer->getCreatedAt(),
            'account_updated_at' => $customer->getUpdatedAt(),
        ];

        $vatId = $billingAddress->getVatId();
        if (($vatId === null || $vatId === '') && method_exists($orderCustomer, 'getVatIds')) {
            $vatIds = $orderCustomer->getVatIds();
            $vatId = is_array($vatIds) ? ($vatIds[0] ?? null) : null;
        }
        if (($vatId === null || $vatId === '') && method_exists($orderCustomer, 'getVatId')) {
            $vatId = $orderCustomer->getVatId();
        }
        if ($vatId !== null && $vatId !== '') {
            $buyer['vat_number'] = (string) $vatId;
        }

        // An approved Mondu buyer orders on their Mondu account.
        $buyerUuid = $this->buyerOnboardingService?->getAcceptedBuyerUuid(
            $orderCustomer->getCustomerId(),
            $order->getSalesChannelId(),
            $context
        );
        if ($buyerUuid !== null) {
            $buyer['uuid'] = $buyerUuid;
        }

        return $buyer;
    }

    public function createLocalOrder($transaction, $orderUuid, $context) {
        $orderTransaction = $this->getOrderTransaction($transaction->getOrderTransactionId(), $context);
        $order = $orderTransaction->getOrder();
        $salesChannelId = $order->getSalesChannelId();
        $monduOrder = $this->monduClient->setSalesChannelId($salesChannelId)->getMonduOrder($orderUuid);

        if (!$monduOrder) {
            throw PaymentException::asyncProcessInterrupted($transaction->getOrderTransactionId(), 'Could not fetch Mondu Order.');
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

            $deletePayload = array_map(fn($id) => ['id' => $id], $ids);
            $this->orderDataRepository->delete($deletePayload, $context);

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

    protected function isOrderConfirmed($confirmResponseState)
    {
        return in_array($confirmResponseState, [self::RESPONSE_STATE_CONFIRMED, self::RESPONSE_STATE_PENDING]);
    }

    /**
     * An order created in the admin already went to Mondu through the async API, and Mondu
     * asks the buyer to confirm it by email. Paying it again from the customer account
     * (the order allows payment after placement) would create a second Mondu order.
     */
    private function assertNotAsyncOrder(PaymentTransactionStruct $transaction, Context $context): void
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('order.transactions.id', $transaction->getOrderTransactionId()));
        $criteria->addFilter(new EqualsFilter('orderFlow', AsyncOrderStates::FLOW_ASYNC));

        if ($this->orderDataRepository->searchIds($criteria, $context)->getTotal() > 0) {
            $this->logger->warning('mondu.WARNING: Payment of an order created in the admin refused, the order is already with Mondu', [
                'order_transaction_id' => $transaction->getOrderTransactionId(),
            ]);

            throw PaymentException::asyncProcessInterrupted(
                $transaction->getOrderTransactionId(),
                'This order was created in the admin and is already with Mondu. The buyer confirms it through the email Mondu sent.'
            );
        }
    }

    private function getOrderTransaction(string $transactionId, Context $context)
    {
        $criteria = new Criteria([$transactionId]);
        $criteria->addAssociation('order.orderCustomer.customer');
        $criteria->addAssociation('order.billingAddress.country');
        $criteria->addAssociation('order.deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('order.lineItems');
        $criteria->addAssociation('order.price.calculatedTaxes');
        $criteria->addAssociation('order.language.locale');
        $criteria->addAssociation('paymentMethod');

        return $this->orderTransactionRepository->search($criteria, $context)->first();
    }

    private function getOrder(string $orderId, Context $context)
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('orderCustomer.customer');
        $criteria->addAssociation('billingAddress.country');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('price.calculatedTaxes');
        $criteria->addAssociation('language.locale');

        return $this->orderRepository->search($criteria, $context)->first();
    }
}
