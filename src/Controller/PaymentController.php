<?php

declare(strict_types=1);

namespace jtl\Connector\Presta\Controller;

use Jtl\Connector\Core\Controller\PullInterface;
use Jtl\Connector\Core\Definition\Controller;
use Jtl\Connector\Core\Model\Identity;
use Jtl\Connector\Core\Model\QueryFilter;
use Jtl\Connector\Core\Model\Statistic;
use jtl\Connector\Presta\Utils\QueryBuilder;
use Jtl\Connector\Core\Model\Payment as JtlPayment;
use jtl\Connector\Presta\Utils\Utils;

class PaymentController extends AbstractController implements PullInterface
{
    /**
     * @param QueryFilter $queryFilter
     * @return array|\Jtl\Connector\Core\Model\AbstractModel[]
     * @throws \PrestaShopDatabaseException
     */
    public function pull(QueryFilter $queryFilter): array
    {
        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);

        // PrestaShop links a payment to the order reference, which all orders of a split cart share, and records one
        // payment of the total amount for all of them. A payment that PrestaShop assigned to the invoice of one order
        // of the reference only (Order::addOrderPayment() with an invoice, e.g. in the back office) is pulled for this
        // order once it is linked. Any other payment is pulled once, for the first linked order of the reference, so
        // that JTL-Wawi does not book the full amount on every one of these orders (CO-3861).
        $invoiceOrdersOfPayment      = \sprintf(
            'SELECT COUNT(DISTINCT ip.id_order) FROM %sorder_invoice_payment ip'
            . ' INNER JOIN %sorders io ON io.id_order = ip.id_order'
            . ' WHERE ip.id_order_payment = p.id_order_payment AND io.reference = p.order_reference',
            \_DB_PREFIX_,
            \_DB_PREFIX_
        );
        $invoiceOfOrder              = \sprintf(
            'SELECT 1 FROM %sorder_invoice_payment op'
            . ' WHERE op.id_order_payment = p.id_order_payment AND op.id_order = o.id_order',
            \_DB_PREFIX_
        );
        $lowerLinkedOrderOfReference = \sprintf(
            'SELECT 1 FROM %sorders fo INNER JOIN %s fl ON fl.endpoint_id = fo.id_order'
            . ' WHERE fo.reference = p.order_reference AND fo.id_order < o.id_order',
            \_DB_PREFIX_,
            self::CUSTOMER_ORDER_LINKING_TABLE
        );

        $sql = $queryBuilder
            ->select('p.*, o.id_order, o.module, o.payment')
            ->from(\_DB_PREFIX_ . 'order_payment', 'p')
            ->innerJoin(\_DB_PREFIX_ . 'orders', 'o', 'o.reference = p.order_reference')
            ->innerJoin(self::CUSTOMER_ORDER_LINKING_TABLE, 'co', 'co.endpoint_id = o.id_order')
            ->leftJoin(self::PAYMENT_LINKING_TABLE, 'l', 'p.id_order_payment = l.endpoint_id')
            ->where('l.host_id IS NULL')
            ->where("p.transaction_id != ''")
            ->where(\sprintf(
                '(((%1$s) = 1 AND EXISTS (%2$s)) OR ((%1$s) != 1 AND NOT EXISTS (%3$s)))',
                $invoiceOrdersOfPayment,
                $invoiceOfOrder,
                $lowerLinkedOrderOfReference
            ))
            ->limit($queryFilter->getLimit());

        /** @var array<int, array<string, string>> $prestaPayments */
        $prestaPayments = $this->db->executeS($sql->build());

        $jtlPayments = [];

        foreach ($prestaPayments as $prestaPayment) {
            try {
                $jtlPayments[] = $this->createJtlPayment($prestaPayment);
            } catch (\Throwable $error) {
                $this->skipPulledRecord(Controller::PAYMENT, (string)$prestaPayment['id_order_payment'], $error);
            }
        }

        return $jtlPayments;
    }

    /**
     * @param array<string, string> $prestaPayment
     * @return JtlPayment
     * @throws \Exception
     */
    protected function createJtlPayment(array $prestaPayment): JtlPayment
    {
        return (new JtlPayment())
            ->setId(new Identity((string)$prestaPayment['id_order_payment']))
            ->setCustomerOrderId(new Identity((string)$prestaPayment['id_order']))
            ->setCreationDate(new \DateTime($prestaPayment['date_add']))
            ->setPaymentModuleCode(Utils::mapPaymentModuleCode($prestaPayment['payment_method']))
            ->setTotalSum(Utils::stringToFloat($prestaPayment['amount']))
            ->setTransactionId(!empty($prestaPayment['transaction_id'])
                ? $prestaPayment['transaction_id']
                : $prestaPayment['order_reference']);
    }

    /**
     * @return Statistic
     */
    public function statistic(): Statistic
    {
        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);

        $sql = $queryBuilder
            ->select('COUNT(*)')
            ->from(\_DB_PREFIX_ . 'order_payment', 'p')
            ->leftJoin(self::PAYMENT_LINKING_TABLE, 'l', 'p.id_order_payment = l.endpoint_id')
            ->where("l.host_id IS NULL AND p.transaction_id != ''");

        $result = $this->db->getValue($sql->build());

        return (new Statistic())
            ->setAvailable((int)$result)
            ->setControllerName($this->controllerName);
    }
}
