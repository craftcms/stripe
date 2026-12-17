<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\mcp\elements;

use craft\mcp\ElementQueryCriteria;
use craft\stripe\elements\Product;

/**
 * @since 1.9.0
 */
class ProductAdapter extends BaseAdapter
{
    public static function handle(): string
    {
        return 'stripeproducts';
    }

    public static function elementType(): string
    {
        return Product::class;
    }

    protected function criteriaProperties(): array
    {
        return [
            'stripeId' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe product ID or IDs, such as prod_abc123.'],
            'stripeStatus' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Stripe status: active or archived.'],
            'slug' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Product slug criteria.'],
        ];
    }

    protected function notes(): array
    {
        return [
            ...parent::notes(),
            'Only custom field values can be changed. Find a product’s prices with elements_list, type stripeprices, and the stripeProductId criteria.',
        ];
    }
}
