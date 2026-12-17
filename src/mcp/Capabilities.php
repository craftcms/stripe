<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\stripe\mcp;

use craft\helpers\DateTimeHelper;
use craft\mcp\attributes\RequiresPermission;
use craft\stripe\helpers\Price as PriceHelper;
use craft\stripe\models\Customer;
use craft\stripe\models\Invoice;
use craft\stripe\models\PaymentMethod;
use craft\stripe\Plugin;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Read-only MCP tools for the Stripe data the plugin stores outside elements.
 *
 * The tools return chosen fields instead of the stored Stripe objects. Those objects include hosted invoice and PDF
 * links that work without signing in, and payment methods’ billing details.
 *
 * @since 1.9.0
 */
class Capabilities
{
    private const DefaultInvoiceLimit = 25;

    /**
     * @param string|null $email Customer email address.
     * @param string|null $customerId Stripe customer ID, such as cus_abc123.
     * @return array{customers: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'stripe_customers_get',
        description: 'Finds Stripe customers by email address or Stripe customer ID. Provide exactly one.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessPlugin-stripe')]
    public function customers(?string $email = null, ?string $customerId = null): array
    {
        $this->requireOne($email, $customerId);
        $service = Plugin::getInstance()->getCustomers();
        $customers = $email !== null
            ? array_values($service->getCustomersByEmail($email))
            : array_filter([$service->getCustomerByStripeId($customerId)]);

        return ['customers' => array_map($this->serializeCustomer(...), $customers)];
    }

    /**
     * @param string|null $email Customer email address.
     * @param string|null $customerId Stripe customer ID, such as cus_abc123.
     * @param int $limit Maximum number of invoices to return, newest first.
     * @return array{count: int, invoices: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'stripe_invoices_list',
        description: 'Lists a Stripe customer’s invoices, newest first, by email address or Stripe customer ID. Provide exactly one.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessPlugin-stripe')]
    public function invoices(?string $email = null, ?string $customerId = null, int $limit = self::DefaultInvoiceLimit): array
    {
        $this->requireOne($email, $customerId);
        $service = Plugin::getInstance()->getInvoices();
        $invoices = $email !== null ? $service->getInvoicesByEmail($email) : $service->getInvoicesByCustomerId($customerId);
        usort($invoices, static fn(Invoice $a, Invoice $b): int => ($b->getData()['created'] ?? 0) <=> ($a->getData()['created'] ?? 0));

        return [
            'count' => count($invoices),
            'invoices' => array_map($this->serializeInvoice(...), array_slice($invoices, 0, max(1, $limit))),
        ];
    }

    /**
     * @param string|null $email Customer email address.
     * @param string|null $customerId Stripe customer ID, such as cus_abc123.
     * @return array{paymentMethods: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'stripe_payment_methods_list',
        description: 'Lists a Stripe customer’s saved payment methods by email address or Stripe customer ID. Provide exactly one.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessPlugin-stripe')]
    public function paymentMethods(?string $email = null, ?string $customerId = null): array
    {
        $this->requireOne($email, $customerId);
        $service = Plugin::getInstance()->getPaymentMethods();
        $paymentMethods = $email !== null ? $service->getPaymentMethodsByEmail($email) : $service->getPaymentMethodsByCustomerId($customerId);

        return ['paymentMethods' => array_map($this->serializePaymentMethod(...), array_values($paymentMethods))];
    }

    private function requireOne(?string $email, ?string $customerId): void
    {
        if (($email === null || $email === '') === ($customerId === null || $customerId === '')) {
            throw new ToolCallException('Provide exactly one of: email, customerId.');
        }
    }

    /** @return array<string, mixed> */
    private function serializeCustomer(Customer $customer): array
    {
        $data = $customer->getData();

        return [
            'customerId' => $customer->stripeId,
            'email' => $data['email'] ?? $customer->email,
            'name' => $data['name'] ?? null,
            'currency' => $data['currency'] ?? null,
            'delinquent' => $data['delinquent'] ?? null,
            'created' => $this->date($data['created'] ?? null),
            'stripeEditUrl' => $customer->getStripeEditUrl(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeInvoice(Invoice $invoice): array
    {
        $data = $invoice->getData();
        $currency = $data['currency'] ?? null;

        return [
            'invoiceId' => $invoice->stripeId,
            'number' => $data['number'] ?? null,
            'status' => $data['status'] ?? null,
            'currency' => $currency,
            'total' => $this->amount($data['total'] ?? null, $currency),
            'amountDue' => $this->amount($data['amount_due'] ?? null, $currency),
            'amountPaid' => $this->amount($data['amount_paid'] ?? null, $currency),
            'customerId' => $data['customer'] ?? null,
            'customerEmail' => $data['customer_email'] ?? null,
            'subscriptionId' => $data['subscription'] ?? $data['parent']['subscription_details']['subscription'] ?? null,
            'created' => $this->date($data['created'] ?? null),
            'dueDate' => $this->date($data['due_date'] ?? null),
            'stripeEditUrl' => $invoice->getStripeEditUrl(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializePaymentMethod(PaymentMethod $paymentMethod): array
    {
        $data = $paymentMethod->getData();
        $type = $data['type'] ?? null;
        $details = $type !== null ? ($data[$type] ?? []) : [];

        return [
            'paymentMethodId' => $paymentMethod->stripeId,
            'type' => $type,
            'brand' => $details['brand'] ?? null,
            'last4' => $details['last4'] ?? null,
            'expMonth' => $details['exp_month'] ?? null,
            'expYear' => $details['exp_year'] ?? null,
            'customerId' => $data['customer'] ?? null,
            'created' => $this->date($data['created'] ?? null),
            'stripeEditUrl' => $paymentMethod->getStripeEditUrl(),
        ];
    }

    /**
     * Converts a Stripe amount from the currency’s minor unit to its major unit.
     */
    private function amount(?int $amount, ?string $currency): int|float|null
    {
        if ($amount === null || $currency === null) {
            return $amount;
        }

        return in_array(strtolower($currency), PriceHelper::$zeroDecimalCurrencies, true) ? $amount : $amount / 100;
    }

    private function date(?int $timestamp): ?string
    {
        return $timestamp !== null ? (DateTimeHelper::toIso8601($timestamp) ?: null) : null;
    }
}
