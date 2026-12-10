<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Stores the registration number and the registered address of the buyer's company, shown in the admin.
 */
class Migration1796000000AddMonduBuyerCompanyDetails extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796000000;
    }

    public function update(Connection $connection): void
    {
        $columns = $connection->fetchFirstColumn('SHOW COLUMNS FROM `mondu_buyer`');

        if (!in_array('registration_number', $columns, true)) {
            $connection->executeStatement(
                'ALTER TABLE `mondu_buyer` ADD COLUMN `registration_number` VARCHAR(255) NULL AFTER `company_name`'
            );
        }

        if (!in_array('registered_address', $columns, true)) {
            $connection->executeStatement(
                'ALTER TABLE `mondu_buyer` ADD COLUMN `registered_address` VARCHAR(1024) NULL AFTER `registration_number`'
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
