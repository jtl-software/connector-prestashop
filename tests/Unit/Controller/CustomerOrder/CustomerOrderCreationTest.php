<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\CustomerOrder;

use Carrier;
use Context;
use Customer;
use DateTimeInterface;
use Db;
use Jtl\Connector\Core\Model\CustomerOrder as JtlCustomerOrder;
use Jtl\Connector\Core\Model\CustomerOrderBillingAddress as JtlBillingAddress;
use Jtl\Connector\Core\Model\CustomerOrderItem as JtlCustomerOrderItem;
use Jtl\Connector\Core\Model\CustomerOrderShippingAddress as JtlShippingAddress;
use Order;
use RuntimeException;
use Tests\Support\SqliteDb;

/**
 * Covers createJtlCustomerOrder — the full assembly of a JTL order from a
 * PrestaShop Order object (addresses, items, shipping, discounts, metadata).
 */
final class CustomerOrderCreationTest extends CustomerOrderControllerTestCase
{
    private function makeOrder(array $overrides = []): Order
    {
        $order                      = new Order(5);
        $order->id_currency         = 1;
        $order->id_carrier          = 1;
        $order->id_customer         = 1;
        $order->id_address_invoice  = 1;
        $order->id_address_delivery = 1;
        $order->id_cart             = 1;
        $order->id_lang             = 1;
        $order->reference           = 'TEST-001';
        $order->module              = 'paypal';
        $order->date_add            = '2024-01-15 10:00:00';
        $order->invoice_date        = '2024-01-15 10:05:00';
        $order->delivery_date       = '2024-01-16 12:00:00';
        $order->total_paid          = 119.0;
        $order->total_paid_tax_incl = 119.0;
        foreach ($overrides as $k => $v) {
            $order->$k = $v;
        }
        return $order;
    }

    private function prepareController(string $referenceCount = '1'): void
    {
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn($referenceCount);
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);

        Context::setContext(new Context());

