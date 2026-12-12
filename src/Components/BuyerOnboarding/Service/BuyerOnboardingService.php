<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\BuyerOnboarding\Service;

use Doctrine\DBAL\Connection;
use Mondu\MonduPayment\Components\BuyerOnboarding\Model\BuyerEntity;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Mondu buyer onboarding of customers: applications, states from webhooks and purchasing limits.
 *
 * A Mondu buyer is a company. Several customers of one company get the same buyer uuid, and Mondu
 * repeats the webhooks of an earlier customer when a new one onboards. So limits go to every record
 * with the buyer uuid, and every write touches only its own columns, because the webhooks of one
 * onboarding arrive within a second.
 */
class BuyerOnboardingService implements ResetInterface
{
    /** Languages the Mondu onboarding page supports; other locales get Mondu's default, English. */
    private const SUPPORTED_LANGUAGES = ['en', 'de', 'nl', 'fr', 'el', 'es'];

    /**
     * States from which a customer may start a new application. Not "declined": a new application goes out with
     * the same reference, and Mondu answers it with the earlier decline.
     */
    private const REAPPLY_STATES = [BuyerEntity::STATE_INITIATED];

    /** Stored limits older than this are fetched again when the customer opens the account page. */
    private const LIMIT_MAX_AGE_SECONDS = 300;

    /** Mondu name of the Pay on account payment method. */
    public const PAY_ON_ACCOUNT_METHOD = 'billing_statement';

    /** Only buyers onboarded through the Digital Trade Account may pay on account. */
    public const PAY_ON_ACCOUNT_ONBOARDING_TYPE = 'trade_account';

    /** Upper bound of the INT columns that hold the amounts. */
    private const MAX_CENTS = 2147483647;

    /**
     * Pay on account decisions of this request, so the buyer is read once per page.
     *
     * @var array<string, bool>
     */
    private array $payOnAccountDecisions = [];

    public function __construct(
        private readonly EntityRepository $buyerRepository,
        private readonly Connection $connection,
        private readonly MonduClient $monduClient,
        private readonly ConfigService $configService,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(string $salesChannelId): bool
    {
        return $this->configService->setSalesChannelId($salesChannelId)->isBuyerOnboardingEnabled();
    }

    /**
     * Whether the customer gets the Mondu account page: onboarding is on and the customer is not a guest.
     * "Hide Mondu for B2C" hides it from private customers, only when the shop lets customers choose the
     * account type, as the setting describes.
     */
    public function isAvailableFor(?CustomerEntity $customer, string $salesChannelId): bool
    {
        if ($customer === null || $customer->getGuest() || !$this->isEnabled($salesChannelId)) {
            return false;
        }

        $config = $this->configService->setSalesChannelId($salesChannelId);
        if (!$config->isHideMonduForB2CEnabled() || !$config->isAccountTypeSelectionEnabled()) {
            return true;
        }

        return $customer->getAccountType() !== CustomerEntity::ACCOUNT_TYPE_PRIVATE;
    }

    public function getOnboardingType(string $salesChannelId): string
    {
        return $this->configService->setSalesChannelId($salesChannelId)->getBuyerOnboardingType();
    }

    public function getBuyer(string $customerId, string $salesChannelId, Context $context): ?BuyerEntity
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('customerId', $customerId))
            ->addFilter(new EqualsFilter('salesChannelId', $salesChannelId))
            ->setLimit(1);

        /** @var BuyerEntity|null $buyer */
        $buyer = $this->buyerRepository->search($criteria, $context)->first();

