<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\mcp\elements;

use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\mcp\elements\BaseElementAdapter;
use Mcp\Exception\ToolCallException;

/**
 * Exposes a Stripe element type through Craft’s `elements_*` MCP tools.
 *
 * Stripe owns the synced attributes, so MCP clients can’t create these elements or change their attributes. Subclasses
 * decide whether clients can change custom field values.
 *
 * @since 1.9.0
 */
abstract class BaseAdapter extends BaseElementAdapter
{
    protected function updateAttributesSchema(): array
    {
        return [
            'type' => 'object',
            'description' => 'Stripe owns these elements’ attributes, so none can be changed.',
            'additionalProperties' => false,
        ];
    }

    protected function notes(): array
    {
        return [
            sprintf('%s are synced from Stripe. Change their Stripe data in Stripe; the next sync overwrites changes made in Craft.', static::elementType()::pluralDisplayName()),
            'Listing and reading them requires the accessPlugin-stripe permission.',
        ];
    }

    public function listQuery(User $actor): ElementQueryInterface
    {
        if (!$actor->can('accessPlugin-stripe')) {
            throw new ToolCallException(sprintf('You are not authorized to view %s.', static::elementType()::pluralLowerDisplayName()));
        }

        return parent::listQuery($actor);
    }

    protected function findQuery(): ElementQueryInterface
    {
        return static::elementType()::find()->status(null);
    }
}
