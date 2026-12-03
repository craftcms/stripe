<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\tests;

use Craft;
use craft\enums\CmsEdition;
use craft\web\Application;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Lightweight base test case for tests that need Craft's service locator and the Stripe
 * plugin instance, but not a live database.
 *
 * Boots Craft the same way {@see TestCase} does, but doesn't install Craft or the plugin, and
 * doesn't wrap tests in a DB transaction. `Plugin::$plugin` is still initialized via
 * `createPlugin()`, which — unlike `installPlugin()` — only instantiates the plugin module
 * (triggering its `init()`) without writing to the database or project config.
 */
class UnitTestCase extends BaseTestCase
{
    /**
     * The app this class booted - see {@see TestCase::$bootedApp} for why this isn't a bool.
     */
    private static ?Application $bootedApp = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$bootedApp !== null && Craft::$app === self::$bootedApp) {
            return;
        }

        TestCase::resetAppState();

        /** @var Application $app */
        $app = Craft::createObject(TestCase::createTestCraftObjectConfig());
        Craft::$app = $app;

        Craft::$app->setEdition(CmsEdition::Pro);

        if (!Craft::$app->getPlugins()->getPlugin('stripe')) {
            Craft::$app->getPlugins()->createPlugin('stripe');
        }

        self::$bootedApp = Craft::$app;
    }
}
