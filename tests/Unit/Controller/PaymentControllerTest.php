<?php

declare(strict_types=1);

namespace Tests\Unit\Controller;

use DateTimeInterface;
use Db;
use Jtl\Connector\Core\Definition\PaymentType;
use Jtl\Connector\Core\Model\Payment as JtlPayment;
use Jtl\Connector\Core\Model\QueryFilter;
use jtl\Connector\Presta\Controller\PaymentController;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\InMemorySyncErrorCollector;
use Tests\Support\SqliteDb;

/**
 * Testable subclass that:
 * - overrides the constructor to avoid \Db::getInstance()
 * - exposes the protected createJtlPayment method
 */
final class TestablePaymentController extends PaymentController
{
    public function __construct()
    {
        $this->db             = new Db();
        $this->logger         = new NullLogger();
        $this->controllerName = 'PaymentController';
    }

    public function exposeCreateJtlPayment(array $data): JtlPayment
    {
        return $this->createJtlPayment($data);
    }

    public function injectDb(Db $db): void
    {
        $this->db = $db;
    }
}

final class PaymentControllerTest extends TestCase
{
    private TestablePaymentController $controller;

    protected function setUp(): void
    {
        $this->controller = new TestablePaymentController();
    }

    // -------------------------------------------------------------------------
    // createJtlPayment
    // -------------------------------------------------------------------------

    private function basePaymentData(): array
    {
        return [
            'id_order_payment' => '100',
            'id_order'         => '200',
            'date_add'         => '2023-06-15 10:00:00',
            'payment_method'   => 'paypal',
            'amount'           => '10.50',
            'transaction_id'   => 'txn-abc123',
            'order_reference'  => 'REF-001',
        ];
    }

    public function testCreateJtlPaymentSetsIdFromIdOrderPayment(): void
    {
        $result = $this->controller->exposeCreateJtlPayment($this->basePaymentData());

        self::assertSame('100', $result->getId()->getEndpoint());
    }

    public function testCreateJtlPaymentSetsCustomerOrderIdFromIdOrder(): void
    {
        $result = $this->controller->exposeCreateJtlPayment($this->basePaymentData());

        self::assertSame('200', $result->getCustomerOrderId()->getEndpoint());
    }

    public function testCreateJtlPaymentSetsCreationDateFromDateAdd(): void
    {
        $result = $this->controller->exposeCreateJtlPayment($this->basePaymentData());

        self::assertInstanceOf(DateTimeInterface::class, $result->getCreationDate());
        self::assertSame('2023-06-15 10:00:00', $result->getCreationDate()->format('Y-m-d H:i:s'));
    }

    public function testCreateJtlPaymentUsesTransactionIdWhenNotEmpty(): void
    {
        $data = $this->basePaymentData();
        $data['transaction_id'] = 'txn-abc123';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame('txn-abc123', $result->getTransactionId());
    }

    public function testCreateJtlPaymentFallsBackToOrderReferenceWhenTransactionIdIsEmpty(): void
    {
        $data                   = $this->basePaymentData();
        $data['transaction_id'] = '';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame('REF-001', $result->getTransactionId());
    }

    public function testCreateJtlPaymentMapsPaypalModuleCodeCorrectly(): void
    {
        $data                   = $this->basePaymentData();
        $data['payment_method'] = 'paypal';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(PaymentType::PAYPAL, $result->getPaymentModuleCode());
    }

    public function testCreateJtlPaymentMapsMollieModuleCodeCorrectly(): void
    {
        $data                   = $this->basePaymentData();
        $data['payment_method'] = 'mollie_banktransfer';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(PaymentType::MOLLIE, $result->getPaymentModuleCode());
    }

    public function testCreateJtlPaymentMapsBankTransferModuleCodeCorrectly(): void
    {
        $data                   = $this->basePaymentData();
        $data['payment_method'] = 'ps_wirepayment';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(PaymentType::BANK_TRANSFER, $result->getPaymentModuleCode());
    }

    public function testCreateJtlPaymentPassesThroughUnknownModuleCodeAsIs(): void
    {
        $data                   = $this->basePaymentData();
        $data['payment_method'] = 'unknown_module';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame('unknown_module', $result->getPaymentModuleCode());
    }

    public function testCreateJtlPaymentConvertsDecimalPointAmountToFloat(): void
    {
        $data           = $this->basePaymentData();
        $data['amount'] = '10.50';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(10.5, $result->getTotalSum());
    }

    public function testCreateJtlPaymentConvertsCommaDecimalAmountToFloat(): void
    {
        $data           = $this->basePaymentData();
        $data['amount'] = '10,50';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(10.5, $result->getTotalSum());
    }

