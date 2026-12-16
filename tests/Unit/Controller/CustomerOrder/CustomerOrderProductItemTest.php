<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\CustomerOrder;

use Jtl\Connector\Core\Model\CustomerOrderItem;
use Order;
use OrderDetail;
use RuntimeException;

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

    private function makeOrderWithDetails(array|false $orderDetails): Order
    {
        $order = new class (5) extends Order {
            public array|false $mockOrderDetails = [];

            public function getProductsDetail(): array|false
            {
                return $this->mockOrderDetails;
            }
        };
        $order->mockOrderDetails = $orderDetails;

        return $order;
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
        $order = $this->makeOrderWithDetails([
            $this->makeOrderDetail(['id_order_detail' => '21', 'product_id' => '1', 'product_name' => 'First']),
            $this->makeOrderDetail(['id_order_detail' => '22', 'product_id' => '2', 'product_name' => 'Second']),
        ]);

        $result = $this->controller->exposeGetCustomerOrderItems($order);

        self::assertCount(2, $result);
        self::assertSame('First', $result[0]->getName());
        self::assertSame('Second', $result[1]->getName());
    }

    public function testOrderWithoutOrderDetailsHasNoItems(): void
    {
        self::assertSame([], $this->controller->exposeGetCustomerOrderItems($this->makeOrderWithDetails([])));
    }

    public function testThrowsWhenTheOrderDetailsCannotBeLoaded(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not load the products of order 5');

        $this->controller->exposeGetCustomerOrderItems($this->makeOrderWithDetails(false));
    }
}
