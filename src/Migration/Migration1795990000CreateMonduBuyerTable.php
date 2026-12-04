<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Stores the Mondu buyer onboarding of a customer in a sales channel.
 */
class Migration1795990000CreateMonduBuyerTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795990000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<SQL
            CREATE TABLE IF NOT EXISTS `mondu_buyer` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `buyer_uuid` VARCHAR(255) NULL,
                `external_reference_id` VARCHAR(255) NOT NULL,
                `onboarding_type` VARCHAR(50) NOT NULL,
                `state` VARCHAR(50) NOT NULL,
                `company_name` VARCHAR(255) NULL,
                `purchasing_limit_cents` INT NULL,
                `balance_cents` INT NULL,
                `max_purchase_value_cents` INT NULL,
                `eligible_terms` JSON NULL,
                `purchasing_limit_updated_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.mondu_buyer.customer_sales_channel` (`customer_id`, `sales_channel_id`),
                KEY `idx.mondu_buyer.buyer_uuid` (`buyer_uuid`),
                KEY `idx.mondu_buyer.external_reference_id` (`external_reference_id`),
                CONSTRAINT `fk.mondu_buyer.customer_id` FOREIGN KEY (`customer_id`)
                    REFERENCES `customer` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.mondu_buyer.sales_channel_id` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