    public function testCreateJtlPaymentConvertsZeroAmountToFloat(): void
    {
        $data           = $this->basePaymentData();
        $data['amount'] = '0';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(0.0, $result->getTotalSum());
    }

    public function testCreateJtlPaymentConvertsLargeAmountCorrectly(): void
    {
        $data           = $this->basePaymentData();
        $data['amount'] = '9999.99';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(9999.99, $result->getTotalSum());
    }

    public function testCreateJtlPaymentReturnsjPaymentInstance(): void
    {
        $result = $this->controller->exposeCreateJtlPayment($this->basePaymentData());

        self::assertInstanceOf(JtlPayment::class, $result);
    }

    public function testCreateJtlPaymentWithMollieExactNameReturnsMollieCode(): void
    {
        $data                   = $this->basePaymentData();
        $data['payment_method'] = 'mollie';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(PaymentType::MOLLIE, $result->getPaymentModuleCode());
    }

    public function testCreateJtlPaymentWithKlarnaModuleCodeMapsToKlarna(): void
    {
        $data                   = $this->basePaymentData();
        $data['payment_method'] = 'klarnapaymentsofficial';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame(PaymentType::KLARNA, $result->getPaymentModuleCode());
    }

    public function testCreateJtlPaymentWithDifferentOrderIds(): void
    {
        $data              = $this->basePaymentData();
        $data['id_order_payment'] = '999';
        $data['id_order']         = '888';

        $result = $this->controller->exposeCreateJtlPayment($data);

        self::assertSame('999', $result->getId()->getEndpoint());
        self::assertSame('888', $result->getCustomerOrderId()->getEndpoint());
    }

    public function testStatisticReturnsAvailableCount(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('getValue')->willReturn('7');
        $this->controller->injectDb($db);

        $result = $this->controller->statistic();

        self::assertSame(7, $result->getAvailable());
        self::assertSame('PaymentController', $result->getControllerName());
    }

    public function testPullWithNoPaymentsReturnsEmptyArray(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn([]);
        $this->controller->injectDb($db);

        $filter = new QueryFilter();
        $result = $this->controller->pull($filter);

        self::assertSame([], $result);
    }

    public function testPullWithOnePaymentReturnsMappedPayment(): void
    {
        $paymentData = [[
            'id_order_payment' => '100',
            'id_order'         => '200',
            'date_add'         => '2023-06-15 10:00:00',
            'payment_method'   => 'paypal',
            'amount'           => '10.50',
            'transaction_id'   => 'txn-abc123',
            'order_reference'  => 'REF-001',
        ]];

        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn($paymentData);
        $this->controller->injectDb($db);

        $filter = new QueryFilter();
        $result = $this->controller->pull($filter);

        self::assertCount(1, $result);
        self::assertInstanceOf(JtlPayment::class, $result[0]);
        self::assertSame('100', $result[0]->getId()->getEndpoint());
    }

    /**
     * Gives the controller a Db with the payment and order tables of PrestaShop and the link tables of the connector.
     *
     * @param string ...$inserts INSERT statements for these tables
     */
    private function injectPaymentTables(string ...$inserts): void
    {
        $this->controller->injectDb(new SqliteDb(
            'CREATE TABLE ps_orders (id_order INTEGER PRIMARY KEY, reference TEXT, module TEXT, payment TEXT)',
            'CREATE TABLE ps_order_payment (id_order_payment INTEGER PRIMARY KEY, order_reference TEXT, amount TEXT,'
            . ' payment_method TEXT, transaction_id TEXT, date_add TEXT)',
            'CREATE TABLE ps_order_invoice_payment (id_order_invoice INTEGER, id_order_payment INTEGER, id_order INTEGER,'
            . ' PRIMARY KEY (id_order_invoice, id_order_payment))',
            'CREATE TABLE jtl_connector_link_customer_order (endpoint_id INTEGER PRIMARY KEY, host_id INTEGER)',
            'CREATE TABLE jtl_connector_link_payment (endpoint_id INTEGER PRIMARY KEY, host_id INTEGER)',
            ...$inserts
        ));
    }

    /**
     * @return string[] the pulled payments, as "<payment> for order <order>"
     */
    private function pullPayments(): array
    {
        $pulled = [];
        foreach ($this->controller->pull(new QueryFilter()) as $payment) {
            $pulled[] = $payment->getId()->getEndpoint() . ' for order ' . $payment->getCustomerOrderId()->getEndpoint();
        }
        \sort($pulled);

        return $pulled;
    }

