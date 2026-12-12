<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Tests\BuyerOnboarding;

use Doctrine\DBAL\Connection;
use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduClient;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The applicant's phone sent to the onboarding page: billing address first, then the shipping
 * address, then any other address of the customer.
 */
class ApplicantPhoneTest extends TestCase
{
    public function testBillingAddressPhoneComesFirst(): void
    {
        $customer = $this->customer(shipping: $this->address('+49 30 222'));

        self::assertSame('+49 30 111', $this->phone($customer, $this->address('+49 30 111')));
    }

    public function testShippingAddressWhenTheBillingAddressHasNoPhone(): void
    {
        $customer = $this->customer(shipping: $this->address('+49 30 222'));

        self::assertSame('+49 30 222', $this->phone($customer, $this->address(' ')));
    }

    public function testLoadedAddressesBeforeTheDatabase(): void
    {
        $customer = $this->customer(others: [$this->address(null), $this->address('+49 30 333')]);

        self::assertSame('+49 30 333', $this->phone($customer, null, '+49 30 999'));
    }

    public function testOtherAddressesFromTheDatabase(): void
    {
        $customer = $this->customer();

        self::assertSame('+49 30 999', $this->phone($customer, $this->address(null), ' +49 30 999 '));
    }

    public function testNoPhoneAnywhere(): void
    {
        self::assertNull($this->phone($this->customer(), $this->address(null), false));
    }

    private function phone(CustomerEntity $customer, ?CustomerAddressEntity $billing, string|false $dbPhone = false): ?string
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn($dbPhone);

        $service = new BuyerOnboardingService(
            $this->createMock(EntityRepository::class),
            $connection,
            $this->createMock(MonduClient::class),
            $this->createMock(ConfigService::class),
            $this->createMock(LoggerInterface::class)
        );

        return (new \ReflectionMethod(BuyerOnboardingService::class, 'getApplicantPhone'))
            ->invoke($service, $customer, $billing);
    }

    /**
     * @param CustomerAddressEntity[] $others
     */
    private function customer(?CustomerAddressEntity $shipping = null, array $others = []): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        if ($shipping !== null) {
            $customer->setDefaultShippingAddress($shipping);
        }
        if ($others !== []) {
            $customer->setAddresses(new CustomerAddressCollection($others));
        }

        return $customer;
    }

    private function address(?string $phone): CustomerAddressEntity
    {
        $address = new CustomerAddressEntity();
        $address->setId(Uuid::randomHex());
        if ($phone !== null) {
            $address->setPhoneNumber($phone);
        }

        return $address;
    }
}