        $this->controller->setMockOrderItems([]);
        $this->controller->setMockShippingItem(
            (new JtlCustomerOrderItem())
                ->setName('Standard Shipping')
                ->setType(JtlCustomerOrderItem::TYPE_SHIPPING)
                ->setPrice(0.0)
                ->setPriceGross(0.0)
                ->setQuantity(1.0)
        );
    }

    // -------------------------------------------------------------------------
    // Guard clauses
    // -------------------------------------------------------------------------

    public function testThrowsWhenOrderIdIsNull(): void
    {
        $this->prepareController();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Presta Order id can't be null");

        $this->controller->exposeCreateJtlCustomerOrder(new Order(null));
    }

    public function testThrowsWhenCustomerIdIsZero(): void
    {
        $this->prepareController();

        $order              = $this->makeOrder();
        $order->id_customer = 0;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Can't load Customer from Order");

        $this->controller->exposeCreateJtlCustomerOrder($order);
    }

    public function testThrowsWhenLoadedCustomerIdDoesNotMatchOrderCustomerId(): void
    {
        $this->prepareController();

        // Force all Customer constructions to return id=999; order has id_customer=1
        Customer::$mockIdOverride = 999;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/does not match/');

        $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());
    }

    // -------------------------------------------------------------------------
    // Identity fields
    // -------------------------------------------------------------------------

    public function testReturnsJtlCustomerOrderInstance(): void
    {
        $this->prepareController();
        self::assertInstanceOf(JtlCustomerOrder::class, $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder()));
    }

    public function testSetsOrderIdFromPrestaOrderId(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertSame('5', $result->getId()->getEndpoint());
    }

    public function testSetsCustomerIdFromOrder(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertSame('1', $result->getCustomerId()->getEndpoint());
    }

    public function testSetsCurrencyIsoFromCurrencyStub(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertSame('EUR', $result->getCurrencyIso());
    }

    public function testSetsLanguageIsoFromStub(): void
    {
        // TestableCustomerOrderController::getJtlLanguageIsoFromLanguageId always returns 'eng'
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertSame('eng', $result->getLanguageIso());
    }

    // -------------------------------------------------------------------------
    // Order number (reference uniqueness)
    // -------------------------------------------------------------------------

    public function testOrderNumberEqualsReferenceWhenUnique(): void
    {
        $this->prepareController(referenceCount: '1');
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['reference' => 'REF-XYZ']));

        self::assertSame('REF-XYZ', $result->getOrderNumber());
    }

    public function testOrderReferenceIsEscapedInTheUniquenessQuery(): void
    {
        $this->prepareController();
        $queries = [];
        $db      = $this->createMock(Db::class);
        $db->method('getValue')
            ->willReturnCallback(function (mixed $sql) use (&$queries): string {
                $queries[] = (string)$sql;
                return '1';
            });
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);

        // PrestaShop does not validate the reference, other modules can set any value
        $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['reference' => "REF' OR '1'='1"]));

        $referenceQueries = \array_values(\array_filter($queries, static fn(string $sql): bool => \str_contains($sql, 'reference')));
        self::assertCount(1, $referenceQueries);
        // the PrestaShop stub's pSQL() is addslashes()
        self::assertStringContainsString(\addslashes("REF' OR '1'='1"), $referenceQueries[0]);
    }

    public function testOrderNumberGetsSuffixWhenReferenceIsDuplicated(): void
    {
        $this->prepareController(referenceCount: '2');
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['reference' => 'DUP-001']));

        // Order id = 5, so duplicate suffix is '-5'
        self::assertSame('DUP-001-5', $result->getOrderNumber());
    }

    // -------------------------------------------------------------------------
    // Financial fields
    // -------------------------------------------------------------------------

    public function testSetsTotalSumAndTotalSumGross(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder(
            $this->makeOrder(['total_paid' => 99.50, 'total_paid_tax_incl' => 118.41])
        );

        self::assertSame(99.50, $result->getTotalSum());
        self::assertSame(118.41, $result->getTotalSumGross());
    }

    public function testSetsPaymentModuleCode(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['module' => 'paypal']));

        self::assertNotEmpty($result->getPaymentModuleCode());
    }

    // -------------------------------------------------------------------------
    // Carrier / shipping
    // -------------------------------------------------------------------------

    public function testSetsShippingMethodNameFromCarrier(): void
    {
        Carrier::$mockNames[1] = 'DHL Express';
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['id_carrier' => 1]));

        self::assertSame('DHL Express', $result->getShippingMethodName());
    }

    public function testOrderWithoutCarrierHasNoShippingMethodAndNoShippingItem(): void
    {
        // PrestaShop gives an order of only virtual products id_carrier 0, whose Carrier has no name
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['id_carrier' => 0]));

        self::assertSame('', $result->getShippingMethodName());
        $shippingItems = array_filter(
            $result->getItems(),
            static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_SHIPPING
        );
        self::assertCount(0, $shippingItems);
    }

    public function testOrderWithoutCarrierButWithUntaxedShippingCostsKeepsTheShippingCosts(): void
    {
        // e.g. with PrestaShop's beta feature improved_shipment: no carrier and no order carrier, shipping costs in the
        // order (taxed shipping costs of such an order are not pulled, as their tax rate is unknown)
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('1');
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);
        $this->controller->setMockOrderItems([]);

        $result = $this->controller->exposeCreateJtlCustomerOrder(
            $this->makeOrder(['id_carrier' => 0, 'total_shipping_tax_excl' => 4.2, 'total_shipping_tax_incl' => 4.2])
        );

        $shippingItems = array_values(array_filter(
            $result->getItems(),
            static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_SHIPPING
        ));
        self::assertCount(1, $shippingItems);
        self::assertSame('', $shippingItems[0]->getName());
        self::assertSame(4.2, $shippingItems[0]->getPrice());
        self::assertSame(4.2, $shippingItems[0]->getPriceGross());
        self::assertSame(0.0, $shippingItems[0]->getVat());
    }

    public function testShippingItemIsPresentInItems(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        $shippingItems = array_values(array_filter(
            $result->getItems(),
            static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_SHIPPING
        ));

        self::assertCount(1, $shippingItems);
    }

    public function testProductItemsAndShippingItemAreBothPresent(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('1');
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);
        Context::setContext(new Context());

        $this->controller->setMockOrderItems([
            (new JtlCustomerOrderItem())->setName('Widget')->setType(JtlCustomerOrderItem::TYPE_PRODUCT)->setPrice(10.0)->setPriceGross(11.90)->setQuantity(2.0),
        ]);
        $this->controller->setMockShippingItem(
            (new JtlCustomerOrderItem())->setName('Standard Shipping')->setType(JtlCustomerOrderItem::TYPE_SHIPPING)->setPrice(5.0)->setPriceGross(5.95)->setQuantity(1.0)
        );

        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());
        $items  = $result->getItems();

        self::assertCount(2, $items);
        $productItems  = array_values(array_filter($items, static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_PRODUCT));
        $shippingItems = array_values(array_filter($items, static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_SHIPPING));
        self::assertSame('Widget', $productItems[0]->getName());
        self::assertSame('Standard Shipping', $shippingItems[0]->getName());
    }

    public function testProductItemsAreTheProductsOfTheOrderNotOfItsCart(): void
    {
        // the orders 5 and 6 of a split cart share the cart and the reference
        Carrier::$mockNames[1] = 'DHL Express';
        $this->controller->injectDb(new SqliteDb(
            'CREATE TABLE ps_orders (id_order INTEGER PRIMARY KEY, reference TEXT)',
            "INSERT INTO ps_orders VALUES (5, 'SPLIT-01'), (6, 'SPLIT-01')",
            'CREATE TABLE ps_order_detail (id_order_detail INTEGER PRIMARY KEY, id_order INTEGER, product_id INTEGER,'
            . ' product_attribute_id INTEGER, product_name TEXT, product_quantity INTEGER, product_reference TEXT,'
            . ' unit_price_tax_excl TEXT, unit_price_tax_incl TEXT, tax_computation_method INTEGER, tax_rate TEXT,'
            . ' ecotax TEXT, ecotax_tax_rate TEXT)',
            "INSERT INTO ps_order_detail VALUES (31, 5, 7, 0, 'Only in order 5', 1, 'A', '10.000000', '11.900000', 0,"
            . " '19.000', '0.000000', '0.000'),"
            . " (32, 6, 8, 0, 'Only in order 6', 1, 'B', '20.000000', '21.400000', 0, '7.000', '0.000000', '0.000')",
            'CREATE TABLE ps_order_detail_tax (id_order_detail INTEGER, id_tax INTEGER)',
            'INSERT INTO ps_order_detail_tax VALUES (31, 1), (32, 2)',
            'CREATE TABLE ps_tax (id_tax INTEGER PRIMARY KEY, rate TEXT)',
            "INSERT INTO ps_tax VALUES (1, '19.000'), (2, '7.000')",
            'CREATE TABLE ps_order_cart_rule (id_order_cart_rule INTEGER PRIMARY KEY, id_order INTEGER,'
            . ' id_cart_rule INTEGER, name TEXT, value TEXT, value_tax_excl TEXT, deleted INTEGER)',
            'CREATE TABLE ps_message (id_message INTEGER PRIMARY KEY, id_order INTEGER, message TEXT)'
        ));

        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['reference' => 'SPLIT-01']));

        $productItems = array_values(array_filter(
            $result->getItems(),
            static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_PRODUCT
        ));
        self::assertCount(1, $productItems);
        self::assertSame('7', $productItems[0]->getProductId()->getEndpoint());
        self::assertSame('Only in order 5', $productItems[0]->getName());
        self::assertSame(19.0, $productItems[0]->getVat());
        self::assertSame('SPLIT-01-5', $result->getOrderNumber());
    }

    public function testDiscountItemsAddedWhenCartRulesExist(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('1');
        $db->method('executeS')->willReturn([[
            'id_order_cart_rule' => '7', 'id_order' => '5', 'id_cart_rule' => '0', 'id_order_invoice' => '0',
            'name' => 'Flash Sale', 'value' => '5.000000', 'value_tax_excl' => '4.200000',
            'free_shipping' => '0', 'deleted' => '0',
        ]]);
        $this->controller->injectDb($db);
        $this->controller->setMockOrderItems([]);
        $this->controller->setMockShippingItem(
            (new JtlCustomerOrderItem())->setName('Shipping')->setType(JtlCustomerOrderItem::TYPE_SHIPPING)->setPrice(0.0)->setPriceGross(0.0)->setQuantity(1.0)
        );

        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['reference' => 'PROMO-01']));

        $couponItems = array_values(array_filter(
            $result->getItems(),
            static fn(JtlCustomerOrderItem $i) => $i->getType() === JtlCustomerOrderItem::TYPE_COUPON
        ));

        self::assertCount(1, $couponItems);
        self::assertSame('Flash Sale', $couponItems[0]->getName());
        self::assertSame(-5.0, $couponItems[0]->getPriceGross());
        self::assertSame('rule_7', $couponItems[0]->getId()->getEndpoint());
    }

    // -------------------------------------------------------------------------
    // Dates
    // -------------------------------------------------------------------------

    public function testSetsCreationDateFromDateAdd(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['date_add' => '2024-06-01 09:30:00']));

        $creationDate = $result->getCreationDate();
        self::assertInstanceOf(DateTimeInterface::class, $creationDate);
        self::assertSame('2024-06-01', $creationDate->format('Y-m-d'));
    }

    // -------------------------------------------------------------------------
    // Note
    // -------------------------------------------------------------------------

    public function testSetsNoteFromFirstMessage(): void
    {
        // read through the Db of the controller (the primary): Order::getFirstMessage() may read from a replica
        $this->controller->injectDb(new SqliteDb(
            'CREATE TABLE ps_orders (id_order INTEGER PRIMARY KEY, reference TEXT)',
            "INSERT INTO ps_orders VALUES (5, 'NOTE-001')",
            'CREATE TABLE ps_message (id_message INTEGER PRIMARY KEY, id_order INTEGER, message TEXT)',
            "INSERT INTO ps_message VALUES (4, 5, 'Second message'), (3, 5, 'Please leave at door'),"
            . " (2, 6, 'Message of another order')",
            'CREATE TABLE ps_order_cart_rule (id_order_cart_rule INTEGER PRIMARY KEY, id_order INTEGER,'
            . ' id_cart_rule INTEGER, name TEXT, value TEXT, value_tax_excl TEXT, deleted INTEGER)'
        ));
        $this->controller->setMockOrderItems([]);
        $this->controller->setMockShippingItem(
            (new JtlCustomerOrderItem())->setName('Shipping')->setType(JtlCustomerOrderItem::TYPE_SHIPPING)->setPrice(0.0)->setPriceGross(0.0)->setQuantity(1.0)
        );

        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder(['reference' => 'NOTE-001']));

        self::assertSame('Please leave at door', $result->getNote());
    }

    public function testThrowsWhenTheMessageCannotBeLoaded(): void
    {
        // an empty note would be linked and not pulled again once the database works again
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('1');
        $db->method('executeS')->willReturn(false);
        $this->controller->injectDb($db);
        $this->controller->setMockOrderItems([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not load the message of order 5');

        $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());
    }

    public function testNoteIsEmptyWhenNoFirstMessage(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertSame('', $result->getNote());
    }

    // -------------------------------------------------------------------------
    // Addresses
    // -------------------------------------------------------------------------

    public function testSetsBillingAddress(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertInstanceOf(JtlBillingAddress::class, $result->getBillingAddress());
    }

    public function testSetsShippingAddress(): void
    {
        $this->prepareController();
        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertInstanceOf(JtlShippingAddress::class, $result->getShippingAddress());
    }

    public function testAddressesWithUnknownCountryArePulledWithoutCountry(): void
    {
        // PrestaShop does not check that the country of an address exists, e.g. of the invoice address of an order
        $this->prepareController();
        $this->controller->mockCountryIso = null;
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('1');
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);

        $result = $this->controller->exposeCreateJtlCustomerOrder($this->makeOrder());

        self::assertSame('', $result->getBillingAddress()?->getCountryIso());
        self::assertSame('', $result->getShippingAddress()?->getCountryIso());
    }

    // -------------------------------------------------------------------------
    // Shipping tracking number
    // -------------------------------------------------------------------------

    public function testSetsShippingInfoFromShippingNumber(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('1');
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);
        Context::setContext(new Context());
        $this->controller->setMockOrderItems([]);
        $this->controller->setMockShippingItem(
            (new JtlCustomerOrderItem())->setName('Shipping')->setType(JtlCustomerOrderItem::TYPE_SHIPPING)->setPrice(0.0)->setPriceGross(0.0)->setQuantity(1.0)
        );

        $order = new class(5) extends Order {
            public function getShippingNumber(): ?string
            {
                return 'TRACK-123456';
            }
        };
        $order->id_currency = 1; $order->id_carrier = 1; $order->id_customer = 1;
        $order->id_address_invoice = 1; $order->id_address_delivery = 1;
        $order->id_cart = 1; $order->id_lang = 1;
        $order->reference = 'SHIP-001'; $order->module = 'paypal';
        $order->date_add = '2024-01-15 10:00:00'; $order->invoice_date = '2024-01-15 10:05:00';
        $order->delivery_date = '2024-01-16 12:00:00';
        $order->total_paid = 100.0; $order->total_paid_tax_incl = 119.0;

        self::assertSame('TRACK-123456', $this->controller->exposeCreateJtlCustomerOrder($order)->getShippingInfo());
    }
}
