<?php declare(strict_types=1);

namespace Mondu\MonduPayment\Components\PaymentMethod\PaymentHandler;

use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;

use Shopware\Core\Framework\Context;

use Shopware\Core\Checkout\Payment\PaymentException;
use Mondu\MonduPayment\Components\Order\Model\OrderDataEntity;
use Mondu\MonduPayment\Components\Events\MonduOrderCancelledEvent;
use Mondu\MonduPayment\Components\Events\MonduOrderDeclinedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Mondu\MonduPayment\Services\OrderServices\AbstractOrderLinesService;
use Shopware\Core\Checkout\Payment\Cart\AsyncPaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AsynchronousPaymentHandlerInterface;
use Shopware\Core\Checkout\Payment\Exception\AsyncPaymentProcessException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Mondu\MonduPayment\Components\Checkout\Service\NetTermOfferService;
use Mondu\MonduPayment\Components\PaymentMethod\Util\MethodHelper;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use Psr\Log\LoggerInterface;
use Mondu\MonduPayment\Util\AddressLines;
use Mondu\MonduPayment\Components\AsyncOrder\AsyncOrderStates;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;

class MonduHandler implements AsynchronousPaymentHandlerInterface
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
        private readonly LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LanguageLocaleCodeProvider $languageLocaleProvider,
        private readonly NetTermOfferService $netTermOfferService,
        private readonly ?BuyerOnboardingService $buyerOnboardingService = null
    ) {}

    /**
     * @throws AsyncPaymentProcessException
     */
    public function pay(AsyncPaymentTransactionStruct $transaction, RequestDataBag $dataBag, SalesChannelContext $salesChannelContext): RedirectResponse
    {
        try {
            $redirectUrl = $this->createOrder($transaction, $salesChannelContext, $dataBag->get(self::NET_TERM_FIELD));
        } catch (\Exception $e) {
            throw new AsyncPaymentProcessException(
                $transaction->getOrderTransaction()->getId(),
                'An error occurred during the communication with external payment gateway' . PHP_EOL . $e->getMessage()
            );
        }

        return new RedirectResponse($redirectUrl);
    }

    /**
     * @param AsyncPaymentTransactionStruct $transaction
     * @param Request                       $request
     * @param SalesChannelContext           $salesChannelContext
     * @return void
     */
    public function finalize(AsyncPaymentTransactionStruct $transaction, Request $request, SalesChannelContext $salesChannelContext): void
    {
        try {
            $transactionId = $transaction->getOrderTransaction()->getId();
            $paymentState = $request->query->getAlpha('payment');
            $context = $salesChannelContext->getContext();

            if ($this->configService->isExtendedLogsEnabled()) {
                $this->logger->info('mondu.INFO: finalize() called with paymentState', [
                    'paymentState' => $paymentState,
                    'order_id' => $transaction->getOrder()->getId(),
                    'order_number' => $transaction->getOrder()->getOrderNumber(),
                    'transaction_id' => $transactionId,
                    'all_query_params' => $request->query->all()
                ]);
            }

        if ($paymentState === self::PAYMENT_STATE_SUCCESS) {
            $paymentOrderUuid = $request->query->get('order_uuid');

            $confirmResponseState = $this->monduClient->setSalesChannelId(
                $salesChannelContext->getSalesChannelId()
            )->confirmOrder(
                $paymentOrderUuid,
                ['external_reference_id' => $transaction->getOrder()->getOrderNumber()]
            );

            if (!$this->isOrderConfirmed($confirmResponseState)) {
                $this->logger->error('mondu.ERROR: Order confirmation failed', [
                    'order_number' => $transaction->getOrder()->getOrderNumber(),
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
                 ->setSalesChannelId($salesChannelContext->getSalesChannelId())
                 ->updateExternalInfo(
                     $paymentOrderUuid,
                     ['external_reference_id' => $transaction->getOrder()->getOrderNumber()]
                 );
            
            $this->createLocalOrder($transaction, $paymentOrderUuid, $salesChannelContext);

            $orderTransactionState = $this->configService->setSalesChannelId($salesChannelContext->getSalesChannelId())->orderTransactionState();
            
            $paymentMethod = $transaction->getOrderTransaction()->getPaymentMethod();
            $paymentHandlerIdentifier = $paymentMethod ? $paymentMethod->getHandlerIdentifier() : '';
            $isPayNow = str_contains($paymentHandlerIdentifier, 'MonduPayNowHandler');

            try {
                if ($confirmResponseState == self::RESPONSE_STATE_PENDING) {
                    if ($this->configService->isExtendedLogsEnabled()) {
                        $this->logger->info('mondu.INFO: Mondu returned pending - setting to processUnconfirmed', [
                            'order_number' => $transaction->getOrder()->getOrderNumber(),
                            'confirmResponseState' => $confirmResponseState,
                            'isPayNow' => $isPayNow
                        ]);
                    }
                    $this->transactionStateHandler->processUnconfirmed($transaction->getOrderTransaction()->getId(), $salesChannelContext->getContext());
                }
                else if ($isPayNow) {
                    if ($this->configService->isExtendedLogsEnabled()) {
                        $this->logger->info('mondu.INFO: Pay Now with confirmed - setting to paid', [
                            'order_number' => $transaction->getOrder()->getOrderNumber(),
                            'confirmResponseState' => $confirmResponseState
                        ]);
                    }
                    $this->transactionStateHandler->paid($transaction->getOrderTransaction()->getId(), $salesChannelContext->getContext());
                } else if ($orderTransactionState == self::ORDER_TRANSACTION_STATE_AUTHORIZED) {
                    $this->transactionStateHandler->authorize($transaction->getOrderTransaction()->getId(), $salesChannelContext->getContext());
                } else {
                    $this->transactionStateHandler->paid($transaction->getOrderTransaction()->getId(), $salesChannelContext->getContext());
                }
            } catch (\Throwable $e) {
                if (strpos($e->getMessage(), 'cannot be edited') !== false ||
                    strpos($e->getMessage(), 'was cancelled') !== false) {
                    $this->logger->warning('mondu.WARNING: Order was cancelled during transaction state change, this should not affect the customer', [
                        'order_id' => $transaction->getOrder()->getId(),
                        'order_number' => $transaction->getOrder()->getOrderNumber(),
                        'intended_state' => $orderTransactionState,
                        'error' => $e->getMessage()
                    ]);
                } else {
                    throw $e;
                }
            }
        } else {
            // Move transaction to in_progress first (open → in_progress).
            // For declined: let PaymentService call fail() by throwing asyncFinalizeInterrupted.
            // For cancelled: let PaymentService call cancel() by throwing customerCanceled.
            // This avoids double state transitions since PaymentService always transitions after catch.
            try {
                $this->transactionStateHandler->process($transaction->getOrderTransaction()->getId(), $context);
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
            $order = $transaction->getOrder();

            if ($paymentState === 'declined') {
                $event = new MonduOrderDeclinedEvent(
                    $order,
                    $paymentOrderUuid,
                    'declined',
                    $salesChannelContext->getContext()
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

                // Throw asyncFinalizeInterrupted so PaymentService calls fail() → "failed" state.
                // Do NOT throw customerCanceled here — that causes PaymentService to call cancel() instead.
                throw PaymentException::asyncFinalizeInterrupted(
                    $transactionId,
                    'Payment declined by Mondu.'
                );
            } elseif ($paymentState === 'cancelled') {
                $event = new MonduOrderCancelledEvent(
                    $order,
                    $paymentOrderUuid,
                    'cancelled',
                    $salesChannelContext->getContext()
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

                throw PaymentException::customerCanceled(
                    $transactionId,
                    'Canceled payment in Mondu Checkout.'
                );
            }
        }
        } catch (\Throwable $globalEx) {
            if ($paymentState === 'declined' || $paymentState === 'cancelled') {
                if ($this->configService->isExtendedLogsEnabled()) {
                    $this->logger->info('mondu.INFO: Payment cancelled/declined by user', [
                        'paymentState' => $paymentState,
                        'order_id' => $transaction->getOrder()->getId() ?? 'unknown',
                        'order_number' => $transaction->getOrder()->getOrderNumber() ?? 'unknown',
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
                    'order_id' => $transaction->getOrder()->getId() ?? 'unknown',
                    'order_number' => $transaction->getOrder()->getOrderNumber() ?? 'unknown',
                    'paymentState' => $paymentState ?? 'unknown',
                    'trace' => $globalEx->getTraceAsString()
                ]);
            }
            
            throw $globalEx;
        }
    }

    private function createOrder(AsyncPaymentTransactionStruct $transaction, SalesChannelContext $salesChannelContext, mixed $requestedNetTerm = null): string
    {
        $this->assertNotAsyncOrder($transaction, $salesChannelContext);

        $orderData = $this->getOrderData($transaction, $salesChannelContext, $requestedNetTerm);

        // Pay on account works only on the Mondu account of a buyer approved through the Digital Trade Account,
        // the same rule as the payment method list (a Store API client can pick any method).
        $order = $transaction->getOrder();
        if (($orderData['payment_method'] ?? null) === BuyerOnboardingService::PAY_ON_ACCOUNT_METHOD
            && (empty($orderData['buyer']['uuid'])
                || !$this->buyerOnboardingService?->isPayOnAccountBuyer(
                    $order->getOrderCustomer()?->getCustomerId(),
                    $order->getSalesChannelId(),
                    $salesChannelContext->getContext()
                ))
        ) {
            $this->logger->error('mondu.ERROR: Pay on account without an approved Mondu buyer', [
                'order_number' => $transaction->getOrder()->getOrderNumber(),
            ]);
            throw new AsyncPaymentProcessException(
                $transaction->getOrderTransaction()->getId(),
                'Pay on account needs an approved Mondu account'
            );
        }

        $monduOrder = $this->monduClient->setSalesChannelId($salesChannelContext->getSalesChannelId())->createOrder($orderData);

        if ($monduOrder === null || !isset($monduOrder['hosted_checkout_url'])) {
            $order = $transaction->getOrder();
            $this->logger->error('mondu.ERROR: Failed to create Mondu order - invalid response', [
                'order_id' => $order->getId(),
                'order_number' => $order->getOrderNumber(),
                'mondu_response' => $monduOrder
            ]);
            throw new AsyncPaymentProcessException(
                $transaction->getOrderTransaction()->getId(),
                'Failed to create Mondu order: Invalid response from Mondu API'
            );
        }

        $this->saveEarlyOrderData($transaction, $monduOrder, $salesChannelContext, $orderData['net_term'] ?? 0);

        return $monduOrder['hosted_checkout_url'];
    }

    /**
     * An order created in the admin already went to Mondu through the async API, and Mondu
     * asks the buyer to confirm it by email. Paying it again from the customer account
     * (the order allows payment after placement) would create a second Mondu order.
     */
    private function assertNotAsyncOrder(AsyncPaymentTransactionStruct $transaction, SalesChannelContext $salesChannelContext): void
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $transaction->getOrder()->getId()));
        $criteria->addFilter(new EqualsFilter('orderFlow', AsyncOrderStates::FLOW_ASYNC));

        if ($this->orderDataRepository->searchIds($criteria, $salesChannelContext->getContext())->getTotal() > 0) {
            $this->logger->warning('mondu.WARNING: Payment of an order created in the admin refused, the order is already with Mondu', [
                'order_id' => $transaction->getOrder()->getId(),
                'order_number' => $transaction->getOrder()->getOrderNumber(),
            ]);

            throw new \RuntimeException(
                'This order was created in the admin and is already with Mondu. The buyer confirms it through the email Mondu sent.'
            );
        }
    }

    /**
     * @param int $netTerm The term the buyer picked, shown to the merchant until Mondu authorizes one.
     */
    private function saveEarlyOrderData($transaction, $monduOrder, $salesChannelContext, int $netTerm = 0): void
    {
        try {
            $order = $transaction->getOrder();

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
            ], $salesChannelContext->getContext());
            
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

    protected function getOrderData(AsyncPaymentTransactionStruct $transaction, SalesChannelContext $salesChannelContext, mixed $requestedNetTerm = null)
    {
        $order = $transaction->getOrder();
        $returnUrl = $transaction->getReturnUrl();
        $orderTransaction = $transaction->getOrderTransaction();

        $shippingAddress = $order->getDeliveries()->getShippingAddress()->first();
        $paymentMethod = MethodHelper::shortNameToMonduName($orderTransaction->getPaymentMethod()->getShortName());

        $externalReferenceId = uniqid('M_SW6_');

        if ($this->configService->setSalesChannelId($salesChannelContext->getSalesChannelId())->isExtendedLogsEnabled()) {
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

        $shippingAddress = $order->getDeliveries()->getShippingAddress()->first();
        [$shippingAddressLine1, $shippingAddressLine2] = AddressLines::build($shippingAddress, $addressAdditionHandling1, $addressAdditionHandling2);

        $orderData = [
            'currency' => $order->getCurrency()->getIsoCode(),
            'state_flow' => 'authorization_flow',
            'payment_method' => $paymentMethod,
            'success_url' => $returnUrl . '&payment=success',
            'cancel_url' => $returnUrl . '&payment=cancelled',
            'declined_url' => $returnUrl . '&payment=declined',
            'external_reference_id' => $externalReferenceId,
            'gross_amount_cents' => round($order->getPrice()->getTotalPrice() * 100),
            'buyer' => $this->buildBuyerPayload($order, $addressLine1, $addressLine2, $salesChannelContext->getContext()),
            'billing_address' => [
                'address_line1' => $addressLine1,
                'address_line2' => $addressLine2,
                'city' => $order->getBillingAddress()->getCity(),
                'country_code' => $order->getBillingAddress()->getCountry()->getIso(),
                'zip_code' => $order->getBillingAddress()->getZipCode(),
            ],
            'shipping_address' => [
                'address_line1' => $shippingAddressLine1,
                'address_line2' => $shippingAddressLine2,
                'city' => $shippingAddress->getCity(),
                'country_code' => $shippingAddress->getCountry()->getIso(),
                'zip_code' => $shippingAddress->getZipCode(),
            ],
            'lines' => $this->orderLinesService->getLines($order, $salesChannelContext->getContext())
        ];

        $netTerm = $this->netTermOfferService->resolve(
            $salesChannelContext->getSalesChannelId(),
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
        // Shopware hands the payment handler the order language but not its locale, and the
        // criteria for that order belong to the core, so the locale comes from the core provider.
        $locale = $this->findLocaleCode($order->getLanguageId());

        if ($locale === null || $locale === '') {
            return null;
        }

        // Shopware stores locales as 'fr-FR' or 'de-DE'; Mondu expects the language part alone.
        $language = strtolower(substr($locale, 0, 2));

        return in_array($language, self::SUPPORTED_LANGUAGES, true) ? $language : null;
    }

    private function findLocaleCode(?string $languageId): ?string
    {
        if (!$languageId) {
            return null;
        }

        try {
            return $this->languageLocaleProvider->getLocaleForLanguageId($languageId);
        } catch (\Throwable $e) {
            // A payment must not fail because a language row could not be read.
            $this->logger->warning('mondu.WARNING: Could not resolve the order language', [
                'language_id' => $languageId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function buildBuyerPayload(object $order, string $addressLine1, ?string $addressLine2, Context $context): array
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

    public function createLocalOrder($transaction, $orderUuid, $salesChannelContext) {
        $order = $transaction->getOrder();
        $monduOrder = $this->monduClient->setSalesChannelId($salesChannelContext->getSalesChannelId())->getMonduOrder($orderUuid);
        
        if (!$monduOrder) {
            throw new AsyncPaymentProcessException($transaction->getOrderTransaction()->getId(), 'Could not fetch Mondu Order.');
        }

        $context = $salesChannelContext->getContext();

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

    private function deleteStaleOrderData(string $orderId, string $activeReferenceId, \Shopware\Core\Framework\Context $context): void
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
}

