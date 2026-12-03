<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\tests;

use Craft;
use craft\db\Connection;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\Db as DbHelper;
use craft\migrations\Install;
use craft\models\Site;
use craft\services\Config;
use craft\stripe\Plugin;
use craft\stripe\services\Api;
use craft\test\TestSetup;
use craft\web\Application;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Collection as StripeCollection;
use Stripe\Service\Checkout\CheckoutServiceFactory;
use Stripe\Service\Checkout\SessionService as CheckoutSessionService;
use Stripe\StripeClient;
use yii\base\Event;
use yii\db\Transaction;

/**
 * Base test case for tests that need a booted Craft application and database.
 *
 * Boots Craft once per test run against the `tests/_craft` fixture install (an empty schema,
 * migrated by installing the plugin below), then wraps each test in a DB transaction that's
 * rolled back afterwards. Tests seed their own fixture data via the real plugin services (see
 * `craft\stripe\tests\Helpers\StripeApiObjectFactory`), so no pre-seeded DB dump is needed.
 */
class TestCase extends BaseTestCase
{
    /**
     * The app this class booted. Compared against `Craft::$app` rather than tracked with a bool,
     * since {@see UnitTestCase} boots its own app - if a unit test class runs in between, this
     * class needs to boot again rather than keep running against the non-installed app.
     */
    private static ?Application $bootedApp = null;

    private Transaction $transaction;

    /** @var array<string, string> Component ID => original class, for restoring in tearDown() */
    private array $mockedComponents = [];

    /**
     * This runs before each test class.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$bootedApp !== null && Craft::$app === self::$bootedApp) {
            return;
        }

        self::resetAppState();

        // Wipe the DB before booting Craft - otherwise the app loads the previous run's installed
        // plugins on init, and installPlugin() below would think Stripe is already installed.
        /** @var Connection $db */
        $db = Craft::createObject(array_merge(
            App::dbConfig(self::createConfigService()->getDb()),
            // There's no app yet to resolve the default `cache` component from.
            ['schemaCache' => null],
        ));
        TestSetup::cleanseDb($db);
        $db->close();

        /** @var Application $app */
        $app = Craft::createObject(self::createTestCraftObjectConfig());
        Craft::$app = $app;

        self::setUpDb();

        Craft::$app->setEdition(CmsEdition::Pro);

        if (!Craft::$app->getPlugins()->getPlugin('stripe')) {
            ob_start();
            Craft::$app->getPlugins()->installPlugin('stripe');
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        Craft::$app->getProjectConfig()->saveModifiedConfigData();

        self::$bootedApp = Craft::$app;
    }

    /**
     * This runs before each test method.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Craft::$app->getDb()->open();
        $this->transaction = Craft::$app->getDb()->beginTransaction();
    }

    /**
     * This runs after each test method.
     */
    protected function tearDown(): void
    {
        $this->transaction->rollBack();

        // Restore any plugin components swapped out via mockComponent()/partialMockComponent().
        foreach ($this->mockedComponents as $id => $class) {
            Plugin::getInstance()->set($id, $class);
        }
        $this->mockedComponents = [];

        // Craft::$app persists across tests in the same run, so a logged-in identity, or query/body
        // params/method set for a controller test, would otherwise leak into the next test.
        Craft::$app->getUser()->setIdentity(null);
        Craft::$app->getRequest()->setQueryParams([]);
        Craft::$app->getRequest()->setBodyParams([]);
        Craft::$app->getRequest()->setAcceptableContentTypes([]);
        unset($_SERVER['REQUEST_METHOD']);

        // Craft::$app->getResponse() is also a shared singleton — a controller action that set a
        // status code/format/data (e.g. asFailure()'s setStatusCode(400)) would otherwise leak too.
        $response = Craft::$app->getResponse();
        $response->setStatusCode(200);
        $response->format = \yii\web\Response::FORMAT_HTML;
        $response->data = null;
        $response->content = null;

        parent::tearDown();
    }

    /**
     * Logs in as the admin user created when Craft was installed into the test database, so
     * controller tests can pass permission checks without creating a user.
     */
    protected function loginAsAdmin(): User
    {
        /** @var User $admin */
        $admin = User::find()->admin()->status(null)->one();
        Craft::$app->getUser()->setIdentity($admin);

        return $admin;
    }

    /**
     * Swaps a plugin component (e.g. `'api'`) for a full mock, automatically restored in tearDown().
     *
     * @param string $id Component ID as registered in `Plugin::config()`
     * @param class-string $class
     * @return MockObject
     */
    protected function mockComponent(string $id, string $class): MockObject
    {
        $mock = $this->createMock($class);
        Plugin::getInstance()->set($id, $mock);
        $this->mockedComponents[$id] = $class;

        return $mock;
    }

    /**
     * Swaps a plugin component for a partial mock that only stubs the given methods, leaving
     * everything else calling through to the real implementation. Automatically restored in
     * tearDown(). Useful when a method under test calls other real methods on the same service.
     *
     * @param string $id Component ID as registered in `Plugin::config()`
     * @param class-string $class
     * @param string[] $onlyMethods
     * @return MockObject
     */
    protected function partialMockComponent(string $id, string $class, array $onlyMethods): MockObject
    {
        $mock = $this->getMockBuilder($class)
            ->onlyMethods($onlyMethods)
            ->getMock();
        Plugin::getInstance()->set($id, $mock);
        $this->mockedComponents[$id] = $class;

        return $mock;
    }

