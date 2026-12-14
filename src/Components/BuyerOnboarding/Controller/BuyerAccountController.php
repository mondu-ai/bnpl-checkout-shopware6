<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Components\BuyerOnboarding\Controller;

use Mondu\MonduPayment\Components\BuyerOnboarding\Model\BuyerEntity;
use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Page\GenericPageLoaderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The "Mondu" page of the customer account, where a business customer applies for a Mondu account.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class BuyerAccountController extends StorefrontController
{
    private const PAGE_ROUTE = 'frontend.account.mondu.page';

    public function __construct(
        private readonly BuyerOnboardingService $buyerOnboardingService,
        private readonly GenericPageLoaderInterface $genericPageLoader,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/account/mondu',
        name: self::PAGE_ROUTE,
        defaults: ['_loginRequired' => true, '_noStore' => true],
        methods: ['GET']
    )]
    public function page(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->isAvailable($context)) {
            return $this->redirectToRoute('frontend.account.home.page');
        }

        $buyer = $this->buyerOnboardingService->getBuyer(
            $context->getCustomer()->getId(),
            $context->getSalesChannelId(),
            $context->getContext()
        );

        if ($buyer !== null && $buyer->isAccepted()) {
            $this->buyerOnboardingService->refreshLimitIfStale($buyer, $context->getContext());
            $buyer = $this->buyerOnboardingService->getBuyer(
                $context->getCustomer()->getId(),
                $context->getSalesChannelId(),
                $context->getContext()
            );
        }

        return $this->renderStorefront('@Mond1SW6/storefront/page/account/mondu/index.html.twig', [
            'page' => $this->genericPageLoader->load($request, $context),
            'monduBuyer' => $buyer,
            'monduOnboardingType' => $buyer?->getOnboardingType()
                ?? $this->buyerOnboardingService->getOnboardingType($context->getSalesChannelId()),
        ]);
    }

    #[Route(
        path: '/account/mondu/apply',
        name: 'frontend.account.mondu.apply',
        defaults: ['_loginRequired' => true],
        methods: ['POST']
    )]
    public function apply(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->isAvailable($context)) {
            return $this->redirectToRoute('frontend.account.home.page');
        }

        if (!$request->request->getBoolean('gdprConsent')) {
            $this->addFlash(self::DANGER, $this->trans('monduBuyer.flash.consentRequired'));

            return $this->redirectToRoute(self::PAGE_ROUTE);
        }

        $customerId = $context->getCustomer()->getId();
        $buyer = $this->buyerOnboardingService->getBuyer($customerId, $context->getSalesChannelId(), $context->getContext());
        if (!$this->buyerOnboardingService->canApply($buyer)) {
            $this->addFlash(self::DANGER, $this->trans(match (true) {
                $buyer->isAccepted() => 'monduBuyer.flash.alreadyApproved',
                $buyer->getState() === BuyerEntity::STATE_DECLINED => 'monduBuyer.apply.previouslyDeclined',
                default => 'monduBuyer.flash.alreadyInReview',
            }));

            return $this->redirectToRoute(self::PAGE_ROUTE);
        }

        try {
            $hostedPageUrl = $this->buyerOnboardingService->apply($context, [
                'success_url' => $this->generateUrl('frontend.account.mondu.success', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'cancel_url' => $this->generateUrl('frontend.account.mondu.cancel', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'declined_url' => $this->generateUrl('frontend.account.mondu.declined', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('mondu.ERROR: Buyer onboarding failed', ['error' => $e->getMessage()]);
            $hostedPageUrl = null;
        }

        if ($hostedPageUrl === null) {
            $this->addFlash(self::DANGER, $this->trans('monduBuyer.flash.error'));

            return $this->redirectToRoute(self::PAGE_ROUTE);
        }

        return $this->redirect($hostedPageUrl);
    }

    #[Route(
        path: '/account/mondu/success',
        name: 'frontend.account.mondu.success',
        defaults: ['_loginRequired' => true, '_noStore' => true],
        methods: ['GET']
    )]
    public function success(SalesChannelContext $context): Response
    {
        try {
            $this->buyerOnboardingService->markSubmitted($context->getCustomer()->getId(), $context->getSalesChannelId());
        } catch (\Throwable $e) {
            $this->logger->warning('mondu.WARNING: Could not mark the buyer application as submitted', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->addFlash(self::SUCCESS, $this->trans('monduBuyer.flash.submitted'));

        return $this->redirectToRoute(self::PAGE_ROUTE);
    }

    #[Route(
        path: '/account/mondu/cancel',
        name: 'frontend.account.mondu.cancel',
        defaults: ['_loginRequired' => true, '_noStore' => true],
        methods: ['GET']
    )]
    public function cancel(): Response
    {
        $this->addFlash(self::INFO, $this->trans('monduBuyer.flash.cancelled'));

        return $this->redirectToRoute(self::PAGE_ROUTE);
    }

    #[Route(
        path: '/account/mondu/declined',
        name: 'frontend.account.mondu.declined',
        defaults: ['_loginRequired' => true, '_noStore' => true],
        methods: ['GET']
    )]
    public function declined(): Response
    {
        $this->addFlash(self::DANGER, $this->trans('monduBuyer.flash.declined'));

        return $this->redirectToRoute(self::PAGE_ROUTE);
    }

    private function isAvailable(SalesChannelContext $context): bool
    {
        return $this->buyerOnboardingService->isAvailableFor($context->getCustomer(), $context->getSalesChannelId());
    }
}
