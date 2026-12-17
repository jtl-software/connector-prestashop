<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\CustomerOrder;

use Configuration;
use Db;
use Jtl\Connector\Core\Model\QueryFilter;
use RuntimeException;
use Tests\Support\SqliteDb;

/**
 * Covers statistic() — counting unlinked orders available for pull.
 *
 * Branches:
 *   - With / without the soft-delete `deleted` column in ps_orders.
 *   - With / without `jtlconnector_from_date` limiting the query window.
 *   - DB error path (executeS returns false → RuntimeException).
 */
final class CustomerOrderStatisticTest extends CustomerOrderControllerTestCase
{
    public function testReturnsAvailableCountFromDb(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn([]);
        $db->method('getValue')->willReturn('5');
        $this->controller->injectDb($db);

        $result = $this->controller->statistic();

        self::assertSame(5, $result->getAvailable());
        self::assertSame('CustomerOrderController', $result->getControllerName());
    }

    public function testWithDeletedColumnStillReturnsCorrectCount(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn([['Field' => 'deleted']]);
        $db->method('getValue')->willReturn('3');
        $this->controller->injectDb($db);

        self::assertSame(3, $this->controller->statistic()->getAvailable());
    }

    public function testThrowsWhenColumnQueryReturnsFalse(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn(false);
        $this->controller->injectDb($db);

        $this->expectException(RuntimeException::class);
        $this->controller->statistic();
    }

    public function testWithFromDateConfiguredReturnsFilteredCount(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn([]);
        $db->method('getValue')->willReturn('12');
        $this->controller->injectDb($db);

        Configuration::set('jtlconnector_from_date', '2024-01-01');

        $result = $this->controller->statistic();

        self::assertSame(12, $result->getAvailable());
        self::assertSame('CustomerOrderController', $result->getControllerName());
    }

    public function testWithFromDateAndDeletedColumnReturnsFilteredCount(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn([['Field' => 'deleted']]);
        $db->method('getValue')->willReturn('4');
        $this->controller->injectDb($db);

        Configuration::set('jtlconnector_from_date', '2024-06-01');

        self::assertSame(4, $this->controller->statistic()->getAvailable());
    }

    public function testDoesNotCountOrdersThatPrestaShopIsStillCreating(): void
    {
        // like the pull: PrestaShop gives a new order its state after it wrote all its rows
        $this->controller->injectDb(new SqliteDb(
            'CREATE TABLE ps_orders (id_order INTEGER PRIMARY KEY, current_state INTEGER)',
            'CREATE TABLE jtl_connector_link_customer_order (endpoint_id INTEGER PRIMARY KEY, host_id INTEGER)',
            'INSERT INTO ps_orders VALUES (1, 2), (2, 0), (3, 5), (4, 3)',
            'INSERT INTO jtl_connector_link_customer_order VALUES (3, 7)'
        ));

        self::assertSame(2, $this->controller->statistic()->getAvailable());
    }
}
