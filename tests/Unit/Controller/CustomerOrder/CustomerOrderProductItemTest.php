<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\CustomerOrder;

use Db;
use Jtl\Connector\Core\Model\CustomerOrderItem;
use Order;
use RuntimeException;
use Tests\Support\SqliteDb;

/**
 * Covers how the order details (order_detail rows) of a PrestaShop order are mapped to JTL CustomerOrderItem objects.
 *
 * Tests:
 *   - createJtlCustomerOrderItem  (field mapping from an order_detail row)
 *   - getCustomerOrderItems       (the items of the order itself, not of its cart)
 */
final class CustomerOrderProductItemTest extends CustomerOrderControllerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // the order detail of makeOrderDetail() with its tax of 19%
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')",
            "INSERT INTO ps_tax VALUES (1, '19.000')",
            'INSERT INTO ps_order_detail_tax VALUES (11, 1)'
        );
    }

    private function makeOrderDetail(array $overrides = []): array
    {
        // PrestaShop's Db returns all columns as strings
        return array_merge([
            'id_order_detail'      => '11',
            'product_id'           => '5',
            'product_attribute_id' => '0',
            'product_name'         => 'Test Product',
            'product_quantity'     => '2',
            'product_reference'    => 'SKU-001',
            'unit_price_tax_excl'  => '9.990000',
            'unit_price_tax_incl'  => '11.888100',
            'tax_rate'             => '19.000',
            'ecotax'               => '0.000000',
            'ecotax_tax_rate'      => '0.000',
        ], $overrides);
    }

    /**
     * Gives the controller a Db with the order detail and tax tables of PrestaShop, by default with untaxed prices.
     *
     * @param string ...$inserts INSERT statements for ps_order_detail, ps_order_detail_tax and ps_tax
     */
    private function injectOrderTables(string ...$inserts): void
    {
        $this->controller->injectDb(new SqliteDb(
            'CREATE TABLE ps_order_detail (id_order_detail INTEGER PRIMARY KEY, id_order INTEGER, product_id INTEGER,'
            . " product_attribute_id INTEGER DEFAULT 0, product_name TEXT, product_quantity INTEGER DEFAULT 1,"
            . " product_reference TEXT, unit_price_tax_excl TEXT DEFAULT '10.000000',"
            . " unit_price_tax_incl TEXT DEFAULT '10.000000', tax_computation_method INTEGER DEFAULT 0,"
            . " tax_rate TEXT DEFAULT '0.000', ecotax TEXT DEFAULT '0.000000', ecotax_tax_rate TEXT DEFAULT '0.000')",
            'CREATE TABLE ps_order_detail_tax (id_order_detail INTEGER, id_tax INTEGER)',
            'CREATE TABLE ps_tax (id_tax INTEGER PRIMARY KEY, rate TEXT)',
            ...$inserts
        ));
    }

    /**
     * @param string ...$values rows of ps_order_detail: id_order_detail, id_order, product_id, product_name
     */
    private function injectOrderDetails(string ...$values): void
    {
        $this->injectOrderTables(...\array_map(
            static fn(string $value): string => 'INSERT INTO ps_order_detail'
                . ' (id_order_detail, id_order, product_id, product_name) VALUES ' . $value,
            $values
        ));
    }

    // -------------------------------------------------------------------------
    // createJtlCustomerOrderItem
    // -------------------------------------------------------------------------

    public function testSimpleProductMapsTheOrderDetail(): void
    {
        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail());

        self::assertSame('5', $result->getProductId()->getEndpoint());
        self::assertSame('Test Product', $result->getName());
        self::assertSame(9.99, $result->getPrice());
        self::assertSame(11.8881, $result->getPriceGross());
        self::assertSame(2.0, $result->getQuantity());
        self::assertSame('SKU-001', $result->getSku());
        self::assertSame(19.0, $result->getVat());
        self::assertSame(CustomerOrderItem::TYPE_PRODUCT, $result->getType());
    }

    public function testVariantBuildsCompoundIdAndKeepsTheOrderedName(): void
    {
        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'product_id'           => '10',
            'product_attribute_id' => '3',
            'product_name'         => 'T-Shirt (Size - L)',
        ]));

        self::assertSame('10_3', $result->getProductId()->getEndpoint());
        self::assertSame('T-Shirt (Size - L)', $result->getName());
    }

    public function testProductWithoutReferenceGetsEmptySku(): void
    {
        // PrestaShop saves an empty reference as NULL
        $result = $this->controller->exposeCreateJtlCustomerOrderItem(
            $this->makeOrderDetail(['product_reference' => null])
        );

        self::assertSame('', $result->getSku());
    }

    // -------------------------------------------------------------------------
    // getOrderDetailTaxRate (as OrderDetail::getTaxCalculatorStatic() and TaxCalculator::getTotalRate())
    // -------------------------------------------------------------------------

    public function testVatIsTheRateOfTheTaxesOfTheOrderDetail(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x'),"
            . " (12, 5, 6, 'y')",
            "INSERT INTO ps_tax VALUES (1, '19.000'), (2, '7.000')",
            'INSERT INTO ps_order_detail_tax VALUES (11, 1), (12, 2)'
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem(
            $this->makeOrderDetail(['id_order_detail' => '12'])
        );

        self::assertSame(7.0, $result->getVat());
    }

    public function testVatOfCombinedTaxesIsTheirSum(): void
    {
        $this->injectOrderTables(
            'INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name, tax_computation_method)'
            . " VALUES (11, 5, 5, 'x', 1)",
            "INSERT INTO ps_tax VALUES (1, '10.000'), (2, '5.000')",
            'INSERT INTO ps_order_detail_tax VALUES (11, 1), (11, 2)'
        );

        self::assertSame(15.0, $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail())->getVat());
    }

    public function testVatOfTaxesOneAfterAnotherIsCompounded(): void
    {
        $this->injectOrderTables(
            'INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name, tax_computation_method)'
            . " VALUES (11, 5, 5, 'x', 2)",
            "INSERT INTO ps_tax VALUES (1, '10.000'), (2, '5.000')",
            'INSERT INTO ps_order_detail_tax VALUES (11, 1), (11, 2)'
        );

        // (1.10 * 1.05 - 1) * 100
        self::assertEqualsWithDelta(
            15.5,
            $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail())->getVat(),
            0.000001
        );
    }

    public function testItemWithoutTaxesHasVatZero(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem(
            $this->makeOrderDetail(['unit_price_tax_incl' => '9.990000', 'tax_rate' => '0.000'])
        );

        self::assertSame(0.0, $result->getVat());
    }

    public function testItemWithoutTaxesHasVatZeroAlsoWithTheTaxRateItWasCreatedWith(): void
    {
        // PrestaShop keeps the tax rate of the order detail when it recalculates the taxes for another address
        // (OrderDetailUpdater::updateOrderDetailsTaxes()), so an untaxed item is not skipped on every sync
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem(
            $this->makeOrderDetail(['unit_price_tax_incl' => '9.990000'])
        );

        self::assertSame(0.0, $result->getVat());
    }

    public function testItemWithTaxedEcotaxButWithoutTaxesHasVatZero(): void
    {
        // a product of 10.00 without taxes and an ecotax of 1.00 taxed with 19%: PrestaShop includes the ecotax in the
        // prices, so they differ although the product has no taxes
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'unit_price_tax_excl' => '11.000000',
            'unit_price_tax_incl' => '11.190000',
            'tax_rate'            => '0.000',
            'ecotax'              => '1.000000',
            'ecotax_tax_rate'     => '19.000',
        ]));

        self::assertSame(0.0, $result->getVat());
    }

    public function testThrowsWhenATaxedItemHasNoTaxes(): void
    {
        // as between the DELETE and the INSERT of the taxes in Order::updateOrderDetailTax()
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Order detail 11 has taxed prices but no taxes in PrestaShop');

        $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail());
    }

    public function testThrowsWhenALowPricedTaxedItemHasNoTaxes(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Order detail 11 has taxed prices but no taxes in PrestaShop');

        $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'unit_price_tax_excl' => '0.050000',
            'unit_price_tax_incl' => '0.059500',
            'product_quantity'    => '100',
        ]));
    }

    public function testLowPricedUntaxedItemDoesNotUseStaleTaxRate(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'unit_price_tax_excl' => '0.005000',
            'unit_price_tax_incl' => '0.005000',
        ]));

        self::assertSame(0.0, $result->getVat());
    }

    public function testSmallestSavedPositiveProductPriceDoesNotUseStaleTaxRate(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'unit_price_tax_excl' => '0.100001',
            'unit_price_tax_incl' => '0.100001',
            'ecotax'              => '0.100000',
        ]));

        self::assertSame(0.0, $result->getVat());
    }

    public function testRoundedEcotaxDoesNotLookLikeProductTax(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'unit_price_tax_excl' => '0.105000',
            'unit_price_tax_incl' => '0.124001',
            'ecotax'              => '0.100000',
            'ecotax_tax_rate'     => '19.000',
        ]));

        self::assertSame(0.0, $result->getVat());
    }

    public function testRoundedEcotaxRateDoesNotLookLikeProductTax(): void
    {
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail([
            'unit_price_tax_excl' => '110.000000',
            'unit_price_tax_incl' => '129.000400',
            'ecotax'              => '100.000000',
            'ecotax_tax_rate'     => '19.000',
        ]));

        self::assertSame(0.0, $result->getVat());
    }

    public function testFreeItemWithoutTaxesHasTheTaxRateItWasCreatedWith(): void
    {
        // the prices of a free item cannot show that PrestaShop is replacing its taxes
        $this->injectOrderTables(
            "INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name) VALUES (11, 5, 5, 'x')"
        );

        $result = $this->controller->exposeCreateJtlCustomerOrderItem(
            $this->makeOrderDetail(['unit_price_tax_excl' => '0.000000', 'unit_price_tax_incl' => '0.000000'])
        );

        self::assertSame(19.0, $result->getVat());
    }

    public function testThrowsWhenTheTaxesCannotBeLoaded(): void
    {
        // OrderDetail::getTaxCalculatorStatic() would take the failed query for an item without taxes
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn(false);
        $this->controller->injectDb($db);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not load the taxes of order detail 11');

        $this->controller->exposeCreateJtlCustomerOrderItem($this->makeOrderDetail());
    }

    // -------------------------------------------------------------------------
    // getCustomerOrderItems
    // -------------------------------------------------------------------------

    public function testItemsAreTheOrderDetailsOfTheOrder(): void
    {
        // read through the Db of the controller (the primary): Order::getProductsDetail() may read from a replica
        $this->injectOrderDetails("(22, 5, 2, 'Second')", "(21, 5, 1, 'First')", "(23, 6, 3, 'Other order')");

        $result = $this->controller->exposeGetCustomerOrderItems(new Order(5));

        self::assertCount(2, $result);
        self::assertSame('First', $result[0]->getName());
        self::assertSame('Second', $result[1]->getName());
    }

    public function testOrderWithoutOrderDetailsHasNoItems(): void
    {
        $this->injectOrderDetails("(23, 6, 3, 'Other order')");

        self::assertSame([], $this->controller->exposeGetCustomerOrderItems(new Order(5)));
    }

    public function testThrowsWhenTheOrderDetailsCannotBeLoaded(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn(false);
        $this->controller->injectDb($db);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not load the products of order 5');

        $this->controller->exposeGetCustomerOrderItems(new Order(5));
    }
}
