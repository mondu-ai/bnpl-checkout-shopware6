<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\BuyerOnboarding\Subscriber;

use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Storefront\Page\Account\Overview\AccountOverviewPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Shows the Digital Trade Account banner on the account dashboard until the customer has applied,
 * the same as the Magento plugin does.
 */
class AccountOverviewSubscriber implements EventSubscriberInterface
{
    public const DTA_BANNER_EXTENSION = 'monduDtaBanner';

    public function __construct(
        private readonly BuyerOnboardingService $buyerOnboardingService
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            AccountOverviewPageLoadedEvent::class => 'onAccountOverviewLoaded',
        ];
    }

    public function onAccountOverviewLoaded(AccountOverviewPageLoadedEvent $event): void
    {
        $salesChannelContext = $event->getSalesChannelContext();
        $customer = $salesChannelContext->getCustomer();
        $salesChannelId = $salesChannelContext->getSalesChannelId();

        try {
            if (!$this->buyerOnboardingService->isAvailableFor($customer, $salesChannelId)) {
                return;
            }

            $buyer = $this->buyerOnboardingService->getBuyer(
                $customer->getId(),
                $salesChannelId,
                $salesChannelContext->getContext()
            );
            $onboardingType = $buyer?->getOnboardingType()
                ?? $this->buyerOnboardingService->getOnboardingType($salesChannelId);

            if ($onboardingType !== 'trade_account' || !$this->buyerOnboardingService->canApply($buyer)) {
                return;
            }
        } catch (\Throwable) {
            // The dashboard must never break because of the banner.
            return;
        }

        $event->getPage()->addExtension(self::DTA_BANNER_EXTENSION, new ArrayStruct(['visible' => true]));
    }
}
