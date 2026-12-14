<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\BuyerOnboarding\Model;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * @extends EntityCollection<BuyerEntity>
 */
class BuyerCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return BuyerEntity::class;
    }
}
