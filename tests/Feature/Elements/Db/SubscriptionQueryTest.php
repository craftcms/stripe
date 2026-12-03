<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\tests\Feature\Elements\Db;

use Craft;
use craft\elements\User;
use craft\stripe\elements\Price;
use craft\stripe\elements\Subscription;
use craft\stripe\Plugin;
use craft\stripe\tests\Helpers\StripeApiObjectFactory;
use craft\stripe\tests\TestCase;

class SubscriptionQueryTest extends TestCase
{
    private bool $originalCreateUserIfMissing;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep syncs from calling the Stripe API to create users for the seeded customers.
        $settings = Plugin::getInstance()->getSettings();
        $this->originalCreateUserIfMissing = $settings->createUserIfMissing;
        $settings->createUserIfMissing = false;
    }

    protected function tearDown(): void
    {
        Plugin::getInstance()->getSettings()->createUserIfMissing = $this->originalCreateUserIfMissing;

        parent::tearDown();
    }

    public function testStripeStatusFiltersByStatus(): void
    {
        $this->seedSubscription('sub_active', 'active');
        $this->seedSubscription('sub_canceled', 'canceled');

        $stripeIds = array_map(
            fn(Subscription $subscription) => $subscription->stripeId,
            Subscription::find()->stripeStatus('active')->all()
        );

        $this->assertContains('sub_active', $stripeIds);
        $this->assertNotContains('sub_canceled', $stripeIds);
    }

    public function testStripeStatusAcceptsArrayOfStatuses(): void
    {
        $this->seedSubscription('sub_active2', 'active');
        $this->seedSubscription('sub_trialing2', 'trialing');
        $this->seedSubscription('sub_canceled2', 'canceled');

        $stripeIds = array_map(
            fn(Subscription $subscription) => $subscription->stripeId,
            Subscription::find()->stripeStatus(['active', 'trialing'])->all()
        );

        $this->assertContains('sub_active2', $stripeIds);
        $this->assertContains('sub_trialing2', $stripeIds);
        $this->assertNotContains('sub_canceled2', $stripeIds);
    }

    public function testStripeIdFindsTheRightSubscription(): void
    {
        $this->seedSubscription('sub_findme', 'active');

        $result = Subscription::find()->stripeId('sub_findme')->one();

        $this->assertNotNull($result);
        $this->assertSame('sub_findme', $result->stripeId);
    }

    public function testUserEmailOnlyReturnsThatCustomersSubscriptions(): void
    {
        $this->seedTwoCustomersWithSubscriptions();

        $this->assertSame(['sub_alice'], $this->stripeIds(Subscription::find()->userEmail('alice@example.com')));
    }

    public function testUserOnlyReturnsThatUsersSubscriptions(): void
    {
        $this->seedTwoCustomersWithSubscriptions();
        $alice = $this->createUser('alice@example.com');

        $this->assertSame(['sub_alice'], $this->stripeIds(Subscription::find()->user($alice)));
        $this->assertSame(['sub_alice'], $this->stripeIds(Subscription::find()->user($alice->id)));
    }

    public function testUserIdOnlyReturnsThatUsersSubscriptions(): void
    {
        $this->seedTwoCustomersWithSubscriptions();
        $bob = $this->createUser('bob@example.com');

        $this->assertSame(['sub_bob'], $this->stripeIds(Subscription::find()->userId($bob->id)));
    }

    public function testUserIdForMissingUserReturnsNothing(): void
    {
        $this->seedTwoCustomersWithSubscriptions();

        $this->assertSame([], $this->stripeIds(Subscription::find()->userId(999999)));
    }

    public function testIsSuspendedReturnsOnlySuspendedSubscriptions(): void
    {
        $this->seedSubscription('sub_s_active', 'active');
        $this->seedSubscription('sub_s_trialing', 'trialing');
        $this->seedSubscription('sub_s_canceled', 'canceled');
        $this->seedSubscription('sub_s_past_due', 'past_due');

        $suspended = $this->stripeIds(Subscription::find()->isSuspended());
        $this->assertContains('sub_s_past_due', $suspended);
        $this->assertNotContains('sub_s_active', $suspended);
        $this->assertNotContains('sub_s_trialing', $suspended);
        $this->assertNotContains('sub_s_canceled', $suspended);

        $notSuspended = $this->stripeIds(Subscription::find()->isSuspended(false));
        $this->assertContains('sub_s_active', $notSuspended);
        $this->assertContains('sub_s_trialing', $notSuspended);
        $this->assertContains('sub_s_canceled', $notSuspended);
        $this->assertNotContains('sub_s_past_due', $notSuspended);
    }

    public function testPriceFiltersMatchSubscriptionsContainingThatPrice(): void
    {
        Plugin::getInstance()->getProducts()->createOrUpdateProduct(StripeApiObjectFactory::product('prod_sub_query'));
        foreach (['price_monthly', 'price_yearly', 'price_addon'] as $priceId) {
            Plugin::getInstance()->getPrices()->createOrUpdatePrice(
                StripeApiObjectFactory::price($priceId, 'prod_sub_query')
            );
        }

        $this->seedSubscription('sub_monthly', 'active', ['items' => $this->items(['price_monthly', 'price_addon'])]);
        $this->seedSubscription('sub_yearly', 'active', ['items' => $this->items(['price_yearly'])]);

        $monthlyPrice = Price::find()->stripeId('price_monthly')->one();

        $this->assertSame(['sub_monthly'], $this->stripeIds(Subscription::find()->stripePriceId('price_monthly')));
        $this->assertSame(['sub_monthly'], $this->stripeIds(Subscription::find()->stripePriceId('price_addon')));
        $this->assertSame(['sub_monthly'], $this->stripeIds(Subscription::find()->priceId($monthlyPrice->id)));
        $this->assertSame(['sub_monthly'], $this->stripeIds(Subscription::find()->price($monthlyPrice)));
        $this->assertSame(
            ['sub_monthly', 'sub_yearly'],
            $this->stripeIds(Subscription::find()->stripePriceId(['price_monthly', 'price_yearly']))
        );
    }

    /**
     * Two customers, each with one subscription.
     */
    private function seedTwoCustomersWithSubscriptions(): void
    {
        $customers = Plugin::getInstance()->getCustomers();
        $customers->createOrUpdateCustomer(StripeApiObjectFactory::customer('cus_alice', 'alice@example.com'));
        $customers->createOrUpdateCustomer(StripeApiObjectFactory::customer('cus_bob', 'bob@example.com'));

        $this->seedSubscription('sub_alice', 'active', ['customer' => 'cus_alice']);
        $this->seedSubscription('sub_bob', 'active', ['customer' => 'cus_bob']);
    }

    private function createUser(string $email): User
    {
        $user = new User();
        $user->username = $email;
        $user->email = $email;

        $this->assertTrue(Craft::$app->getElements()->saveElement($user), json_encode($user->getErrors()));

        return $user;
    }

    /**
     * @param string[] $priceIds
     */
    private function items(array $priceIds): array
    {
        return [
            'data' => array_map(fn(string $priceId) => ['id' => "si_$priceId", 'price' => ['id' => $priceId]], $priceIds),
        ];
    }

    /**
     * @return string[] Sorted Stripe IDs of the subscriptions the query finds.
     */
    private function stripeIds(\craft\stripe\elements\db\SubscriptionQuery $query): array
    {
        $stripeIds = array_map(fn(Subscription $subscription) => $subscription->stripeId, $query->all());
        sort($stripeIds);

        return $stripeIds;
    }

    private function seedSubscription(string $stripeId, string $status, array $overrides = []): void
    {
        $stripeSubscription = StripeApiObjectFactory::subscription($stripeId, array_merge([
            'status' => $status,
            'description' => "Test subscription $stripeId",
        ], $overrides));

        $this->assertTrue(Plugin::getInstance()->getSubscriptions()->createOrUpdateSubscription($stripeSubscription));
    }
}
