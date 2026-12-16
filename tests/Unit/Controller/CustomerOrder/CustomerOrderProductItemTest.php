<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\CustomerOrder;

use Db;
use Jtl\Connector\Core\Model\CustomerOrderItem;
use Order;
use OrderDetail;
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
        ], $overrides);
    }

    /**
     * @param string ...$values rows of ps_order_detail: id_order_detail, id_order, product_id, product_name
     */
    private function injectOrderDetails(string ...$values): void
    {
        $statements = [
            'CREATE TABLE ps_order_detail (id_order_detail INTEGER PRIMARY KEY, id_order INTEGER, product_id INTEGER,'
            . " product_attribute_id INTEGER DEFAULT 0, product_name TEXT, product_quantity INTEGER DEFAULT 1,"
            . " product_reference TEXT, unit_price_tax_excl TEXT DEFAULT '10.000000',"
            . " unit_price_tax_incl TEXT DEFAULT '11.900000')",
        ];
        foreach ($values as $value) {
            $statements[] = 'INSERT INTO ps_order_detail (id_order_detail, id_order, product_id, product_name)'
                . ' VALUES ' . $value;
        }
        $this->controller->injectDb(new SqliteDb(...$statements));
    }

    // -------------------------------------------------------------------------
    // createJtlCustomerOrderItem
    // -------------------------------------------------------------------------

    public function testSimpleProductMapsTheOrderDetail(): void
    {
        OrderDetail::$mockTaxRates[11] = 19.0;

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

    public function testVatIsTheRateOfTheTaxCalculatorOfTheOrderDetail(): void
    {
        OrderDetail::$mockTaxRates[11] = 19.0;
        OrderDetail::$mockTaxRates[12] = 7.0;

        $result = $this->controller->exposeCreateJtlCustomerOrderItem(
            $this->makeOrderDetail(['id_order_detail' => '12'])
        );

        self::assertSame(7.0, $result->getVat());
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
