<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Util;

use Shopware\Core\Checkout\Customer\CustomerEntity;

/**
 * buyer.account_created_at / account_updated_at for a registered buyer.
 *
 * Mondu expects a UTC string such as 2016-09-22T17:05:25.628701Z. The entity's
 * DateTime objects must not go out as they are: json_encode turns them into
 * {"date": ..., "timezone_type": ..., "timezone": ...}.
 */
final class BuyerAccountDates
{
    private const FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private function __construct()
    {
    }

    /**
     * Returns the account dates of a registered customer; nothing for a guest.
     *
     * @return array<string, string>
     */
    public static function forCustomer(?CustomerEntity $customer): array
    {
        if ($customer === null || $customer->getGuest()) {
            return [];
        }

        $dates = [];
        $createdAt = self::format($customer->getCreatedAt());
        if ($createdAt !== null) {
            $dates['account_created_at'] = $createdAt;
        }
        $updatedAt = self::format($customer->getUpdatedAt());
        if ($updatedAt !== null) {
            $dates['account_updated_at'] = $updatedAt;
        }

        return $dates;
    }

    public static function format(?\DateTimeInterface $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return \DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(self::FORMAT);
    }
}
