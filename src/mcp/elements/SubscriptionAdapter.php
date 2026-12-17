<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\mcp\elements;

use craft\base\ElementInterface;
use craft\elements\User;
use craft\mcp\ElementQueryCriteria;
use craft\stripe\elements\Subscription;
use Mcp\Exception\ToolCallException;

/**
 * @since 1.9.0
 */
class SubscriptionAdapter extends BaseAdapter
{
    public static function handle(): string
    {
        return 'stripesubscriptions';
    }

    public static function elementType(): string
    {
        return Subscription::class;
    }

    protected function criteriaProperties(): array
    {
        return [
            'stripeId' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe subscription ID or IDs, such as sub_abc123.'],
            'stripeStatus' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe status, such as active, trialing, past_due, or canceled.'],
            'customerId' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe customer ID, such as cus_abc123.'],
            'userId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'ID of the Craft user whose email matches the Stripe customer.'],
            'userEmail' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe customer email address.'],
            'stripePriceId' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe ID of a subscribed price.'],
            'onTrial' => ['type' => 'boolean', 'description' => 'Whether the subscription is in its trial period.'],
            'isCanceled' => ['type' => 'boolean', 'description' => 'Whether the subscription is canceled.'],
            'hasStarted' => ['type' => 'boolean', 'description' => 'Whether the subscription has started.'],
            'nextPaymentDate' => ['type' => 'string', 'description' => 'Next payment date criteria, such as "< 2027-01-01".'],
        ];
    }

    protected function notes(): array
    {
        return [
            ...parent::notes(),
            'Subscriptions are read-only through MCP.',
        ];
    }

    public function update(ElementInterface $element, array $attributes, array $fields, User $actor): array
    {
        throw $this->readOnly();
    }

    public function prepareValidation(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        throw $this->readOnly();
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        throw $this->readOnly();
    }

    private function readOnly(): ToolCallException
    {
        return new ToolCallException('Stripe subscriptions are read-only through MCP.');
    }
}
