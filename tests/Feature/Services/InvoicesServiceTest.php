<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\tests\Feature\Services;

use craft\stripe\Plugin;
use craft\stripe\services\Api;
use craft\stripe\tests\Helpers\StripeApiObjectFactory;
use craft\stripe\tests\TestCase;

class InvoicesServiceTest extends TestCase
{
    public function testCreateOrUpdateInvoiceCreatesAndUpdatesRecord(): void
    {
        $this->syncInvoice('in_update', ['status' => 'draft']);
        $this->syncInvoice('in_update', ['status' => 'paid']);

        $invoice = Plugin::getInstance()->getInvoices()->getInvoiceById('in_update');

        $this->assertNotNull($invoice);
        $this->assertSame('paid', $invoice->data['status']);
    }

    public function testGetInvoiceByIdReturnsMatch(): void
    {
        $this->syncInvoice('in_findme');

        $invoice = Plugin::getInstance()->getInvoices()->getInvoiceById('in_findme');

        $this->assertNotNull($invoice);
        $this->assertSame('in_findme', $invoice->stripeId);
    }

    public function testDeleteInvoiceByStripeIdRemovesRecord(): void
    {
        $this->syncInvoice('in_delete');
        $this->assertNotNull(Plugin::getInstance()->getInvoices()->getInvoiceById('in_delete'));

        Plugin::getInstance()->getInvoices()->deleteInvoiceByStripeId('in_delete');

        $this->assertNull(Plugin::getInstance()->getInvoices()->getInvoiceById('in_delete'));
    }

    public function testSyncAllInvoicesCreatesFromMockedApi(): void
    {
        $api = $this->mockComponent('api', Api::class);
        $api->method('fetchAllInvoices')->willReturn([
            StripeApiObjectFactory::invoice('in_from_stripe'),
        ]);

        $count = Plugin::getInstance()->getInvoices()->syncAllInvoices();

        $this->assertSame(1, $count);
        $this->assertNotNull(Plugin::getInstance()->getInvoices()->getInvoiceById('in_from_stripe'));
    }

    public function testGetTableDataFormatsInvoiceWithNumber(): void
    {
        $this->syncInvoice('in_table', ['number' => 'INV-001', 'due_date' => 1700000000]);

        $invoice = Plugin::getInstance()->getInvoices()->getInvoiceById('in_table');
        $tableData = Plugin::getInstance()->getInvoices()->getTableData([$invoice]);

        $this->assertCount(1, $tableData);
        $this->assertSame('INV-001', $tableData[0]['title']);
        $this->assertSame('customer@example.com', $tableData[0]['customerEmail']);
        $this->assertSame($invoice->getStripeEditUrl(), $tableData[0]['url']);
        $this->assertSame('2023-11-14', $tableData[0]['due']);
    }

    public function testGetTableDataFallsBackToDraftTitleWhenNumberMissing(): void
    {
        $this->syncInvoice('in_draft', ['number' => null, 'due_date' => null]);

        $invoice = Plugin::getInstance()->getInvoices()->getInvoiceById('in_draft');
        $tableData = Plugin::getInstance()->getInvoices()->getTableData([$invoice]);

        $this->assertSame('Draft', $tableData[0]['title']);
        $this->assertSame('', $tableData[0]['due']);
    }

    public function testGetTableDataDoesNotDivideZeroDecimalCurrencyAmount(): void
    {
        $this->syncInvoice('in_jpy', ['currency' => 'jpy', 'total' => 1000]);

        $invoice = Plugin::getInstance()->getInvoices()->getInvoiceById('in_jpy');
        $tableData = Plugin::getInstance()->getInvoices()->getTableData([$invoice]);

        // asCurrency(1000, 'jpy') should reflect the undivided amount (1,000), not 1000/100 = 10.
        $this->assertStringContainsString('1,000', $tableData[0]['amount']);
        $this->assertStringNotContainsString('10.00', $tableData[0]['amount']);
    }

    public function testGetTableDataConvertsUgxAndThreeDecimalCurrencyAmounts(): void
    {
        $this->syncInvoice('in_ugx', ['currency' => 'ugx', 'total' => 500]);
        $this->syncInvoice('in_kwd', ['currency' => 'kwd', 'total' => 5000]);

        $invoices = Plugin::getInstance()->getInvoices();
        $tableData = $invoices->getTableData([
            $invoices->getInvoiceById('in_ugx'),
            $invoices->getInvoiceById('in_kwd'),
        ]);

        $this->assertStringEndsWith('5', $tableData[0]['amount']);
        $this->assertStringNotContainsString('500', $tableData[0]['amount']);
        $this->assertStringEndsWith('5.000', $tableData[1]['amount']);
    }

    private function syncInvoice(string $stripeId, array $overrides = []): void
    {
        Plugin::getInstance()->getInvoices()->createOrUpdateInvoice(
            StripeApiObjectFactory::invoice($stripeId, $overrides)
        );
    }
}
