<?php

declare(strict_types=1);

namespace Mondu\MonduPayment\Tests\PayOnAccount;

use Mondu\MonduPayment\Components\BuyerOnboarding\Service\BuyerOnboardingService;
use Mondu\MonduPayment\Components\Checkout\Service\PaymentMethodFilterService;
use Mondu\MonduPayment\Components\MonduApi\Service\MonduOperationService;
use Mondu\MonduPayment\Components\PaymentMethod\PaymentHandler\MonduBillingStatementHandler;
use Mondu\MonduPayment\Components\PaymentMethod\Util\MethodHelper;
use Mondu\MonduPayment\Components\PluginConfig\Service\ConfigService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Pay on account is shown only when Mondu offers it to the merchant and the customer is a buyer approved
 * through the Digital Trade Account.
 */
class PayOnAccountFilterTest extends TestCase
{
    public function testHandlerMapping(): void
    {
        static::assertSame(MonduBillingStatementHandler::class, MethodHelper::monduNameToHandler('billing_statement'));
        static::assertSame('billing_statement', MethodHelper::shortNameToMonduName('mondu_billing_statement_handler'));
        static::assertContains('billing_statement', MethodHelper::MONDU_PAYMENT_METHODS);
    }

    public function testShownForAnEligibleBuyer(): void
    {
        $disallowed = $this->disallowed(['invoice', 'billing_statement'], true);

        static::assertNotContains(MonduBillingStatementHandler::class, $disallowed);
    }

    public function testHiddenWhenTheBuyerIsNotEligible(): void
    {
        $disallowed = $this->disallowed(['invoice', 'billing_statement'], false);

        static::assertContains(MonduBillingStatementHandler::class, $disallowed);
        static::assertNotContains(MethodHelper::monduNameToHandler('invoice'), $disallowed);
    }

    public function testHiddenWhenMonduDoesNotOfferItToTheMerchant(): void
    {
        $disallowed = $this->disallowed(['invoice'], true, false);

        static::assertSame(1, count(array_keys($disallowed, MonduBillingStatementHandler::class, true)));
    }

    public function testHiddenWithoutTheOnboardingService(): void
    {
        $service = new PaymentMethodFilterService($this->config(), $this->operations(['billing_statement']), new NullLogger());

        static::assertContains(MonduBillingStatementHandler::class, $service->getDisallowedMonduHandlers($this->context()));
    }

    /**
     * @param string[] $merchantMethods
     */
    private function disallowed(array $merchantMethods, bool $eligible, bool $expectBuyerCheck = true): array
    {
        $buyers = $this->createMock(BuyerOnboardingService::class);
        $buyers->expects($expectBuyerCheck ? $this->once() : $this->never())
            ->method('canPayOnAccount')
            ->willReturn($eligible);

        $service = new PaymentMethodFilterService($this->config(), $this->operations($merchantMethods), new NullLogger(), $buyers);

        return $service->getDisallowedMonduHandlers($this->context());
    }

    private function config(): ConfigService
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('setSalesChannelId')->willReturnSelf();
        $config->method('getApiTokenValid')->willReturn(true);

        return $config;
    }

    /**
     * @param string[] $methods
     */
    private function operations(array $methods): MonduOperationService
    {
        $operations = $this->createMock(MonduOperationService::class);
        $operations->method('getAllowedPaymentMethods')->willReturn($methods);

        return $operations;
    }

    private function context(): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('test-sc');
        $context->method('getCustomer')->willReturn(new CustomerEntity());
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $context;
    }
}