    /**
     * Swaps the Stripe client for one whose `checkout->sessions` service is faked, so no HTTP calls
     * are made. `create()` returns a session with a fake URL, and `all()` returns the given sessions.
     *
     * @param array|null $createdParams Filled with the params passed to `create()`
     * @param StripeCheckoutSession[] $existingSessions Sessions `all()` returns
     */
    protected function mockStripeCheckoutSessions(?array &$createdParams = null, array $existingSessions = []): void
    {
        $sessionService = $this->getMockBuilder(CheckoutSessionService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create', 'all'])
            ->getMock();
        $sessionService->method('create')->willReturnCallback(function($params) use (&$createdParams) {
            $createdParams = $params;

            return StripeCheckoutSession::constructFrom([
                'id' => 'cs_test',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test',
            ]);
        });
        $sessionService->method('all')->willReturn(StripeCollection::constructFrom([
            'object' => 'list',
            'data' => $existingSessions,
        ]));

        $checkout = $this->getMockBuilder(CheckoutServiceFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $checkout->method('getService')->with('sessions')->willReturn($sessionService);

        $stripe = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $stripe->method('getService')->with('checkout')->willReturn($checkout);

        $api = $this->mockComponent('api', Api::class);
        $api->method('getClient')->willReturn($stripe);
    }

    //////// all this could be shared between plugins ///////
    public static function createTestCraftObjectConfig(): array
    {
        $_SERVER['REMOTE_ADDR'] = '1.1.1.1';
        $_SERVER['REMOTE_PORT'] = 654321;

        $vendorPath = self::normalizePathSeparators(CRAFT_VENDOR_PATH);
        $srcPath = $vendorPath . '/craftcms/cms/src';

        $appType = 'web';

        // Normalize some Craft-defined path aliases.
        Craft::setAlias('@lib', self::normalizePathSeparators(Craft::getAlias('@lib')));
        Craft::setAlias('@config', self::normalizePathSeparators(Craft::getAlias('@config')));
        Craft::setAlias('@contentMigrations', self::normalizePathSeparators(Craft::getAlias('@contentMigrations')));
        Craft::setAlias('@storage', self::normalizePathSeparators(Craft::getAlias('@storage')));
        Craft::setAlias('@templates', self::normalizePathSeparators(Craft::getAlias('@templates')));
        Craft::setAlias('@translations', self::normalizePathSeparators(Craft::getAlias('@translations')));

        $configService = self::createConfigService();

        $config = ArrayHelper::merge(
            [
                'components' => [
                    'config' => $configService,
                ],
            ],
            require $srcPath . '/config/app.php',
            require $srcPath . '/config/app.' . $appType . '.php',
            $configService->getConfigFromFile('app'),
            $configService->getConfigFromFile("app.$appType")
        );

        if (defined('CRAFT_SITE')) {
            $config['components']['sites']['currentSite'] = CRAFT_SITE;
        }

        $config['vendorPath'] = $vendorPath;

        return ArrayHelper::merge($config, [
            'class' => Application::class,
            'id' => 'craft-test',
            'env' => 'test',
            'basePath' => $srcPath,
        ]);
    }

    /**
     * Clears process-global state a previously booted app leaves behind, the same way
     * `craft\test\CraftConnector::resetApplication()` does. In particular, `Sites::setCurrentSite()`
     * sets `$_SERVER['CRAFT_SITE']`, which the next app's request then tries to resolve - before
     * the site exists, if the DB was just cleansed.
     *
     * Also removes class-level event handlers, like `craft\test\TestSetup::tearDownCraft()` does.
     * The previous app's plugin registered them, and they'd otherwise keep running against the new
     * app - e.g. Stripe's `User::EVENT_AFTER_SAVE` handler fires while Craft installs the admin user,
     * before the plugin exists in the new app.
     *
     * Also clears the DB connection `craft\helpers\Db` caches statically. Otherwise Craft keeps
     * writing through the previous app's connection (e.g. `elements_owners` upserts), which then
     * waits forever on the row locks held by the test's transaction on the new app's connection.
     */
    public static function resetAppState(): void
    {
        DbHelper::reset();
        unset($_SERVER['CRAFT_SITE'], $_SERVER['CRAFT_SITE_UPPER']);
        Event::offAll();
    }

    protected static function createConfigService(): Config
    {
        $configService = new Config();
        $configService->env = 'test';
        $configService->configDir = CRAFT_CONFIG_PATH;
        $configService->appDefaultsDir = CRAFT_VENDOR_PATH . '/craftcms/cms/src/config/defaults';

        return $configService;
    }

    protected static function normalizePathSeparators(mixed $path): string|false
    {
        return is_string($path) ? str_replace("\\", '/', $path) : false;
    }

    protected static function setUpDb(): void
    {
        $db = Craft::$app->getDb();
        $db->schemaCache = false;
        $db->emulatePrepare = false;

        if ($db->schema->getTableNames() === []) {
            $site = new Site([
                'name' => 'Craft test site',
                'handle' => 'defaultSite',
                'hasUrls' => true,
                'baseUrl' => TestSetup::SITE_URL,
                'language' => 'en-US',
                'primary' => true,
            ]);

            $migration = new Install([
                'db' => $db,
                'username' => TestSetup::USERNAME,
                'password' => 'craftcms2018!!',
                'email' => 'support@craftcms.com',
                'site' => $site,
                // Also requires `Craft::$app` (for `getProjectConfig()`), and this package
                // doesn't seed a `config/project/` folder for tests, so there's nothing to apply.
                'applyProjectConfigYaml' => false,
            ]);

            ob_start(); // don't show migration logs
            try {
                $migration->up(true);
            } catch (\Throwable $e) {
                ob_end_clean(); // don't show migration logs
                TestSetup::cleanseDb($db);
                throw $e;
            } finally { // don't show migration logs
                if (ob_get_level() > 0) {
                    ob_end_clean();
                }
            }
        }
    }
}