        return $buyer;
    }

    /**
     * The Mondu buyer uuid to send with orders, or null when the customer is not an approved buyer.
     */
    public function getAcceptedBuyerUuid(?string $customerId, string $salesChannelId, Context $context): ?string
    {
        if (!$customerId) {
            return null;
        }

        try {
            $buyer = $this->getBuyer($customerId, $salesChannelId, $context);
        } catch (\Throwable $e) {
            $this->logger->warning('mondu.WARNING: Could not read the Mondu buyer of the customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $buyer && $buyer->isAccepted() ? $buyer->getBuyerUuid() : null;
    }

    public function canApply(?BuyerEntity $buyer): bool
    {
        return $buyer === null || in_array($buyer->getState(), self::REAPPLY_STATES, true);
    }

    /**
     * Creates the Mondu application and stores the record in "initiated".
     *
     * @param array{success_url: string, cancel_url: string, declined_url: string} $redirectUrls
     * @return string|null The hosted page URL, null when Mondu refused the request
     */
    public function apply(SalesChannelContext $salesChannelContext, array $redirectUrls): ?string
    {
        $customer = $salesChannelContext->getCustomer();
        if ($customer === null) {
            return null;
        }

        $salesChannelId = $salesChannelContext->getSalesChannelId();
        $context = $salesChannelContext->getContext();
        $onboardingType = $this->configService->setSalesChannelId($salesChannelId)->getBuyerOnboardingType();
        $externalReferenceId = $customer->getId() . '_' . $salesChannelId;

        $payload = $this->buildApplicationPayload($customer, $salesChannelContext, $externalReferenceId, $redirectUrls);

        $client = $this->monduClient->setSalesChannelId($salesChannelId);
        $response = $onboardingType === 'trade_account'
            ? $client->createTradeAccount($payload)
            : $client->createHostedOnboarding($payload);

        $hostedPageUrl = $response['hosted_page_url'] ?? null;
        if (!is_string($hostedPageUrl) || $hostedPageUrl === '') {
            $this->logger->error('mondu.ERROR: Mondu did not return a hosted onboarding page', [
                'customer_id' => $customer->getId(),
                'onboarding_type' => $onboardingType,
            ]);

            return null;
        }

        $existing = $this->getBuyer($customer->getId(), $salesChannelId, $context);
        $this->buyerRepository->upsert([[
            'id' => $existing?->getId() ?? Uuid::randomHex(),
            'customerId' => $customer->getId(),
            'salesChannelId' => $salesChannelId,
            'externalReferenceId' => $externalReferenceId,
            'onboardingType' => $onboardingType,
            'state' => BuyerEntity::STATE_INITIATED,
        ]], $context);

        $this->logger->info('mondu.INFO: Buyer onboarding started', [
            'customer_id' => $customer->getId(),
            'sales_channel_id' => $salesChannelId,
            'onboarding_type' => $onboardingType,
        ]);

        return $hostedPageUrl;
    }

    /**
     * Moves the record from "initiated" to "pending" when the customer returns from the hosted page.
     *
     * The condition sits in the UPDATE, so a state a webhook already set stays.
     */
    public function markSubmitted(string $customerId, string $salesChannelId): void
    {
        $this->connection->executeStatement(
            'UPDATE `mondu_buyer` SET `state` = :pending, `updated_at` = :now
             WHERE `customer_id` = :customerId AND `sales_channel_id` = :salesChannelId AND `state` = :initiated',
            [
                'pending' => BuyerEntity::STATE_PENDING,
                'initiated' => BuyerEntity::STATE_INITIATED,
                'now' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'customerId' => Uuid::fromHexToBytes($customerId),
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
            ]
        );
    }

    /**
     * Applies buyer/accepted, buyer/pending or buyer/declined.
     *
     * @return array{0: array, 1: int} Response body and HTTP status
     */
    public function handleStateWebhook(array $params, string $state, Context $context): array
    {
        [$buyerUuid, $externalReferenceId] = $this->getBuyerReferences($params);
        if ($buyerUuid === null && $externalReferenceId === null) {
            return [['message' => 'Missing buyer reference', 'code' => 400], 400];
        }

        // The record of the reference; without one, every customer of the Mondu buyer.
        $buyers = $this->findBuyers('externalReferenceId', $externalReferenceId, $context);
        if ($buyers === []) {
            $buyers = $this->findBuyers('buyerUuid', $buyerUuid, $context);
        }

        if ($buyers === []) {
            $this->logRecordNotFound($externalReferenceId, $buyerUuid);

            return [['message' => 'ok', 'code' => 200], 200];
        }

        $data = ['state' => $state];
        if ($buyerUuid !== null) {
            $data['buyerUuid'] = $buyerUuid;
        }
        $companyName = $params['buyer']['company_name'] ?? null;
        if (is_string($companyName) && $companyName !== '') {
            $data['companyName'] = $companyName;
        }
        $registrationNumber = $params['buyer']['registration_number'] ?? null;
        if (is_scalar($registrationNumber) && (string) $registrationNumber !== '') {
            $data['registrationNumber'] = (string) $registrationNumber;
        }
        $registeredAddress = $params['buyer']['registered_address']['normalized_address'] ?? null;
        if (is_string($registeredAddress) && $registeredAddress !== '') {
            $data['registeredAddress'] = mb_substr($registeredAddress, 0, 1024);
        }

        $this->buyerRepository->update(
            array_map(static fn (BuyerEntity $buyer) => ['id' => $buyer->getId()] + $data, array_values($buyers)),
            $context
        );

        $this->logger->info('mondu.INFO: Buyer state updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'state' => $state,
            'records' => count($buyers),
        ]);

        if ($state === BuyerEntity::STATE_ACCEPTED && $buyerUuid !== null) {
            $this->refreshPurchasingLimit($buyerUuid, reset($buyers)->getSalesChannelId(), $context);
        }

        return [['message' => 'ok', 'code' => 200], 200];
    }

    /**
     * Applies buyer/limit_updated. Its amounts come as strings.
     *
     * @return array{0: array, 1: int} Response body and HTTP status
     */
    public function handleLimitWebhook(array $params, Context $context): array
    {
        [$buyerUuid, $externalReferenceId] = $this->getBuyerReferences($params);
        if ($buyerUuid === null && $externalReferenceId === null) {
            return [['message' => 'Missing buyer reference', 'code' => 400], 400];
        }

        $buyers = $this->findBuyers('buyerUuid', $buyerUuid, $context)
            + $this->findBuyers('externalReferenceId', $externalReferenceId, $context);

        if ($buyers === []) {
            $this->logRecordNotFound($externalReferenceId, $buyerUuid);

            return [['message' => 'ok', 'code' => 200], 200];
        }

        $data = [];
        foreach (['purchasing_limit_cents' => 'purchasingLimitCents', 'balance_cents' => 'balanceCents', 'max_purchase_value_cents' => 'maxPurchaseValueCents'] as $key => $field) {
            $cents = $this->toCents($params['buyer'][$key] ?? null);
            if ($cents !== null) {
                $data[$field] = $cents;
            }
        }

        $eligibleTerms = $this->toEligibleTerms($params['buyer']['eligible_terms'] ?? null);
        if ($eligibleTerms !== null) {
            $data['eligibleTerms'] = $eligibleTerms;
        }

        if ($data === []) {
            $this->logger->warning('mondu.WARNING: buyer/limit_updated webhook has no valid amounts', [
                'external_reference_id' => $externalReferenceId,
                'buyer_uuid' => $buyerUuid,
            ]);

            return [['message' => 'ok', 'code' => 200], 200];
        }

        $data['purchasingLimitUpdatedAt'] = new \DateTime();
        $this->buyerRepository->update(
            array_map(static fn (BuyerEntity $buyer) => ['id' => $buyer->getId()] + $data, array_values($buyers)),
            $context
        );

        $this->logger->info('mondu.INFO: Buyer limits updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'records' => count($buyers),
        ]);

        return [['message' => 'ok', 'code' => 200], 200];
    }

    /**
     * Whether the customer may pay on account: an approved Mondu buyer onboarded through the
     * Digital Trade Account. A buyer from hosted onboarding does not get it.
     */
    public function canPayOnAccount(?CustomerEntity $customer, string $salesChannelId, Context $context): bool
    {
        if ($customer === null || $customer->getGuest()) {
            return false;
        }

        return $this->isPayOnAccountBuyer($customer->getId(), $salesChannelId, $context);
    }

    /**
     * The check of canPayOnAccount() for a customer id, e.g. the customer of an order.
     */
    public function isPayOnAccountBuyer(?string $customerId, string $salesChannelId, Context $context): bool
    {
        if (!$customerId) {
            return false;
        }

        $key = $customerId . '_' . $salesChannelId;

        return $this->payOnAccountDecisions[$key] ??= $this->decidePayOnAccount($customerId, $salesChannelId, $context);
    }

    public function reset(): void
    {
        $this->payOnAccountDecisions = [];
    }

    private function decidePayOnAccount(string $customerId, string $salesChannelId, Context $context): bool
    {
        try {
            $buyer = $this->getBuyer($customerId, $salesChannelId, $context);
        } catch (\Throwable $e) {
            $this->logger->warning('mondu.WARNING: Could not check Pay on account for the customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return $buyer !== null
            && $buyer->isAccepted()
            && (bool) $buyer->getBuyerUuid()
            && $buyer->getOnboardingType() === self::PAY_ON_ACCOUNT_ONBOARDING_TYPE;
    }

    /**
     * Fetches the limits again when the stored ones are older than five minutes.
     */
    public function refreshLimitIfStale(BuyerEntity $buyer, Context $context): void
    {
        if (!$buyer->isAccepted()) {
            return;
        }

        if (!$this->isLimitStale($buyer)) {
            return;
        }

        $this->refreshPurchasingLimit((string) $buyer->getBuyerUuid(), $buyer->getSalesChannelId(), $context);
    }

    private function isLimitStale(BuyerEntity $buyer): bool
    {
        $updatedAt = $buyer->getPurchasingLimitUpdatedAt();

        return $updatedAt === null || $updatedAt->getTimestamp() <= time() - self::LIMIT_MAX_AGE_SECONDS;
    }

    /**
     * Stores the current limits of the Mondu buyer for every customer of that buyer.
     */
    public function refreshPurchasingLimit(string $buyerUuid, string $salesChannelId, Context $context): void
    {
        $limit = $this->monduClient->setSalesChannelId($salesChannelId)->getPurchasingLimit($buyerUuid);
        if ($limit === null) {
            $this->logger->warning('mondu.WARNING: Could not fetch the purchasing limit, keeping the stored one', [
                'buyer_uuid' => $buyerUuid,
            ]);

            return;
        }

        // A missing or invalid amount keeps the stored one.
        $data = ['purchasingLimitUpdatedAt' => new \DateTime()];
        foreach (['purchasing_limit_cents' => 'purchasingLimitCents', 'balance_cents' => 'balanceCents', 'max_purchase_value_cents' => 'maxPurchaseValueCents'] as $key => $field) {
            $cents = $this->toCents($limit[$key] ?? null);
            if ($cents !== null) {
                $data[$field] = $cents;
            }
        }
        $eligibleTerms = $this->toEligibleTerms($limit['eligible_terms'] ?? null);
        if ($eligibleTerms !== null) {
            $data['eligibleTerms'] = $eligibleTerms;
        }

        $buyers = $this->findBuyers('buyerUuid', $buyerUuid, $context);
        if ($buyers === []) {
            return;
        }

        $this->buyerRepository->update(
            array_map(static fn (BuyerEntity $buyer) => ['id' => $buyer->getId()] + $data, array_values($buyers)),
            $context
        );
    }

    private function buildApplicationPayload(
        CustomerEntity $customer,
        SalesChannelContext $salesChannelContext,
        string $externalReferenceId,
        array $redirectUrls
    ): array {
        $payload = [
            'external_reference_id' => $externalReferenceId,
            'redirect_urls' => $redirectUrls,
            'applicant' => [
                'first_name' => $customer->getFirstName(),
                'last_name' => $customer->getLastName(),
                'email' => $customer->getEmail(),
            ],
        ];

        $address = $customer->getActiveBillingAddress() ?? $customer->getDefaultBillingAddress();

        $companyDetails = [
            'name' => $customer->getCompany()
                ?: ($address?->getCompany() ?: trim($customer->getFirstName() . ' ' . $customer->getLastName())),
        ];

        $vatIds = $customer->getVatIds() ?? [];
        if (!empty($vatIds[0])) {
            $companyDetails['vat_number'] = (string) $vatIds[0];
        }

        $phone = $this->getApplicantPhone($customer, $address);
        if ($phone !== null) {
            $payload['applicant']['phone'] = $phone;
        }

        if ($address !== null) {
            $countryIso = $address->getCountry()?->getIso();
            if ($countryIso) {
                $registrationAddress = [
                    'country_code' => $countryIso,
                    'city' => $address->getCity(),
                    'address_line1' => $address->getStreet(),
                    'zip_code' => (string) $address->getZipcode(),
                ];
                if ($address->getAdditionalAddressLine1()) {
                    $registrationAddress['address_line2'] = $address->getAdditionalAddressLine1();
                }
                $companyDetails['registration_address'] = $registrationAddress;
            }
        }

        $payload['company_details'] = $companyDetails;

        $language = strtolower(substr((string) $salesChannelContext->getLanguageInfo()->localeCode, 0, 2));
        if (in_array($language, self::SUPPORTED_LANGUAGES, true)) {
            $payload['language'] = $language;
        }

        return $payload;
    }

    /**
     * Phone of the applicant, so the onboarding page does not ask for it.
     *
     * Taken from the billing address, else the shipping address, else any other address of the customer.
     */
    private function getApplicantPhone(CustomerEntity $customer, ?CustomerAddressEntity $billingAddress): ?string
    {
        $candidates = [
            $billingAddress,
            $customer->getActiveShippingAddress(),
            $customer->getDefaultShippingAddress(),
            ...array_values($customer->getAddresses()?->getElements() ?? []),
        ];

        foreach ($candidates as $address) {
            $phone = trim((string) $address?->getPhoneNumber());
            if ($phone !== '') {
                return $phone;
            }
        }

        // The addresses of the customer in the sales channel context are usually not loaded.
        try {
            $phone = $this->connection->fetchOne(
                'SELECT `phone_number` FROM `customer_address`
                 WHERE `customer_id` = :customerId AND TRIM(COALESCE(`phone_number`, \'\')) <> \'\'
                 ORDER BY `created_at` LIMIT 1',
                ['customerId' => Uuid::fromHexToBytes($customer->getId())]
            );
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($phone) && trim($phone) !== '' ? trim($phone) : null;
    }

    /**
     * @return array{0: string|null, 1: string|null} Buyer uuid and external reference id from the nested "buyer"
     */
    private function getBuyerReferences(array $params): array
    {
        $buyer = is_array($params['buyer'] ?? null) ? $params['buyer'] : [];

        $read = static fn ($value): ?string => is_scalar($value) && (string) $value !== '' ? (string) $value : null;

        return [$read($buyer['uuid'] ?? null), $read($buyer['external_reference_id'] ?? null)];
    }

    /**
     * @return array<string, BuyerEntity> Keyed by id
     */
    private function findBuyers(string $field, ?string $value, Context $context): array
    {
        if ($value === null) {
            return [];
        }

        $criteria = (new Criteria())->addFilter(new EqualsFilter($field, $value));

        /** @var array<string, BuyerEntity> $elements */
        $elements = $this->buyerRepository->search($criteria, $context)->getEntities()->getElements();

        return $elements;
    }

    /**
     * Converts an amount from Mondu (int or digit string) to cents that fit the INT columns.
     */
    private function toCents(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value))) {
            return null;
        }

        $cents = (int) $value;

        return $cents >= 0 && $cents <= self::MAX_CENTS ? $cents : null;
    }

    /**
     * The eligible terms as Mondu sends them (a list of payment_method and net_terms), null when malformed.
     */
    private function toEligibleTerms(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        foreach ($value as $term) {
            if (!is_array($term) || !is_string($term['payment_method'] ?? null)) {
                return null;
            }
        }

        return $value;
    }

    /**
     * Mondu sends the buyer webhooks for all buyers of the merchant, also for those who never applied in this shop.
     */
    private function logRecordNotFound(?string $externalReferenceId, ?string $buyerUuid): void
    {
        $this->logger->info('mondu.INFO: Buyer record not found for webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
        ]);
    }
}
