<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\tests\Feature\Services;

use Craft;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\stripe\events\CheckoutSessionEvent;
use craft\stripe\Plugin;
use craft\stripe\services\Checkout;
use craft\stripe\tests\Helpers\StripeApiObjectFactory;
use craft\stripe\tests\TestCase;
use Stripe\Checkout\Session as StripeCheckoutSession;
use yii\base\Event;

class CheckoutServiceTest extends TestCase
{
    private mixed $beforeStartCheckoutSessionHandler = null;

    protected function setUp(): void
    {
        parent::setUp();

        Plugin::getInstance()->getProducts()->createOrUpdateProduct(
            StripeApiObjectFactory::product('prod_for_checkout', ['name' => 'Product for checkout'])
        );
    }

    protected function tearDown(): void
    {
        if ($this->beforeStartCheckoutSessionHandler !== null) {
            Event::off(Checkout::class, Checkout::EVENT_BEFORE_START_CHECKOUT_SESSION, $this->beforeStartCheckoutSessionHandler);
        }

        parent::tearDown();
    }

    public function testGetCheckoutModeReturnsPaymentForOnlyOneTimePrices(): void
    {
        $this->seedPrice('price_onetime_checkout', 'one_time');

        $mode = Plugin::getInstance()->getCheckout()->getCheckoutMode([
            ['price' => 'price_onetime_checkout', 'quantity' => 1],
        ]);

        $this->assertSame(StripeCheckoutSession::MODE_PAYMENT, $mode);
    }

    public function testGetCheckoutModeReturnsSubscriptionWhenAnyPriceIsRecurring(): void
    {
        $this->seedPrice('price_onetime_checkout2', 'one_time');
        $this->seedPrice('price_recurring_checkout', 'recurring');

        $mode = Plugin::getInstance()->getCheckout()->getCheckoutMode([
            ['price' => 'price_onetime_checkout2', 'quantity' => 1],
            ['price' => 'price_recurring_checkout', 'quantity' => 1],
        ]);

        $this->assertSame(StripeCheckoutSession::MODE_SUBSCRIPTION, $mode);
    }

    public function testGetCheckoutUrlUsesExistingStripeCustomerForEmail(): void
    {
        Plugin::getInstance()->getCustomers()->createOrUpdateCustomer(
            StripeApiObjectFactory::customer('cus_existing_checkout', 'existing@example.com')
        );

        $params = $this->startCheckout('existing@example.com');

        $this->assertSame('cus_existing_checkout', $params['customer']);
        $this->assertArrayNotHasKey('customer_email', $params);
    }

    public function testGetCheckoutUrlUsesEmailWhenNoStripeCustomerExists(): void
    {
        $params = $this->startCheckout('new@example.com');

        $this->assertSame('new@example.com', $params['customer_email']);
        $this->assertArrayNotHasKey('customer', $params);
    }

    public function testGetCheckoutUrlUsesLoggedInUserWhenNoCustomerIsGiven(): void
    {
        $user = new User();
        $user->username = 'logged-in@example.com';
        $user->email = 'logged-in@example.com';
        $this->assertTrue(Craft::$app->getElements()->saveElement($user), json_encode($user->getErrors()));
        Craft::$app->getUser()->setIdentity($user);

        $params = $this->startCheckout(null);

        $this->assertSame('logged-in@example.com', $params['customer_email']);
    }

    public function testGetCheckoutUrlSendsNoCustomerWhenCustomerIsFalse(): void
    {
        $this->loginAsAdmin();

        $params = $this->startCheckout(false);

        $this->assertArrayNotHasKey('customer', $params);
        $this->assertArrayNotHasKey('customer_email', $params);
    }

    public function testGetCheckoutUrlReturnsSessionUrlAndSendsExpectedParams(): void
    {
        $this->seedPrice('price_params_checkout', 'one_time');
        $this->mockStripeCheckoutSessions($params);

        $url = Plugin::getInstance()->getCheckout()->getCheckoutUrl(
            ['first' => ['price' => 'price_params_checkout', 'quantity' => 2]],
            false,
            'checkout/thanks',
            'checkout/cancel',
            ['metadata' => ['foo' => 'bar']],
        );

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test', $url);
        // line items are re-indexed, so Stripe gets a list
        $this->assertSame([['price' => 'price_params_checkout', 'quantity' => 2]], $params['line_items']);
        $this->assertSame(StripeCheckoutSession::MODE_PAYMENT, $params['mode']);
        $this->assertSame(UrlHelper::siteUrl('checkout/thanks'), $params['success_url']);
        $this->assertSame(UrlHelper::siteUrl('checkout/cancel'), $params['cancel_url']);
        $this->assertSame(['foo' => 'bar'], $params['metadata']);
    }

    public function testBeforeStartCheckoutSessionEventCanChangeParamsButNotTheMode(): void
    {
        $this->seedPrice('price_event_onetime', 'one_time');
        $this->seedPrice('price_event_recurring', 'recurring');

        $this->beforeStartCheckoutSessionHandler = function(CheckoutSessionEvent $event) {
            $event->params['line_items'][] = ['price' => 'price_event_recurring', 'quantity' => 1];
            $event->params['mode'] = StripeCheckoutSession::MODE_PAYMENT;
            $event->params['allow_promotion_codes'] = true;
        };
        Event::on(Checkout::class, Checkout::EVENT_BEFORE_START_CHECKOUT_SESSION, $this->beforeStartCheckoutSessionHandler);

        $this->mockStripeCheckoutSessions($params);
        Plugin::getInstance()->getCheckout()->getCheckoutUrl(
            [['price' => 'price_event_onetime', 'quantity' => 1]],
            false,
            'checkout/thanks',
            'checkout/cancel',
        );

        $this->assertCount(2, $params['line_items']);
        $this->assertTrue($params['allow_promotion_codes']);
        // a recurring price was added, so the mode must be corrected to subscription
        $this->assertSame(StripeCheckoutSession::MODE_SUBSCRIPTION, $params['mode']);
    }

    /**
     * Starts a checkout for a single one-time price and returns the params sent to Stripe.
     */
    private function startCheckout(string|User|false|null $customer): array
    {
        $this->seedPrice('price_customer_checkout', 'one_time');
        $this->mockStripeCheckoutSessions($params);

        Plugin::getInstance()->getCheckout()->getCheckoutUrl(
            [['price' => 'price_customer_checkout', 'quantity' => 1]],
            $customer,
            'checkout/thanks',
            'checkout/cancel',
        );

        return $params;
    }

    private function seedPrice(string $stripeId, string $type): void
    {
        Plugin::getInstance()->getPrices()->createOrUpdatePrice(
            StripeApiObjectFactory::price($stripeId, 'prod_for_checkout', [
                'type' => $type,
                'recurring' => $type === 'recurring' ? ['interval' => 'month', 'interval_count' => 1] : null,
            ])
        );
    }
}
