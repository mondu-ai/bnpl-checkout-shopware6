<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Tests\AsyncOrder;

use Mondu\MonduPayment\Util\BuyerAccountDates;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;

class BuyerAccountDatesTest extends TestCase
{
    public function testRegisteredBuyerSendsBothDatesAsUtcStrings(): void
    {
        $customer = new CustomerEntity();
        $customer->setGuest(false);
        $customer->setCreatedAt(new \DateTimeImmutable('2016-09-22 17:05:25.628701', new \DateTimeZone('UTC')));
        $customer->setUpdatedAt(new \DateTimeImmutable('2016-09-22 19:05:25.000000', new \DateTimeZone('Europe/Berlin')));

        $dates = BuyerAccountDates::forCustomer($customer);

        self::assertSame('2016-09-22T17:05:25.628701Z', $dates['account_created_at']);
        self::assertSame('2016-09-22T17:05:25.000000Z', $dates['account_updated_at']);
        self::assertSame(
            '{"account_created_at":"2016-09-22T17:05:25.628701Z","account_updated_at":"2016-09-22T17:05:25.000000Z"}',
            json_encode($dates)
        );
    }

    public function testAccountNeverUpdatedSendsOnlyTheCreationDate(): void
    {
        $customer = new CustomerEntity();
        $customer->setGuest(false);
        $customer->setCreatedAt(new \DateTimeImmutable('2016-09-22 17:05:25', new \DateTimeZone('UTC')));

        self::assertSame(
            ['account_created_at' => '2016-09-22T17:05:25.000000Z'],
            BuyerAccountDates::forCustomer($customer)
        );
    }

    public function testGuestSendsNoDates(): void
    {
        $customer = new CustomerEntity();
        $customer->setGuest(true);
        $customer->setCreatedAt(new \DateTimeImmutable('2016-09-22 17:05:25', new \DateTimeZone('UTC')));

        self::assertSame([], BuyerAccountDates::forCustomer($customer));
        self::assertSame([], BuyerAccountDates::forCustomer(null));
    }
}
