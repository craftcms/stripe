<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\mcp\elements;

use craft\mcp\ElementQueryCriteria;
use craft\stripe\elements\Price;

/**
 * @since 1.9.0
 */
class PriceAdapter extends BaseAdapter
{
    public static function handle(): string
    {
        return 'stripeprices';
    }

    public static function elementType(): string
    {
        return Price::class;
    }

    protected function criteriaProperties(): array
    {
        return [
            'stripeId' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe price ID or IDs, such as price_abc123.'],
            'stripeStatus' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe status: active or archived.'],
            'stripeProductId' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe ID of the price’s product.'],
            'type' => ['type' => 'string', 'enum' => ['one_time', 'recurring'], 'description' => 'Price type.'],
            'primaryCurrency' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Primary currency code, such as usd.'],
            'currency' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Currency code the price supports, such as usd.'],
            'unitAmount' => ['type' => ['number', 'string'], 'description' => 'Unit amount criteria in the currency’s major unit, such as 10 or "> 10".'],
        ];
    }

    protected function notes(): array
    {
        return [
            ...parent::notes(),
            'Only custom field values can be changed.',
        ];
    }
}