    public function testPullTakesEachPaymentOnceForTheFirstLinkedOrderOfItsReference(): void
    {
        // PrestaShop records one payment of the total amount for all orders of a split cart, which share the reference
        $this->injectPaymentTables(
            "INSERT INTO ps_orders VALUES (10, 'SPLIT', 'ps_wirepayment', 'Bank transfer'),"
            . " (11, 'SPLIT', 'ps_wirepayment', 'Bank transfer'), (20, 'LOWEST-UNLINKED', 'paypal', 'PayPal'),"
            . " (21, 'LOWEST-UNLINKED', 'paypal', 'PayPal'), (30, 'UNLINKED', 'paypal', 'PayPal'),"
            . " (40, 'SINGLE', 'paypal', 'PayPal'), (50, 'NO-TRANSACTION', 'paypal', 'PayPal'),"
            . " (60, 'PULLED', 'paypal', 'PayPal')",
            'INSERT INTO jtl_connector_link_customer_order VALUES (10, 1), (11, 2), (21, 3), (40, 4), (50, 5), (60, 6)',
            "INSERT INTO ps_order_payment VALUES (1, 'SPLIT', '65.26', 'paypal', 'tx-1', '2026-12-01 10:00:00'),"
            . " (2, 'LOWEST-UNLINKED', '10.00', 'paypal', 'tx-2', '2026-12-01 10:00:00'),"
            . " (3, 'UNLINKED', '10.00', 'paypal', 'tx-3', '2026-12-01 10:00:00'),"
            . " (4, 'SINGLE', '19.99', 'paypal', 'tx-4', '2026-12-01 10:00:00'),"
            . " (5, 'NO-TRANSACTION', '5.00', 'paypal', '', '2026-12-01 10:00:00'),"
            . " (6, 'PULLED', '7.00', 'paypal', 'tx-6', '2026-12-01 10:00:00')",
            'INSERT INTO jtl_connector_link_payment VALUES (6, 9)'
        );

        self::assertSame(['1 for order 10', '2 for order 21', '4 for order 40'], $this->pullPayments());
    }

    public function testPullTakesAPaymentAssignedToTheInvoiceOfOneOrderOfItsReferenceForThisOrder(): void
    {
        // PrestaShop assigns a payment to the invoice of one order if it is added for this invoice (e.g. in the back
        // office), and a payment of the reference to the invoice of every order of the reference that gets one
        $this->injectPaymentTables(
            "INSERT INTO ps_orders VALUES (10, 'ONE', 'paypal', 'PayPal'), (11, 'ONE', 'paypal', 'PayPal'),"
            . " (20, 'NOT-YET-LINKED', 'paypal', 'PayPal'), (21, 'NOT-YET-LINKED', 'paypal', 'PayPal'),"
            . " (30, 'ALL', 'paypal', 'PayPal'), (31, 'ALL', 'paypal', 'PayPal'), (40, 'OTHER', 'paypal', 'PayPal')",
            'INSERT INTO jtl_connector_link_customer_order VALUES (10, 1), (11, 2), (20, 3), (30, 4), (31, 5), (40, 6)',
            "INSERT INTO ps_order_payment VALUES (1, 'ONE', '20.00', 'paypal', 'tx-1', '2026-12-01 10:00:00'),"
            . " (2, 'NOT-YET-LINKED', '20.00', 'paypal', 'tx-2', '2026-12-01 10:00:00'),"
            . " (3, 'ALL', '40.00', 'paypal', 'tx-3', '2026-12-01 10:00:00'),"
            . " (4, 'OTHER', '20.00', 'paypal', 'tx-4', '2026-12-01 10:00:00')",
            // the invoice of an order of another reference does not count
            'INSERT INTO ps_order_invoice_payment VALUES (1, 1, 11), (2, 2, 21), (3, 3, 30), (4, 3, 31), (5, 4, 10)'
        );

        // payment 2 waits until order 21 is linked
        self::assertSame(['1 for order 11', '3 for order 30', '4 for order 40'], $this->pullPayments());
    }

    public function testPullSkipsAPaymentThatCannotBeMappedAndCollectsItsError(): void
    {
        $broken                     = $this->basePaymentData();
        $broken['id_order_payment'] = '101';
        $broken['date_add']         = 'not a date';
        $valid                      = $this->basePaymentData();
        $valid['id_order_payment']  = '102';

        $db = $this->createMock(Db::class);
        $db->method('executeS')->willReturn([$broken, $valid]);
        $this->controller->injectDb($db);
        $collector = new InMemorySyncErrorCollector();
        $this->controller->setSyncErrorCollector($collector);

        $result = $this->controller->pull(new QueryFilter());

        self::assertCount(1, $result);
        self::assertSame('102', $result[0]->getId()->getEndpoint());
        $errors = $collector->getAll();
        self::assertCount(1, $errors);
        self::assertSame('Payment', $errors[0]->getController());
        self::assertSame('101', $errors[0]->getEntityId());
    }
}

