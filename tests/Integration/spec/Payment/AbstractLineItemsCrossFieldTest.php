<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Payment;

use Mockery;
use Mollie\WooCommerce\Shared\Data;
use Mollie\WooCommerceTests\Integration\IntegrationMockedTestCase;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product_Simple;
use WC_Tax;

/**
 * Shared end-to-end coverage for the Mollie line-item builders (PaymentLines = Payments API,
 * OrderLines = Orders API), which share LineItemPriceCalculationTrait. Each concrete subclass wires
 * buildLines() to one builder, so every scenario below runs against BOTH — a bug in the shared trait
 * is a bug in both APIs (PIWOO-931).
 *
 * Every emitted line must satisfy the rules Mollie validates server-side (no documented tolerance — "any
 * deviations will result in an error"; rule 1 and 3 confirmed against the test API for PIWOO-842):
 *   Rule 1: vatAmount   == round(totalAmount * vatRate/(100+vatRate), prec), discount lines included
 *   Rule 2: totalAmount == round(unitPrice * quantity - discountAmount, prec)
 *   Rule 3: unitPrice   <= 0 for type discount, store_credit and gift_card
 * plus the order-level identity sum(line totalAmount) == round(order->get_total(), prec) that
 * process_mismatch() reconciles. prec = 0 for JPY/ISK, else 2.
 *
 * @group integration
 * @group payment-lines
 */
abstract class AbstractLineItemsCrossFieldTest extends IntegrationMockedTestCase
{
    private const PRODUCT_SKU = 'PIWOO_931_PRODUCT';

    private int $originalDecimals = 2;
    /** @var array<string, mixed> */
    private array $originalTaxOptions = [];

    /**
     * Build the Mollie line items for the given order through the builder under test.
     *
     * @return array<int, array<string, mixed>>
     */
    abstract protected function buildLines(WC_Order $order): array;

    public function setUp(): void
    {
        parent::setUp();

        $this->originalDecimals = (int) get_option('woocommerce_price_num_decimals', 2);
        $this->originalTaxOptions = [
            'woocommerce_calc_taxes' => get_option('woocommerce_calc_taxes'),
            'woocommerce_prices_include_tax' => get_option('woocommerce_prices_include_tax'),
            'woocommerce_tax_round_at_subtotal' => get_option('woocommerce_tax_round_at_subtotal'),
        ];

        // Deterministic arithmetic: taxes on, prices entered net, per-line tax rounding (WC default).
        update_option('woocommerce_calc_taxes', 'yes');
        update_option('woocommerce_prices_include_tax', 'no');
        update_option('woocommerce_tax_round_at_subtotal', 'no');
    }

    public function tearDown(): void
    {
        update_option('woocommerce_price_num_decimals', $this->originalDecimals);
        foreach ($this->originalTaxOptions as $key => $value) {
            update_option($key, $value);
        }

        parent::tearDown();
    }

    /**
     * Scenario: a tax-exclusive shop must tax each line exactly once.
     *   Given prices are entered excluding tax and a net-100 product at the configured standard rate
     *   When the builder produces the Mollie line items
     *   Then the unitPrice is the single-taxed gross (e.g. 119.00 at 19%), never the double-taxed 141.61,
     *        and both cross-field rules and the order total hold.
     *
     * @test
     */
    public function test_tax_exclusive_line_is_taxed_once(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        update_option('woocommerce_prices_include_tax', 'no');
        $rate = $this->configuredStandardVatRate();
        self::assertGreaterThan(0.0, $rate, 'Precondition: store must have a positive standard tax rate.');

        $order = $this->createTaxedOrder('100.00', 1, 'EUR', 'taxable');
        $lines = $this->buildLines($order);

        $expectedUnit = round(100.0 * (1 + $rate / 100), 2);
        self::assertEqualsWithDelta(
            $expectedUnit,
            (float) $lines[0]['unitPrice']['value'],
            1e-9,
            'unitPrice must be single-taxed (net*(1+rate)), not double-taxed.'
        );
        self::assertEqualsWithDelta($expectedUnit, (float) $lines[0]['totalAmount']['value'], 1e-9);
        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
        $this->assertNoLargeMismatchLine($lines, $order);
    }

