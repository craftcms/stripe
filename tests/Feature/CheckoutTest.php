<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Stripe\Checkout;
use CraftCms\Stripe\Elements\Subscription;
use CraftCms\Stripe\Events\CheckoutSessionCreating;
use CraftCms\Stripe\Plugin;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    // Solo only allows the one admin account
    Edition::set(Edition::Pro);
    $this->artisan('stripe:sync', ['type' => 'all'])->assertSuccessful();
});

it('picks the checkout mode from the line items’ prices', function (array $prices, string $mode) {
    $lineItems = array_map(fn (string $price) => ['price' => $price, 'quantity' => 1], $prices);

    $this->post('/actions/stripe/checkout', ['lineItems' => $lineItems, 'customer' => 'false'])
        ->assertRedirectContains('https://checkout.stripe.test/c/pay/');

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session['mode'])->toBe($mode)
        ->and(array_column($session['line_items'], 'price'))->toBe($prices)
        ->and($session)->not->toHaveKeys(['customer', 'customer_email'])
        ->and($session['success_url'])->toBe('https://localhost/thanks');
})->with([
    'one-time only' => [['price_ebook'], 'payment'],
    'recurring' => [['price_basic_monthly'], 'subscription'],
    'mixed' => [['price_ebook', 'price_pro_monthly'], 'subscription'],
]);

it('returns to the page that posted the checkout when no URL is set', function () {
    // Settings may already be loaded, or be loaded again from config for the request
    config(['craft.stripe.defaultCancelUrl' => null]);
    Plugin::getInstance()->getSettings()->defaultCancelUrl = null;

    $this->post('/pricing?plan=pro', [
        'action' => 'stripe/checkout',
        'lineItems' => [['price' => 'price_ebook', 'quantity' => 1]],
        'customer' => 'false',
    ])->assertRedirectContains('https://checkout.stripe.test/c/pay/');

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session['cancel_url'])->toBe('http://localhost/pricing?plan=pro')
        ->and($session['success_url'])->toBe('https://localhost/thanks');
});

it('checks out as the current user’s Stripe customer', function () {
    actingAs(UserModel::factory()->createElement(['email' => 'alice@example.com']));

    $this->post('/actions/stripe/checkout', ['lineItems' => [['price' => 'price_ebook', 'quantity' => 2]]])
        ->assertRedirect();

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session['customer'])->toBe('cus_alice')
        ->and($session['line_items'][0]['quantity'])->toBe(2);
});

it('sends the email of a user who isn’t a Stripe customer yet', function () {
    actingAs(UserModel::factory()->createElement(['email' => 'bob@example.com']));

    $this->post('/actions/stripe/checkout', ['lineItems' => [['price' => 'price_ebook', 'quantity' => 1]]])
        ->assertRedirect();

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session['customer_email'])->toBe('bob@example.com')
        ->and($session)->not->toHaveKey('customer');
});

it('ignores line items without a quantity', function () {
    $this->post('/actions/stripe/checkout', ['lineItems' => [['price' => 'price_ebook', 'quantity' => 0]]]);

    expect($this->stripe->requestsTo('POST', '/v1/checkout/sessions'))->toBe([]);
});

it('checks out only the line items with a quantity', function () {
    $this->post('/actions/stripe/checkout', [
        'lineItems' => [
            ['price' => 'price_ebook', 'quantity' => 0],
            ['price' => 'price_basic_monthly', 'quantity' => 1],
        ],
        'customer' => 'false',
    ])->assertRedirectContains('https://checkout.stripe.test/c/pay/');

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session['line_items'])->toBe([['price' => 'price_basic_monthly', 'quantity' => 1]]);
});

it('saves no draft for custom fields on a one-time checkout', function () {
    $this->post('/actions/stripe/checkout', [
        'lineItems' => [['price' => 'price_ebook', 'quantity' => 1]],
        'fields' => ['foo' => 'bar'],
        'customer' => 'false',
    ])->assertRedirect();

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session)->not->toHaveKey('metadata')
        ->and(Subscription::find()->drafts()->status(null)->exists())->toBeFalse();
});

it('saves an unpublished draft for custom fields on a subscription checkout', function () {
    $this->post('/actions/stripe/checkout', [
        'lineItems' => [['price' => 'price_basic_monthly', 'quantity' => 1]],
        'fields' => ['foo' => 'bar'],
        'customer' => 'false',
    ])->assertRedirect();

    $uid = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0]['metadata']['craftSubscriptionUid'] ?? null;
    $draft = Subscription::find()->uid($uid)->drafts()->status(null)->one();

    expect($uid)->not->toBeNull()
        ->and($draft?->getIsUnpublishedDraft())->toBeTrue();
});

it('sends the line items, URLs and params to Stripe', function () {
    $url = app(Checkout::class)->getCheckoutUrl(
        ['first' => ['price' => 'price_ebook', 'quantity' => 2]],
        'alice@example.com',
        'checkout/thanks',
        'checkout/cancel',
        ['metadata' => ['foo' => 'bar']],
    );

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($url)->toStartWith('https://checkout.stripe.test/c/pay/')
        // Line items are re-indexed, so Stripe gets a list
        ->and($session['line_items'])->toBe([['price' => 'price_ebook', 'quantity' => 2]])
        ->and($session['mode'])->toBe('payment')
        ->and($session['customer'])->toBe('cus_alice')
        ->and($session['success_url'])->toBe(Url::siteUrl('checkout/thanks'))
        ->and($session['cancel_url'])->toBe(Url::siteUrl('checkout/cancel'))
        ->and($session['metadata'])->toBe(['foo' => 'bar']);
});

it('lets listeners change the params, but sets the mode from the final line items', function () {
    Event::listen(function (CheckoutSessionCreating $event) {
        $event->params['line_items'][] = ['price' => 'price_basic_monthly', 'quantity' => 1];
        $event->params['mode'] = 'payment';
        $event->params['allow_promotion_codes'] = true;
    });

    app(Checkout::class)->getCheckoutUrl([['price' => 'price_ebook', 'quantity' => 1]], false);

    $session = $this->stripe->requestsTo('POST', '/v1/checkout/sessions')[0];

    expect($session['line_items'])->toHaveCount(2)
        ->and($session['allow_promotion_codes'])->toBe('true')
        ->and($session['mode'])->toBe('subscription');
});
