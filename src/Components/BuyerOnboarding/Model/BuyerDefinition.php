<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\BuyerOnboarding\Model;

use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * The Mondu buyer onboarding of one customer in one sales channel.
 */
class BuyerDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'mondu_buyer';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return BuyerEntity::class;
    }

    public function getCollectionClass(): string
    {
        return BuyerCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            (new FkField('customer_id', 'customerId', CustomerDefinition::class))->addFlags(new Required()),
            (new FkField('sales_channel_id', 'salesChannelId', SalesChannelDefinition::class))->addFlags(new Required()),
            new StringField('buyer_uuid', 'buyerUuid'),
            (new StringField('external_reference_id', 'externalReferenceId'))->addFlags(new Required()),
            (new StringField('onboarding_type', 'onboardingType', 50))->addFlags(new Required()),
            (new StringField('state', 'state', 50))->addFlags(new Required()),
            new StringField('company_name', 'companyName'),
            new StringField('registration_number', 'registrationNumber'),
            new StringField('registered_address', 'registeredAddress', 1024),
            new IntField('purchasing_limit_cents', 'purchasingLimitCents'),
            new IntField('balance_cents', 'balanceCents'),
            new IntField('max_purchase_value_cents', 'maxPurchaseValueCents'),
            new JsonField('eligible_terms', 'eligibleTerms'),
            new DateTimeField('purchasing_limit_updated_at', 'purchasingLimitUpdatedAt'),
            new ManyToOneAssociationField('customer', 'customer_id', CustomerDefinition::class, 'id', false),
            new ManyToOneAssociationField('salesChannel', 'sales_channel_id', SalesChannelDefinition::class, 'id', false),
        ]);
    }
}
