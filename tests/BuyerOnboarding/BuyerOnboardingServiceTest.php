<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Tests\BuyerOnboarding;

use Doctrine\DBAL\Connection;
use Mondu\MonduPayment\Components\BuyerOnboarding\Model\BuyerCollection;
use Mondu\MonduPayment\Components\BuyerOnboarding\Model\BuyerEntity;
use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

/**
 * Buyer webhooks and the rules of the Mondu account page, with the buyer table kept in memory.
 */
class BuyerOnboardingServiceTest extends TestCase
{
    private const SALES_CHANNEL = 'sales-channel';

    /** @var array<string, BuyerEntity> */
    private array $records = [];

    /** @var array<int, array<string, mixed>> Rows passed to update() */
    private array $updates = [];

    private MonduClient&MockObject $client;

    private LoggerInterface&MockObject $logger;

    private ConfigService&MockObject $config;

    protected function setUp(): void
    {
        $this->records = [];
        $this->updates = [];
        $this->client = $this->createMock(MonduClient::class);
        $this->client->method('setSalesChannelId')->willReturnSelf();
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->config = $this->createMock(ConfigService::class);
        $this->config->method('setSalesChannelId')->willReturnSelf();
    }

    public function testStateWebhookUpdatesTheRecordOfTheReference(): void
    {
        $this->record('a', 'ref-a', 'pending');
        $this->record('b', 'ref-b', 'pending', 'uuid-1');

        [$body, $status] = $this->service()->handleStateWebhook(
            $this->buyer('ref-a', 'uuid-1', ['company_name' => 'ACME GmbH']),
            BuyerEntity::STATE_PENDING,
            Context::createDefaultContext()
        );

        static::assertSame(200, $status, json_encode($body));
        static::assertSame(
            [['id' => 'a', 'state' => 'pending', 'buyerUuid' => 'uuid-1', 'companyName' => 'ACME GmbH']],
            $this->updates
        );
    }

    public function testStateWebhookStoresTheRegistrationNumberAndTheRegisteredAddress(): void
    {
        $this->record('a', 'ref-a', 'pending');

        $this->service()->handleStateWebhook(
            $this->buyer('ref-a', 'uuid-1', [
                'registration_number' => 'HRB 12345',
                'registered_address' => [
                    'country_code' => 'DE',
                    'city' => 'Berlin',
                    'zip_code' => '10117',
                    'normalized_address' => 'DE, Unter den Linden 16, 10117 Berlin',
                ],
            ]),
            BuyerEntity::STATE_PENDING,
            Context::createDefaultContext()
        );

        static::assertSame('HRB 12345', $this->updates[0]['registrationNumber'] ?? null);
        static::assertSame('DE, Unter den Linden 16, 10117 Berlin', $this->updates[0]['registeredAddress'] ?? null);
    }

    public function testStateWebhookFallsBackToTheBuyerUuid(): void
    {
        $this->record('a', 'ref-a', 'accepted', 'uuid-1');
        $this->record('b', 'ref-b', 'accepted', 'uuid-1');
        $this->record('c', 'ref-c', 'accepted', 'uuid-2');

        $this->service()->handleStateWebhook($this->buyer('unknown', 'uuid-1'), BuyerEntity::STATE_DECLINED, Context::createDefaultContext());

        static::assertEqualsCanonicalizing(['a', 'b'], array_column($this->updates, 'id'));
        static::assertSame(['declined'], array_unique(array_column($this->updates, 'state')));
    }

    public function testAcceptedFetchesTheLimitsForEveryCustomerOfTheBuyer(): void
    {
        $this->record('a', 'ref-a', 'pending');
        $this->record('b', 'ref-b', 'accepted', 'uuid-1');
        $this->client->expects($this->once())->method('getPurchasingLimit')->with('uuid-1')->willReturn([
            'purchasing_limit_cents' => 500000,
            'balance_cents' => 1000,
            'max_purchase_value_cents' => 499000,
            'eligible_terms' => [['payment_method' => 'invoice', 'net_terms' => [30]]],
        ]);

        $this->service()->handleStateWebhook($this->buyer('ref-a', 'uuid-1'), BuyerEntity::STATE_ACCEPTED, Context::createDefaultContext());

        $limitRows = array_values(array_filter($this->updates, static fn (array $row) => isset($row['purchasingLimitCents'])));
        static::assertEqualsCanonicalizing(['a', 'b'], array_column($limitRows, 'id'));
        static::assertSame(499000, $limitRows[0]['maxPurchaseValueCents']);
        static::assertSame([['payment_method' => 'invoice', 'net_terms' => [30]]], $limitRows[0]['eligibleTerms']);
    }

