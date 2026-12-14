<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\BuyerOnboarding\Model;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

class BuyerEntity extends Entity
{
    use EntityIdTrait;

    /** The hosted page was created, but the customer has not submitted the application yet. */
    public const STATE_INITIATED = 'initiated';
    public const STATE_PENDING = 'pending';
    public const STATE_ACCEPTED = 'accepted';
    public const STATE_DECLINED = 'declined';

    protected string $customerId;

    protected string $salesChannelId;

    protected ?string $buyerUuid = null;

    protected string $externalReferenceId;

    protected string $onboardingType;

    protected string $state;

    protected ?string $companyName = null;

    protected ?string $registrationNumber = null;

    /**
     * The registered address of the company as one line, e.g. "DE, Unter den Linden 16, 10117 Berlin".
     */
    protected ?string $registeredAddress = null;

    protected ?int $purchasingLimitCents = null;

    protected ?int $balanceCents = null;

    protected ?int $maxPurchaseValueCents = null;

    protected ?array $eligibleTerms = null;

    protected ?\DateTimeInterface $purchasingLimitUpdatedAt = null;

    public function getCustomerId(): string
    {
        return $this->customerId;
    }

    public function getSalesChannelId(): string
    {
        return $this->salesChannelId;
    }

    public function getBuyerUuid(): ?string
    {
        return $this->buyerUuid;
    }

    public function getExternalReferenceId(): string
    {
        return $this->externalReferenceId;
    }

    public function getOnboardingType(): string
    {
        return $this->onboardingType;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getCompanyName(): ?string
    {
        return $this->companyName;
    }

    public function getRegistrationNumber(): ?string
    {
        return $this->registrationNumber;
    }

    public function getRegisteredAddress(): ?string
    {
        return $this->registeredAddress;
    }

    public function getPurchasingLimitCents(): ?int
    {
        return $this->purchasingLimitCents;
    }

    public function getBalanceCents(): ?int
    {
        return $this->balanceCents;
    }

    public function getMaxPurchaseValueCents(): ?int
    {
        return $this->maxPurchaseValueCents;
    }

    public function getEligibleTerms(): ?array
    {
        return $this->eligibleTerms;
    }

    public function getPurchasingLimitUpdatedAt(): ?\DateTimeInterface
    {
        return $this->purchasingLimitUpdatedAt;
    }

    public function isAccepted(): bool
    {
        return $this->state === self::STATE_ACCEPTED && !empty($this->buyerUuid);
    }
}
