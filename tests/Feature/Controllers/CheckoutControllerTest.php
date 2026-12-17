<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\tests\Feature\Controllers;

use Craft;
use craft\stripe\controllers\CheckoutController;
use craft\stripe\elements\Subscription;
use craft\stripe\Plugin;
use craft\stripe\tests\Helpers\StripeApiObjectFactory;
use craft\stripe\tests\TestCase;
use Stripe\Checkout\Session as StripeCheckoutSession;
use yii\web\Response;

class CheckoutControllerTest extends TestCase
{
    private bool $originalCreateUserIfMissing;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep subscription syncs from calling the Stripe API to create users.
        $settings = Plugin::getInstance()->getSettings();
        $this->originalCreateUserIfMissing = $settings->createUserIfMissing;
        $settings->createUserIfMissing = false;

        Plugin::getInstance()->getProducts()->createOrUpdateProduct(
            StripeApiObjectFactory::product('prod_checkout_controller')
        );
        $this->seedPrice('price_cc_onetime', 'one_time');
        $this->seedPrice('price_cc_recurring', 'recurring');
    }

    protected function tearDown(): void
    {
        Plugin::getInstance()->getSettings()->createUserIfMissing = $this->originalCreateUserIfMissing;

        parent::tearDown();
    }

    public function testCheckoutFailsWhenNoLineItemHasAQuantity(): void
    {
        $this->mockStripeCheckoutSessions($params);

        $response = $this->postCheckout([
            'lineItems' => [['price' => 'price_cc_onetime', 'quantity' => 0]],
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($params, 'No checkout session should be started.');
    }

    public function testCheckoutDropsZeroQuantityItemsAndRedirectsToStripe(): void
    {
        $this->mockStripeCheckoutSessions($params);

        $response = $this->postCheckout([
            'lineItems' => [
                ['price' => 'price_cc_onetime', 'quantity' => 0],
                ['price' => 'price_cc_recurring', 'quantity' => 1],
            ],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test', $response->getHeaders()->get('location'));
        $this->assertSame([['price' => 'price_cc_recurring', 'quantity' => 1]], $params['line_items']);
    }

    public function testCheckoutWithFieldsForOneTimePaymentCreatesNoDraft(): void
    {
        $this->mockStripeCheckoutSessions($params);

        $this->postCheckout([
            'lineItems' => [['price' => 'price_cc_onetime', 'quantity' => 1]],
            'fields' => ['foo' => 'bar'],
        ]);

        $this->assertArrayNotHasKey('metadata', $params);
    }

    public function testCheckoutWithFieldsForSubscriptionLinksTheDraftToTheNewSubscription(): void
    {
        $this->mockStripeCheckoutSessions($params);

        $this->postCheckout([
            'lineItems' => [['price' => 'price_cc_recurring', 'quantity' => 1]],
            'fields' => ['foo' => 'bar'],
        ]);

        // The controller saves an unpublished draft and sends its uid to Stripe.
        $uid = $params['metadata']['craftSubscriptionUid'] ?? null;
        $this->assertNotNull($uid, 'The draft uid should be stored on the checkout session.');

        /** @var Subscription|null $draft */
        $draft = Subscription::find()->uid($uid)->drafts()->status(null)->one();
        $this->assertNotNull($draft);
        $this->assertTrue($draft->getIsUnpublishedDraft());

        // Later, the `customer.subscription.created` webhook finds that draft via the session...
        $this->mockStripeCheckoutSessions(existingSessions: [
            StripeCheckoutSession::constructFrom([
                'id' => 'cs_test',
                'metadata' => ['craftSubscriptionUid' => $uid],
            ]),
        ]);
        $stripeSubscription = StripeApiObjectFactory::subscription('sub_from_checkout');
        $subscriptions = Plugin::getInstance()->getSubscriptions();
        $found = $subscriptions->getUnsavedDraftByUid($stripeSubscription);
        $this->assertSame($draft->id, $found->id);

        // ...and publishes it as the subscription element, rather than creating a new one.
        $this->assertTrue($subscriptions->createOrUpdateSubscriptionElement($stripeSubscription, $found));
        $this->assertSame($draft->id, Subscription::find()->stripeId('sub_from_checkout')->one()?->id);
    }

    public function testGetUnsavedDraftByUidReturnsNewElementWhenThereIsNoCheckoutSession(): void
    {
        $this->mockStripeCheckoutSessions();

        $found = Plugin::getInstance()->getSubscriptions()->getUnsavedDraftByUid(
            StripeApiObjectFactory::subscription('sub_without_session')
        );

        $this->assertNull($found->id);
    }

    private function postCheckout(array $bodyParams): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setAcceptableContentTypes(['application/json' => ['q' => 1]]);
        // Checkout forms send these hashed, via `|hash`.
        $security = Craft::$app->getSecurity();
        Craft::$app->getRequest()->setBodyParams($bodyParams + [
            'successUrl' => $security->hashData('checkout/thanks'),
            'cancelUrl' => $security->hashData('checkout/cancel'),
        ]);

        $controller = new CheckoutController('checkout', Craft::$app);
        $controller->enableCsrfValidation = false;

        return $controller->runAction('checkout');
    }

    private function seedPrice(string $stripeId, string $type): void
    {
        Plugin::getInstance()->getPrices()->createOrUpdatePrice(
            StripeApiObjectFactory::price($stripeId, 'prod_checkout_controller', [
                'type' => $type,
                'recurring' => $type === 'recurring' ? ['interval' => 'month', 'interval_count' => 1] : null,
            ])
        );
    }
}