    /**
     * Scenario: unitPrice * quantity must equal totalAmount even at 4 price-decimals with quantity > 1.
     *   Given woocommerce_price_num_decimals = 4, a non-cleanly-dividing net unit and quantity 3
     *   When the builder produces the Mollie line items
     *   Then totalAmount == round(unitPrice * quantity - discountAmount, 2) exactly.
     *
     * @test
     */
    public function test_unit_times_qty_equals_total_at_four_decimals(): void
    {
        update_option('woocommerce_price_num_decimals', 4);
        $order = $this->createTaxedOrder('33.3333', 3, 'EUR', 'taxable');
        $lines = $this->buildLines($order);

        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * Scenario: a tax-inclusive shop is unchanged by the fix.
     *   Given prices are entered including tax
     *   When the builder produces the Mollie line items
     *   Then unitPrice is the single-taxed gross and both rules hold (no new drift).
     *
     * @test
     */
    public function test_tax_inclusive_line_unchanged(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        update_option('woocommerce_prices_include_tax', 'yes');
        $rate = $this->configuredStandardVatRate();

        // WC_Order_Item::set_subtotal() always stores the net line amount, regardless of the store's
        // tax-entry setting; the 'yes' option only flips wc_prices_include_tax(). So a net-100 product
        // still yields a single-taxed gross of net*(1+rate) — the value the fix must preserve here.
        $order = $this->createTaxedOrder('100.00', 1, 'EUR', 'taxable');
        $lines = $this->buildLines($order);

        self::assertEqualsWithDelta(
            round(100.0 * (1 + $rate / 100), 2),
            (float) $lines[0]['unitPrice']['value'],
            1e-9,
            'Tax-inclusive unitPrice must remain the single-taxed gross.'
        );
        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * Scenario: at 0 price-decimals the vatRate is the configured WC_Tax rate, not the drifted self-division.
     *
     * @test
     */
    public function test_zero_price_decimals_uses_configured_rate(): void
    {
        update_option('woocommerce_price_num_decimals', 0);
        $rate = $this->configuredStandardVatRate();
        self::assertGreaterThan(0.0, $rate);

        $order = $this->createTaxedOrder('999', 1, 'DKK', 'taxable');
        $lines = $this->buildLines($order);

        self::assertEqualsWithDelta(
            $rate,
            (float) $lines[0]['vatRate'],
            1e-9,
            'vatRate must equal the configured WC_Tax rate, not round(line_tax/line_total,4)*100.'
        );
        $this->assertMollieCrossFieldRules($lines, 'DKK');
        $this->assertOrderReconciles($lines, $order, 'DKK');
    }

    /**
     * Scenario: the previously-working default 2-decimal case is unchanged.
     *
     * @test
     */
    public function test_default_two_decimals_no_regression(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        $rate = $this->configuredStandardVatRate();

        $order = $this->createTaxedOrder('100.00', 1, 'EUR', 'taxable');
        $lines = $this->buildLines($order);

        self::assertEqualsWithDelta($rate, (float) $lines[0]['vatRate'], 1e-9);
        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * Scenario: rounding drift with quantity 3 still reconciles at the order level.
     *
     * @test
     */
    public function test_rounding_drift_qty3_reconciles(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        $order = $this->createTaxedOrder('9.9999', 3, 'EUR', 'taxable');
        $lines = $this->buildLines($order);

        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * Scenario: a zero-rate B2B product (PIWOO-516) emits vatRate 0 / vatAmount 0, single-taxed.
     *
     * @test
     */
    public function test_zero_rate_b2b_line_single_taxed(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        $order = $this->createTaxedOrder('100.00', 1, 'EUR', 'none');
        $lines = $this->buildLines($order);

        self::assertEqualsWithDelta(0.0, (float) $lines[0]['vatRate'], 1e-9);
        self::assertEqualsWithDelta(0.0, (float) $lines[0]['vatAmount']['value'], 1e-9);
        self::assertEqualsWithDelta(100.0, (float) $lines[0]['unitPrice']['value'], 1e-9);
        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * Scenario: a zero-decimal currency (JPY) emits whole-number amounts satisfying both rules at prec 0.
     *
     * @test
     */
    public function test_zero_decimal_currency_jpy(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        $order = $this->createTaxedOrder('100.00', 1, 'JPY', 'taxable');
        $lines = $this->buildLines($order);

        foreach (['unitPrice', 'totalAmount', 'vatAmount'] as $field) {
            self::assertStringNotContainsString(
                '.',
                (string) $lines[0][$field]['value'],
                "JPY {$field} must be a whole number (0 decimals)."
            );
        }
        $this->assertMollieCrossFieldRules($lines, 'JPY');
        $this->assertOrderReconciles($lines, $order, 'JPY');
    }

    /**
     * Scenario: a discounted line (line_subtotal > line_total) has rule 2 account for discountAmount.
     *
     * @test
     */
    public function test_discounted_line_accounts_for_discount_in_rule2(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        // net subtotal 100 * 3 = 300, discounted total 270 (30 net discount) → line_subtotal > line_total.
        $order = $this->createTaxedOrder('100.00', 3, 'EUR', 'taxable', 30.0);
        $lines = $this->buildLines($order);

        self::assertGreaterThan(
            0.0,
            (float) $lines[0]['discountAmount']['value'],
            'Precondition: the line must carry a positive discountAmount.'
        );
        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * Scenario: a line pushed below zero is sent as a discount line Mollie accepts (PIWOO-842).
     *   Given an item whose discount pushes its gross line total below zero
     *   When the builder produces the Mollie line items
     *   Then the line is type 'discount' and every rule Mollie validates holds on it.
     *
     * Before the fix the line kept its positive unitPrice and its product vatRate; Mollie rejected both with
     * HTTP 422 on the Payments and Orders API:
     *   - "The 'unitPrice' field must be zero or less, if the 'type' is one of the following: 'discount',
     *     'store_credit', and 'gift_card'";
     *   - "The 'vatAmount' field is off. Expected to be -€0.80 (-€5.00 × (19.00 / 119.00)), got €0.00".
     *
     * @test
     * @dataProvider linesBelowZero
     */
    public function test_line_below_zero_is_sent_as_discount_line(
        string $netPrice,
        int $quantity,
        string $taxStatus,
        float $netDiscount,
        ?string $expectedUnitPrice
    ): void {

        update_option('woocommerce_price_num_decimals', 2);
        $order = $this->createTaxedOrder($netPrice, $quantity, 'EUR', $taxStatus, $netDiscount);
        $lines = $this->buildLines($order);

        self::assertSame('discount', $lines[0]['type']);
        if ($expectedUnitPrice !== null) {
            self::assertSame($expectedUnitPrice, (string) $lines[0]['unitPrice']['value']);
        }
        // Order-level reconciliation of a negative order total is WooCommerce behaviour outside this fix.
        $this->assertMollieCrossFieldRules($lines, 'EUR');
    }

    /**
     * Net price, quantity, tax status, net discount and expected unitPrice. The unitPrice is left null where
     * it depends on the store's configured tax rate; the Mollie rules still cover it.
     *
     * @return array<string, array{string, int, string, float, ?string}>
     */
    public function linesBelowZero(): array
    {
        return [
            // The only case where Mollie's VAT rule itself fails if vatRate is not zeroed.
            'taxed line well below zero' => ['10.00', 1, 'taxable', 20.0, null],
            // Just below zero; paired with test_fully_discounted_line_keeps_product_shape at exactly zero.
            'one cent below zero' => ['10.00', 1, 'taxable', 10.01, '-0.01'],
            // -10.00 over 3 does not divide evenly: the total is derived from the rounded unit (PIWOO-931).
            'uneven split over quantity' => ['10.00', 3, 'none', 40.0, '-3.33'],
        ];
    }

    /**
     * Scenario: a line at exactly 100% off keeps its product shape (PIWOO-842).
     *   Given a taxable net-10.00 item at quantity 2, fully discounted so line_total is 0.00
     *   When the builder produces the Mollie line items
     *   Then the line stays physical/digital with discountAmount equal to unitPrice * quantity, a 0.00
     *        totalAmount and a 0.00 vatAmount.
     *
     * Mollie accepted this shape on both APIs (HTTP 201, real block checkout and direct Orders API call),
     * so it must not be reshaped into a discount line.
     *
     * @test
     */
    public function test_fully_discounted_line_keeps_product_shape(): void
    {
        update_option('woocommerce_price_num_decimals', 2);
        $order = $this->createTaxedOrder('10.00', 2, 'EUR', 'taxable', 20.0);
        $lines = $this->buildLines($order);

        self::assertContains($lines[0]['type'], ['physical', 'digital']);
        self::assertSame('0.00', (string) $lines[0]['totalAmount']['value']);
        self::assertSame('0.00', (string) $lines[0]['vatAmount']['value']);
        self::assertSame(
            (string) $lines[0]['discountAmount']['value'],
            number_format((float) $lines[0]['unitPrice']['value'] * 2, 2, '.', ''),
            'The whole line value must be carried by discountAmount.'
        );
        $this->assertMollieCrossFieldRules($lines, 'EUR');
        $this->assertOrderReconciles($lines, $order, 'EUR');
    }

    /**
     * @scenario the VAT rate of every line reaches the request with at most two decimals (PIWOO-955)
     *   Given a product taxed at 19.01 % and a shipping line taxed at 7 %
     *   When the builder produces the Mollie line items and they are JSON-encoded at the given precision
     *   Then every line's vatRate encodes with at most two decimals, never as a long float expansion
     *
     * @test
     * @dataProvider serializePrecisions
     * @group REQ-300
     * @group REQ-TBD-955
     */
    public function test_vat_rate_is_encoded_with_at_most_two_decimals(string $serializePrecision): void
    {
        $originalPrecision = (string) ini_get('serialize_precision');
        $taxClassSlug = '';
        $rateId = 0;
        $productId = 0;
        $order = null;

        try {
            // Given
            $taxClass = WC_Tax::create_tax_class('PIWOO 955 Rate');
            self::assertIsArray($taxClass, 'Setup: the tax class must be created.');
            $taxClassSlug = $taxClass['slug'];
            $rateId = WC_Tax::_insert_tax_rate([
                'tax_rate_country' => '',
                'tax_rate' => '19.0100',
                'tax_rate_name' => 'VAT 19.01',
                'tax_rate_priority' => 1,
                'tax_rate_shipping' => 0,
                'tax_rate_class' => $taxClassSlug,
            ]);

            $product = new WC_Product_Simple();
            $product->set_name('PIWOO-955 Product');
            $product->set_regular_price('100.00');
            $product->set_tax_status('taxable');
            $product->set_tax_class($taxClassSlug);
            $product->set_status('publish');
            $productId = $product->save();

            $order = wc_create_order(['customer_id' => $this->customer_id]);
            $order->set_currency('EUR');
            $order->set_payment_method('mollie_wc_gateway_creditcard');

            $item = new WC_Order_Item_Product();
            $item->set_product($product);
            $item->set_quantity(1);
            $item->set_subtotal(100.00);
            $item->set_total(100.00);
            $item->set_taxes(['subtotal' => [$rateId => 19.01], 'total' => [$rateId => 19.01]]);
            $order->add_item($item);

            $shipping = new WC_Order_Item_Shipping();
            $shipping->set_method_title('Flat rate');
            $shipping->set_total('10.00');
            $shipping->set_taxes(['total' => [$rateId => 0.70]]);
            $order->add_item($shipping);

            $order->calculate_totals(false);
            $order->save();

            // When
            $lines = $this->buildLines($order);
            ini_set('serialize_precision', $serializePrecision);
            $encoded = [];
            foreach ($lines as $line) {
                $encoded[] = [$line['type'] ?? '?', json_encode($line['vatRate'])];
            }
            ini_set('serialize_precision', $originalPrecision);

            // Then
            $byType = array_column($lines, 'vatRate', 'type');
            self::assertEqualsWithDelta(19.01, (float) ($byType['physical'] ?? 0), 1e-9, 'Setup: product line at 19.01 %.');
            self::assertEqualsWithDelta(7.0, (float) ($byType['shipping_fee'] ?? 0), 1e-9, 'Setup: shipping line at 7 %.');
            foreach ($encoded as [$type, $json]) {
                self::assertRegExp(
                    '/^"?-?\d+(\.\d{1,2})?"?$/',
                    (string) $json,
                    sprintf('vatRate of the %s line encodes as %s at serialize_precision=%s.', $type, $json, $serializePrecision)
                );
            }
        } finally {
            ini_set('serialize_precision', $originalPrecision);
            if ($order instanceof WC_Order) {
                $order->delete(true);
            }
            if ($productId) {
                wp_delete_post($productId, true);
            }
            if ($rateId) {
                WC_Tax::_delete_tax_rate($rateId);
            }
            if ($taxClassSlug !== '') {
                WC_Tax::delete_tax_class_by('slug', $taxClassSlug);
            }
        }
    }

    /**
     * @scenario every line's VAT rate is a two-decimal string equal to the rate the line was computed with (PIWOO-955)
     *   Given an EUR order with a product taxed at 19.01 %, shipping taxed at 7 %, a fee taxed at 19.01 %,
     *         a second item pushed below zero and an order total one cent above the lines
     *   When the builder produces the Mollie line items
     *   Then the product, shipping, fee, discount and rounding lines each carry vatRate as a string with two
     *        decimals: "19.01", "7.00", "19.01", "0.00" and "0.00"
     *
     * @test
     * @group REQ-TBD-955
     */
    public function test_every_vat_rate_is_a_two_decimal_string(): void
    {
        $taxClass = $this->create_tax_class_with_rate('PIWOO 955 Lines', '19.0100');
        $productIds = [];
        $order = null;

        try {
            // Given
            update_option('woocommerce_price_num_decimals', 2);
            $taxed = $this->create_product('PIWOO-955 Taxed', '100.00', 'taxable', $taxClass['slug']);
            $belowZero = $this->create_product('PIWOO-955 Below zero', '10.00', 'none', '');
            $productIds = [$taxed->get_id(), $belowZero->get_id()];

            $order = wc_create_order(['customer_id' => $this->customer_id]);
            $order->set_currency('EUR');
            $order->set_payment_method('mollie_wc_gateway_creditcard');

            $item = new WC_Order_Item_Product();
            $item->set_product($taxed);
            $item->set_quantity(1);
            $item->set_subtotal(100.00);
            $item->set_total(100.00);
            $item->set_taxes(['subtotal' => [$taxClass['rateId'] => 19.01], 'total' => [$taxClass['rateId'] => 19.01]]);
            $order->add_item($item);

            $discounted = new WC_Order_Item_Product();
            $discounted->set_product($belowZero);
            $discounted->set_quantity(1);
            $discounted->set_subtotal(10.00);
            $discounted->set_total(-10.00);
            $order->add_item($discounted);

            $shipping = new WC_Order_Item_Shipping();
            $shipping->set_method_title('Flat rate');
            $shipping->set_total('10.00');
            $shipping->set_taxes(['total' => [$taxClass['rateId'] => 0.70]]);
            $order->add_item($shipping);

            $fee = new WC_Order_Item_Fee();
            $fee->set_name('PIWOO-955 Fee');
            $fee->set_tax_status('taxable');
            $fee->set_tax_class($taxClass['slug']);
            $fee->set_total('100.00');
            $fee->set_taxes(['total' => [$taxClass['rateId'] => 19.01]]);
            $order->add_item($fee);

            $order->calculate_totals(false);
            $order->set_total((float) $order->get_total() + 0.01);
            $order->save();

            // When
            $lines = $this->buildLines($order);

            // Then
            $expected = [
                'PIWOO-955 Taxed' => '19.01',
                'PIWOO-955 Below zero' => '0.00',
                'Flat rate' => '7.00',
                'PIWOO-955 Fee' => '19.01',
                __('Rounding difference', 'mollie-payments-for-woocommerce') => '0.00',
            ];
            $byName = [];
            foreach ($lines as $line) {
                $byName[(string) ($line['description'] ?? $line['name'] ?? '')] = $line['vatRate'];
            }
            self::assertEqualsCanonicalizing(
                array_keys($expected),
                array_keys($byName),
                'Setup: product, discount, shipping, fee and rounding lines must all be built.'
            );
            foreach ($expected as $name => $rate) {
                self::assertSame($rate, $byName[$name], sprintf('vatRate of the "%s" line.', $name));
            }
        } finally {
            if ($order instanceof WC_Order) {
                $order->delete(true);
            }
            foreach ($productIds as $productId) {
                wp_delete_post($productId, true);
            }
            $this->delete_tax_class_with_rate($taxClass);
        }
    }

    /**
     * @scenario the VAT rate keeps two decimals in a zero-decimal currency (PIWOO-955)
     *   Given a JPY order with a product taxed at 19.01 % and a fee taxed at 10 %
     *   When the builder produces the Mollie line items
     *   Then the product's vatRate is "19.01" and the fee's is "10.00", while every amount has no decimals
     *
     * @test
     * @group REQ-TBD-955
     */
    public function test_vat_rate_keeps_two_decimals_in_zero_decimal_currency(): void
    {
        $productClass = $this->create_tax_class_with_rate('PIWOO 955 JPY product', '19.0100');
        $feeClass = $this->create_tax_class_with_rate('PIWOO 955 JPY fee', '10.0000');
        $productId = 0;
        $order = null;

        try {
            // Given
            update_option('woocommerce_price_num_decimals', 2);
            $product = $this->create_product('PIWOO-955 JPY', '10000', 'taxable', $productClass['slug']);
            $productId = $product->get_id();

            $order = wc_create_order(['customer_id' => $this->customer_id]);
            $order->set_currency('JPY');
            $order->set_payment_method('mollie_wc_gateway_creditcard');

            $item = new WC_Order_Item_Product();
            $item->set_product($product);
            $item->set_quantity(1);
            $item->set_subtotal(10000);
            $item->set_total(10000);
            $item->set_taxes(['subtotal' => [$productClass['rateId'] => 1901], 'total' => [$productClass['rateId'] => 1901]]);
            $order->add_item($item);

            $fee = new WC_Order_Item_Fee();
            $fee->set_name('PIWOO-955 JPY Fee');
            $fee->set_tax_status('taxable');
            $fee->set_tax_class($feeClass['slug']);
            $fee->set_total('1000');
            $fee->set_taxes(['total' => [$feeClass['rateId'] => 100]]);
            $order->add_item($fee);

            $order->calculate_totals(false);
            $order->save();

            // When
            $lines = $this->buildLines($order);

            // Then
            $byName = [];
            foreach ($lines as $line) {
                $byName[(string) ($line['description'] ?? $line['name'] ?? '')] = $line;
            }
            self::assertArrayHasKey('PIWOO-955 JPY', $byName, 'Setup: the product line must be built.');
            self::assertArrayHasKey('PIWOO-955 JPY Fee', $byName, 'Setup: the fee line must be built.');
            self::assertSame('19.01', $byName['PIWOO-955 JPY']['vatRate']);
            self::assertSame('10.00', $byName['PIWOO-955 JPY Fee']['vatRate']);
            foreach ($byName as $name => $line) {
                foreach (['unitPrice', 'totalAmount', 'vatAmount'] as $field) {
                    self::assertStringNotContainsString(
                        '.',
                        (string) $line[$field]['value'],
                        "JPY {$field} of the \"{$name}\" line must be a whole number."
                    );
                }
            }
        } finally {
            if ($order instanceof WC_Order) {
                $order->delete(true);
            }
            if ($productId) {
                wp_delete_post($productId, true);
            }
            $this->delete_tax_class_with_rate($feeClass);
            $this->delete_tax_class_with_rate($productClass);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function serializePrecisions(): array
    {
        return [
            'PHP default precision' => ['-1'],
            'precision pinned to 17 digits' => ['17'],
        ];
    }

    // --- helpers -----------------------------------------------------------------------------------

    /**
     * @param array<int, array<string, mixed>> $lines
     */
    protected function assertMollieCrossFieldRules(array $lines, string $currency): void
    {
        $prec = in_array($currency, ['JPY', 'ISK'], true) ? 0 : 2;

        foreach ($lines as $index => $line) {
            $rate = (float) $line['vatRate'];
            $unit = (float) $line['unitPrice']['value'];
            $total = (float) $line['totalAmount']['value'];
            $vat = (float) $line['vatAmount']['value'];
            $qty = (float) ($line['quantity'] ?? 1);
            $discount = isset($line['discountAmount']) ? (float) $line['discountAmount']['value'] : 0.0;

            // Rule 1 — applies to every line, discount lines and zero rates included.
            self::assertEqualsWithDelta(
                round($total * $rate / (100 + $rate), $prec),
                $vat,
                1e-9,
                sprintf('Line %d violates Mollie rule 1 (vatAmount == totalAmount*rate/(100+rate)).', (int) $index)
            );

            // Rule 3 — discount-like lines must not carry a positive unitPrice (HTTP 422 on lines.N.unitPrice).
            if (in_array((string) ($line['type'] ?? ''), ['discount', 'store_credit', 'gift_card'], true)) {
                self::assertLessThanOrEqual(
                    0.0,
                    $unit,
                    sprintf('Line %d violates Mollie rule 3 (discount unitPrice must be zero or less).', (int) $index)
                );
            }

            // Rule 2 — totalAmount == unitPrice*quantity - discountAmount.
            self::assertEqualsWithDelta(
                round($unit * $qty - $discount, $prec),
                $total,
                1e-9,
                sprintf('Line %d violates Mollie rule 2 (totalAmount == unitPrice*quantity - discountAmount).', (int) $index)
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     */
    protected function assertOrderReconciles(array $lines, WC_Order $order, string $currency): void
    {
        $prec = in_array($currency, ['JPY', 'ISK'], true) ? 0 : 2;
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += (float) $line['totalAmount']['value'];
        }
        self::assertEqualsWithDelta(
            round((float) $order->get_total(), $prec),
            round($sum, $prec),
            1e-9,
            'sum(line totalAmount) must equal the order total after process_mismatch().'
        );
    }

    /**
     * After the double-tax fix the reconciliation line, if any, must be a small rounding residual —
     * never a large VAT-sized correction masking a doubled line.
     *
     * @param array<int, array<string, mixed>> $lines
     */
    protected function assertNoLargeMismatchLine(array $lines, WC_Order $order): void
    {
        foreach ($lines as $line) {
            if (($line['description'] ?? $line['name'] ?? '') === __('Rounding difference', 'mollie-payments-for-woocommerce')) {
                self::assertLessThanOrEqual(
                    0.05,
                    abs((float) $line['totalAmount']['value']),
                    'Reconciliation line must be a small rounding residual, not a VAT-sized masking discount.'
                );
            }
        }
    }

    protected function configuredStandardVatRate(): float
    {
        $rate = 0.0;
        foreach ((new WC_Tax())->get_rates('') as $configured) {
            if (isset($configured['rate'])) {
                $rate += (float) $configured['rate'];
            }
        }

        return round($rate, 2);
    }

    protected function createTaxedOrder(
        string $netPrice,
        int $qty,
        string $currency,
        string $taxStatus,
        float $netDiscount = 0.0
    ): WC_Order {
        // One shared product, reused across runs; each test overwrites its price and tax status.
        $productId = wc_get_product_id_by_sku(self::PRODUCT_SKU);
        $product = $productId ? wc_get_product($productId) : null;
        if (!$product instanceof WC_Product_Simple) {
            $product = new WC_Product_Simple();
            $product->set_name('PIWOO-931 Product');
            $product->set_sku(self::PRODUCT_SKU);
        }
        $product->set_regular_price($netPrice);
        $product->set_tax_status($taxStatus); // 'taxable' → standard class; 'none' → no VAT
        $product->set_tax_class('');
        $product->set_status('publish');
        $product->save();

        $order = wc_create_order(['customer_id' => $this->customer_id]);
        $order->set_currency($currency);
        $order->set_payment_method('mollie_wc_gateway_creditcard');

        $item = new WC_Order_Item_Product();
        $item->set_product($product);
        $item->set_quantity($qty);
        // subtotal = full net line; total = discounted net line (subtotal > total ⇒ a discount).
        $item->set_subtotal((float) $netPrice * $qty);
        $item->set_total((float) $netPrice * $qty - $netDiscount);
        $order->add_item($item);

        $order->calculate_totals(true);
        $order->save();

        return $order;
    }

    /**
     * A tax class holding one rate that applies everywhere; delete it with delete_tax_class_with_rate().
     *
     * @return array{slug: string, rateId: int}
     */
    private function create_tax_class_with_rate(string $name, string $rate): array
    {
        $taxClass = WC_Tax::create_tax_class($name);
        self::assertIsArray($taxClass, "Setup: the tax class {$name} must be created.");
        $rateId = WC_Tax::_insert_tax_rate([
            'tax_rate_country' => '',
            'tax_rate' => $rate,
            'tax_rate_name' => $name,
            'tax_rate_priority' => 1,
            'tax_rate_shipping' => 0,
            'tax_rate_class' => $taxClass['slug'],
        ]);

        return ['slug' => (string) $taxClass['slug'], 'rateId' => (int) $rateId];
    }

    /**
     * @param array{slug: string, rateId: int} $taxClass
     */
    private function delete_tax_class_with_rate(array $taxClass): void
    {
        WC_Tax::_delete_tax_rate($taxClass['rateId']);
        WC_Tax::delete_tax_class_by('slug', $taxClass['slug']);
    }

    private function create_product(string $name, string $price, string $taxStatus, string $taxClass): WC_Product_Simple
    {
        $product = new WC_Product_Simple();
        $product->set_name($name);
        $product->set_regular_price($price);
        $product->set_tax_status($taxStatus);
        $product->set_tax_class($taxClass);
        $product->set_status('publish');
        $product->save();

        return $product;
    }

    protected function makeDataMock(): Data
    {
        $data = Mockery::mock(Data::class);
        $data->shouldReceive('getOrderCurrency')->andReturnUsing(static function ($order) {
            return $order->get_currency();
        });
        $data->shouldReceive('formatCurrencyValue')->andReturnUsing(static function ($value, $currency) {
            return mollieWooCommerceFormatCurrencyValue($value, $currency);
        });

        return $data;
    }
}