    public function testUnknownBuyerIsAnsweredWithoutAWarning(): void
    {
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->once())->method('info')->with('mondu.INFO: Buyer record not found for webhook');

        [, $status] = $this->service()->handleLimitWebhook($this->buyer('unknown', 'unknown-uuid'), Context::createDefaultContext());

        static::assertSame(200, $status);
        static::assertSame([], $this->updates);
    }

    public function testWebhookWithoutReferencesIsRejected(): void
    {
        [, $status] = $this->service()->handleStateWebhook(['buyer' => ['state' => 'accepted']], 'accepted', Context::createDefaultContext());

        static::assertSame(400, $status);
    }

    public function testLimitWebhookStoresAmountsSentAsStringsAndTheEligibleTerms(): void
    {
        $this->record('a', 'ref-a', 'accepted', 'uuid-1');

        $this->service()->handleLimitWebhook($this->buyer('ref-a', 'uuid-1', [
            'purchasing_limit_cents' => '1234567',
            'balance_cents' => 'not a number',
            'max_purchase_value_cents' => '1200000',
            'eligible_terms' => [['payment_method' => 'billing_statement', 'net_terms' => [30]]],
        ]), Context::createDefaultContext());

        static::assertCount(1, $this->updates);
        $row = $this->updates[0];
        static::assertSame(1234567, $row['purchasingLimitCents']);
        static::assertSame(1200000, $row['maxPurchaseValueCents']);
        static::assertArrayNotHasKey('balanceCents', $row, 'an invalid amount keeps the stored one');
        static::assertSame([['payment_method' => 'billing_statement', 'net_terms' => [30]]], $row['eligibleTerms']);
        static::assertInstanceOf(\DateTimeInterface::class, $row['purchasingLimitUpdatedAt']);
    }

    public function testLimitWebhookIgnoresMalformedEligibleTerms(): void
    {
        $this->record('a', 'ref-a', 'accepted', 'uuid-1');

        $this->service()->handleLimitWebhook($this->buyer('ref-a', 'uuid-1', [
            'purchasing_limit_cents' => 100,
            'eligible_terms' => ['invoice' => [30]],
        ]), Context::createDefaultContext());

        static::assertArrayNotHasKey('eligibleTerms', $this->updates[0]);
    }

    public function testADeclinedCustomerCanNotApplyAgain(): void
    {
        $service = $this->service();

        static::assertTrue($service->canApply(null));
        static::assertTrue($service->canApply($this->entity('a', 'ref', BuyerEntity::STATE_INITIATED)));
        static::assertFalse($service->canApply($this->entity('a', 'ref', BuyerEntity::STATE_PENDING)));
        static::assertFalse($service->canApply($this->entity('a', 'ref', BuyerEntity::STATE_ACCEPTED)));
        static::assertFalse($service->canApply($this->entity('a', 'ref', BuyerEntity::STATE_DECLINED)));
    }

    #[DataProvider('availabilityProvider')]
    public function testHideMonduForB2CNeedsTheAccountTypeSelection(
        bool $hideForB2C,
        bool $accountTypeSelection,
        string $accountType,
        bool $expected
    ): void {
        $this->config->method('isBuyerOnboardingEnabled')->willReturn(true);
        $this->config->method('isHideMonduForB2CEnabled')->willReturn($hideForB2C);
        $this->config->method('isAccountTypeSelectionEnabled')->willReturn($accountTypeSelection);

        $customer = new CustomerEntity();
        $customer->setGuest(false);
        $customer->setAccountType($accountType);

        static::assertSame($expected, $this->service()->isAvailableFor($customer, self::SALES_CHANNEL));
    }

    public static function availabilityProvider(): array
    {
        return [
            'private customer, selection on' => [true, true, CustomerEntity::ACCOUNT_TYPE_PRIVATE, false],
            'business customer, selection on' => [true, true, CustomerEntity::ACCOUNT_TYPE_BUSINESS, true],
            'no selection in the shop' => [true, false, CustomerEntity::ACCOUNT_TYPE_PRIVATE, true],
            'setting off' => [false, true, CustomerEntity::ACCOUNT_TYPE_PRIVATE, true],
        ];
    }

    public function testGuestsAndDisabledOnboardingGetNoAccountPage(): void
    {
        $this->config->method('isBuyerOnboardingEnabled')->willReturn(true);
        $guest = new CustomerEntity();
        $guest->setGuest(true);

        static::assertFalse($this->service()->isAvailableFor($guest, self::SALES_CHANNEL));
        static::assertFalse($this->service()->isAvailableFor(null, self::SALES_CHANNEL));
    }

    public function testPayOnAccountOnlyForTradeAccountBuyers(): void
    {
        $this->record('trade', 'ref-trade', BuyerEntity::STATE_ACCEPTED, 'uuid-1', 'trade_account');
        $this->record('hosted', 'ref-hosted', BuyerEntity::STATE_ACCEPTED, 'uuid-2');
        $this->record('pending', 'ref-pending', BuyerEntity::STATE_PENDING, 'uuid-3', 'trade_account');
        $service = $this->service();
        $context = Context::createDefaultContext();

        static::assertTrue($service->isPayOnAccountBuyer('customer-trade', self::SALES_CHANNEL, $context));
        static::assertFalse($service->isPayOnAccountBuyer('customer-hosted', self::SALES_CHANNEL, $context));
        static::assertFalse($service->isPayOnAccountBuyer('customer-pending', self::SALES_CHANNEL, $context));
        static::assertFalse($service->isPayOnAccountBuyer(null, self::SALES_CHANNEL, $context));
    }

    private function service(): BuyerOnboardingService
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context) {
            $matches = array_filter($this->records, static function (BuyerEntity $buyer) use ($criteria) {
                foreach ($criteria->getFilters() as $filter) {
                    if ($filter instanceof EqualsFilter && $buyer->get($filter->getField()) !== $filter->getValue()) {
                        return false;
                    }
                }

                return true;
            });

            return new EntitySearchResult('mondu_buyer', count($matches), new BuyerCollection($matches), null, $criteria, $context);
        });
        $repository->method('update')->willReturnCallback(function (array $rows) {
            array_push($this->updates, ...$rows);
            foreach ($rows as $row) {
                ($this->records[$row['id']] ?? null)?->assign(array_diff_key($row, ['id' => true]));
            }

            return $this->createMock(EntityWrittenContainerEvent::class);
        });

        return new BuyerOnboardingService(
            $repository,
            $this->createMock(Connection::class),
            $this->client,
            $this->config,
            $this->logger
        );
    }

    private function buyer(string $reference, string $uuid, array $fields = []): array
    {
        return ['buyer' => ['uuid' => $uuid, 'external_reference_id' => $reference] + $fields];
    }

    private function record(string $id, string $reference, string $state, ?string $uuid = null, string $type = 'hosted_onboarding'): void
    {
        $this->records[$id] = $this->entity($id, $reference, $state, $uuid, $type);
    }

    private function entity(string $id, string $reference, string $state, ?string $uuid = null, string $type = 'hosted_onboarding'): BuyerEntity
    {
        $buyer = new BuyerEntity();
        $buyer->setId($id);
        $buyer->assign([
            'customerId' => 'customer-' . $id,
            'salesChannelId' => self::SALES_CHANNEL,
            'externalReferenceId' => $reference,
            'onboardingType' => $type,
            'state' => $state,
            'buyerUuid' => $uuid,
        ]);

        return $buyer;
    }
}
