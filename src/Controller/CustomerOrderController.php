<?php

declare(strict_types=1);

namespace jtl\Connector\Presta\Controller;

use Address as PrestaAddress;
use Carrier as PrestaCarrier;
use Currency as PrestaCurrency;
use Customer as PrestaCustomer;
use Jtl\Connector\Core\Controller\PullInterface;
use Jtl\Connector\Core\Definition\Controller;
use Jtl\Connector\Core\Model\AbstractModel;
use Jtl\Connector\Core\Model\CustomerOrder as JtlCustomerOrder;
use Jtl\Connector\Core\Model\CustomerOrderBillingAddress as JtlCustomerOrderBillingAddress;
use Jtl\Connector\Core\Model\CustomerOrderItem as JtlCustomerOrderItem;
use Jtl\Connector\Core\Model\CustomerOrderShippingAddress as JtlCustomerOrderShippingAddress;
use Jtl\Connector\Core\Model\Identity;
use Jtl\Connector\Core\Model\QueryFilter;
use Jtl\Connector\Core\Model\Statistic;
use jtl\Connector\Presta\Utils\QueryBuilder;
use jtl\Connector\Presta\Utils\Utils;
use Order as PrestaCustomerOrder;
use OrderCarrier as PrestaOrderCarrier;

class CustomerOrderController extends AbstractController implements PullInterface
{
    /**
     * @param QueryFilter $queryFilter
     *
     * @return array|AbstractModel[]
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    public function pull(QueryFilter $queryFilter): array
    {
        $fromDate = !empty(\Configuration::get('jtlconnector_from_date'))
            ? \Configuration::get('jtlconnector_from_date')
            : null;

        $prestaOrderIds = $this->getNotLinkedEntities(
            $queryFilter,
            self::CUSTOMER_ORDER_LINKING_TABLE,
            'orders',
            'id_order',
            $fromDate
        );

        $jtlOrders = [];

        foreach ($prestaOrderIds as $prestaOrderId) {
            /** @var array{id_order: int} $prestaOrderId */
            try {
                $jtlOrders[] = $this->createJtlCustomerOrder(new PrestaCustomerOrder($prestaOrderId['id_order']));
            } catch (\Throwable $error) {
                $this->skipPulledRecord(Controller::CUSTOMER_ORDER, (string)$prestaOrderId['id_order'], $error);
            }
        }

        return $jtlOrders;
    }

    /**
     * @param PrestaCustomerOrder $prestaOrder
     *
     * @return JtlCustomerOrder
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \RuntimeException
     */
    protected function createJtlCustomerOrder(PrestaCustomerOrder $prestaOrder): JtlCustomerOrder
    {
        $prestaCurrency        = new PrestaCurrency($prestaOrder->id_currency);
        $prestaCarrier         = new PrestaCarrier($prestaOrder->id_carrier);
        $prestaCustomer        = new PrestaCustomer($prestaOrder->id_customer);
        $prestaInvoiceAddress  = new PrestaAddress($prestaOrder->id_address_invoice);
        $prestaDeliveryAddress = new PrestaAddress($prestaOrder->id_address_delivery);

        if (\is_null($prestaOrder->id)) {
            throw new \RuntimeException("Presta Order id can't be null");
        }

        if (!\is_int($prestaCustomer->id)) {
            throw new \RuntimeException(
                \sprintf(
                    'Can\'t load Customer from Order %s, probably deleted Customer.',
                    $prestaOrder->id
                )
            );
        }

        if ($prestaCustomer->id !== (int)$prestaOrder->id_customer) {
            throw new \RuntimeException(
                \sprintf(
                    'Customer ID %s from Order %s does not match Customer ID from Customer %s',
                    $prestaOrder->id_customer,
                    $prestaOrder->id,
                    $prestaCustomer->id
                )
            );
        }

        $orderNumber = $prestaOrder->reference;
        // check if a reference exists multiple times
        $qb    = new QueryBuilder();
        $sql   = $qb->select('COUNT(*)')
            ->from('orders')
            ->where("reference = '" . \pSQL((string)$orderNumber) . "'");
        $count = $this->db->getValue($sql);
        if ($count > 1) {
            $orderNumber = \sprintf("%s-%s", $orderNumber, $prestaOrder->id);
        }


        $jtlOrder = (new JtlCustomerOrder())
            ->setId(new Identity((string)$prestaOrder->id))
            ->setCustomerId(new Identity((string)$prestaOrder->id_customer))
            ->setNote($this->getOrderNote($prestaOrder))
            ->setBillingAddress(
                $this->createJtlCustomerOrderBillingAddress(
                    $prestaInvoiceAddress,
                    $prestaCustomer
                )
            )
            ->setCreationDate($this->createDateTime($prestaOrder->date_add))
            ->setCurrencyIso($prestaCurrency->iso_code)
            ->setLanguageIso($this->getJtlLanguageIsoFromLanguageId($prestaOrder->id_lang))
            ->setOrderNumber($orderNumber)
            ->setPaymentDate($this->createDateTime($prestaOrder->invoice_date))
            ->setPaymentModuleCode(Utils::mapPaymentModuleCode($prestaOrder->module))
            ->setShippingAddress(
                $this->createJtlCustomerOrderShippingAddress(
                    $prestaDeliveryAddress,
                    $prestaCustomer
                )
            )
            ->setShippingDate($this->createDateTime($prestaOrder->delivery_date))
            ->setShippingInfo($prestaOrder->getShippingNumber() ?? '')
            // an order of only virtual products has no carrier (id_carrier 0), whose name is null (CO-3860)
            ->setShippingMethodName((string)$prestaCarrier->name)
            ->setTotalSum((float)$prestaOrder->total_paid)
            ->setTotalSumGross((float)$prestaOrder->total_paid_tax_incl)
            ->setItems(...$this->getCustomerOrderItems($prestaOrder));

        if (!empty($prestaCarrier->id) || (float)$prestaOrder->total_shipping_tax_incl > 0) {
            $jtlOrder->addItem($this->getShippingLineItem($prestaOrder, $prestaCarrier));
        }

        $this->addDiscountItems($prestaOrder, $jtlOrder);

        $this->setStates($prestaOrder, $jtlOrder);

        return $jtlOrder;
    }

    /**
     * Returns the first message of the order, which is its note. Not Order::getFirstMessage(), which may read from a
     * replica, see getCustomerOrderItems(): PrestaShop adds the message before it gives the order its state.
     *
     * @param PrestaCustomerOrder $prestaOrder
     *
     * @return string
     * @throws \PrestaShopDatabaseException
     * @throws \RuntimeException
     */
    private function getOrderNote(PrestaCustomerOrder $prestaOrder): string
    {
        $sql      = (new QueryBuilder())
            ->select('message')
            ->from('message')
            ->where('id_order = ' . (int)$prestaOrder->id)
            ->orderBy('id_message')
            ->limit(1);
        $messages = $this->db->executeS($sql->build());
        if (!\is_array($messages)) {
            throw new \RuntimeException(\sprintf('Could not load the message of order %s', $prestaOrder->id));
        }

        /** @var array<int, array{message: string|null}> $messages */
        return (string)($messages[0]['message'] ?? '');
    }

    /**
     * @param PrestaCustomerOrder $prestaOrder
     * @param JtlCustomerOrder    $jtlOrder
     *
     * @return void
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \RuntimeException
     */
    private function addDiscountItems(PrestaCustomerOrder $prestaOrder, JtlCustomerOrder $jtlOrder): void
    {
        // not Order::getCartRules(), which may read from a replica, see getCustomerOrderItems()
        $sql   = (new QueryBuilder())
            ->select('*')
            ->from('order_cart_rule')
            ->where('deleted = 0')
            ->where('id_order = ' . (int)$prestaOrder->id)
            ->orderBy('id_order_cart_rule');
        $rules = $this->db->executeS($sql->build());
        if (!\is_array($rules)) {
            throw new \RuntimeException(\sprintf('Could not load the cart rules of order %s', $prestaOrder->id));
        }

        /** @var array{
         *     id_order_cart_rule: int|string,
         *     id_cart_rule: int|string,
         *     name: string,
         *     value: float|string,
         *     value_tax_excl: float|string
         *     } $rule
         */
        foreach ($rules as $rule) {
            $item = new JtlCustomerOrderItem();
            $code = "";
            if ((int)$rule['id_cart_rule'] > 0) {
                $cartRule = new \CartRule((int)$rule['id_cart_rule']);
                $code     = $cartRule->code;
            }
            // PrestaShop keeps a rule with value 0 if it has a gift product, e.g. a gift that is sold out (CO-3860)
            $valueTaxExcl = (float)$rule['value_tax_excl'];
            $vat          = $valueTaxExcl !== 0.0
                ? \round(((float)$rule['value'] / $valueTaxExcl - 1) * 100, 2)
                : 0.0;
            $item->setType(JtlCustomerOrderItem::TYPE_COUPON)
                ->setId(new Identity(\sprintf('rule_%s', $rule['id_order_cart_rule'])))
                ->setName($rule['name'])
                ->setPrice($valueTaxExcl * -1)
                ->setPriceGross(((float)$rule['value']) * -1)
                ->setVat($vat)
                ->setQuantity(1)
                ->setNote(\sprintf('Code: %s', $code));
            $jtlOrder->addItem($item);
        }
    }

    /**
     * @param PrestaCustomerOrder $prestaOrder
     * @param PrestaCarrier       $carrier
     *
     * @return JtlCustomerOrderItem
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \RuntimeException If the order has taxed shipping costs, but neither an order carrier nor a tax rate.
     */
    protected function getShippingLineItem(
        PrestaCustomerOrder $prestaOrder,
        PrestaCarrier       $carrier
    ): JtlCustomerOrderItem {
        $vat            = (float)$prestaOrder->carrier_tax_rate;
        $orderCarrierId = (int)$prestaOrder->getIdOrderCarrier();
        if ($orderCarrierId > 0) {
            $orderCarrier = new PrestaOrderCarrier($orderCarrierId);
            $price        = (float)$orderCarrier->shipping_cost_tax_excl;
            $priceGross   = (float)$orderCarrier->shipping_cost_tax_incl;
        } else {
            // PrestaShop saves no order carrier for an order without carrier, e.g. with its beta feature
            // improved_shipment, which keeps the shipping costs in the order (and its shipments) only (CO-3860)
            $price      = (float)$prestaOrder->total_shipping_tax_excl;
            $priceGross = (float)$prestaOrder->total_shipping_tax_incl;
            // it sets no carrier tax rate for such an order either, and the rounded costs do not determine the rate
            // (4.20 net at 19% is 5.00 gross, which gives 19.05%): rather skip the order than guess its tax
            if ($vat === 0.0 && $priceGross !== $price) {
                throw new \RuntimeException(\sprintf(
                    'Order %s has taxed shipping costs but no carrier in PrestaShop (e.g. with its beta feature'
                    . ' improved_shipment, which the connector does not support), so their tax rate is unknown',
                    $prestaOrder->id
                ));
            }
        }

        return (new JtlCustomerOrderItem())
            ->setName((string)$carrier->name)
            ->setPrice($price)
            ->setPriceGross($priceGross)
            ->setQuantity(1)
            ->setType(JtlCustomerOrderItem::TYPE_SHIPPING)
            ->setVat($vat);
    }

    /**
     * Returns the items of the order from its order details, not from its cart: PrestaShop splits a cart into several
     * orders if no carrier delivers all of its products, so the cart holds the items of all these orders (CO-3861).
     *
     * Not Order::getProductsDetail(): PrestaShop reads it from a replica if the shop has one (_PS_USE_SQL_SLAVE_),
     * which can lag behind the order that the pull selected on the primary, so the order would be linked without
     * all of its items. This reads with the connection of the pull.
     *
     * @param PrestaCustomerOrder $prestaOrder
     *
     * @return array<JtlCustomerOrderItem>
     * @throws \PrestaShopDatabaseException|\RuntimeException
     */
    protected function getCustomerOrderItems(PrestaCustomerOrder $prestaOrder): array
    {
        $sql          = (new QueryBuilder())
            ->select('*')
            ->from('order_detail')
            ->where('id_order = ' . (int)$prestaOrder->id)
            ->orderBy('id_order_detail');
        $orderDetails = $this->db->executeS($sql->build());
        if (!\is_array($orderDetails)) {
            throw new \RuntimeException(\sprintf('Could not load the products of order %s', $prestaOrder->id));
        }

        $jtlOrderItems = [];
        foreach ($orderDetails as $orderDetail) {
            /** @var array{
             *     id_order_detail: int|string,
             *     product_id: int|string,
             *     product_attribute_id: int|string,
             *     product_name: string,
             *     product_quantity: int|string,
             *     product_reference: string|null,
             *     unit_price_tax_excl: float|string,
             *     unit_price_tax_incl: float|string,
             *     tax_rate: float|string,
             *     ecotax: float|string,
             *     ecotax_tax_rate: float|string
             *     } $orderDetail
             */
            $jtlOrderItems[] = $this->createJtlCustomerOrderItem($orderDetail);
        }

        return $jtlOrderItems;
    }

    /**
     * @param array $orderDetail
     * @phpstan-param  array{
     *     id_order_detail: int|string,
     *     product_id: int|string,
     *     product_attribute_id: int|string,
     *     product_name: string,
     *     product_quantity: int|string,
     *     product_reference: string|null,
     *     unit_price_tax_excl: float|string,
     *     unit_price_tax_incl: float|string,
     *     tax_rate: float|string,
     *     ecotax: float|string,
     *     ecotax_tax_rate: float|string
     *     } $orderDetail
     *
     * @return JtlCustomerOrderItem
     * @throws \PrestaShopDatabaseException
     * @throws \RuntimeException If the tax rate of the item cannot be determined.
     */
    protected function createJtlCustomerOrderItem(array $orderDetail): JtlCustomerOrderItem
    {
        $id = new Identity((string)$orderDetail['product_id']);
        if ((int)$orderDetail['product_attribute_id'] > 0) {
            // is variant
            $id = new Identity(\sprintf('%s_%s', $orderDetail['product_id'], $orderDetail['product_attribute_id']));
        }

        // the product name as ordered, PrestaShop appends the attributes of a variant
        return (new JtlCustomerOrderItem())
            ->setProductId($id)
            ->setName($orderDetail['product_name'])
            ->setPrice((float)$orderDetail['unit_price_tax_excl'])
            ->setPriceGross((float)$orderDetail['unit_price_tax_incl'])
            ->setQuantity((float)$orderDetail['product_quantity'])
            ->setSku((string)$orderDetail['product_reference'])
            ->setType(JtlCustomerOrderItem::TYPE_PRODUCT)
            ->setVat($this->getOrderDetailTaxRate($orderDetail));
    }

    /**
     * Returns the tax rate of an order detail as PrestaShop computes it for the order (Order::setProductPrices() with
     * OrderDetail::getTaxCalculatorStatic() and TaxCalculator::getTotalRate()).
     *
     * Not with getTaxCalculatorStatic(): it takes a failed query for an order detail without taxes, so the order would
     * be linked with the tax rate 0.
     *
     * @param array $orderDetail
     * @phpstan-param array{
     *     id_order_detail: int|string,
     *     unit_price_tax_excl: float|string,
     *     unit_price_tax_incl: float|string,
     *     tax_rate: float|string,
     *     ecotax: float|string,
     *     ecotax_tax_rate: float|string
     *     } $orderDetail
     *
     * @return float
     * @throws \PrestaShopDatabaseException
     * @throws \RuntimeException If the taxes cannot be loaded, or are missing although the prices are taxed.
     */
    protected function getOrderDetailTaxRate(array $orderDetail): float
    {
        $sql   = (new QueryBuilder())
            ->select('t.rate, d.tax_computation_method')
            ->from('order_detail_tax', 'odt')
            ->innerJoin('order_detail', 'd', 'd.id_order_detail = odt.id_order_detail')
            ->leftJoin('tax', 't', 't.id_tax = odt.id_tax')
            ->where('odt.id_order_detail = ' . (int)$orderDetail['id_order_detail']);
        $taxes = $this->db->executeS($sql->build());
        if (!\is_array($taxes)) {
            throw new \RuntimeException(
                \sprintf('Could not load the taxes of order detail %s', $orderDetail['id_order_detail'])
            );
        }
        if ($taxes === []) {
            return $this->getTaxRateWithoutTaxRows($orderDetail);
        }

        $rates             = [];
        $computationMethod = \TaxCalculator::COMBINE_METHOD;
        /** @var array{rate: float|string|null, tax_computation_method: int|string} $tax */
        foreach ($taxes as $tax) {
            $rates[]           = \abs((float)$tax['rate']);
            $computationMethod = (int)$tax['tax_computation_method'];
        }

        if ($computationMethod === \TaxCalculator::ONE_AFTER_ANOTHER_METHOD) {
            $factor = 1.0;
            foreach ($rates as $rate) {
                $factor *= 1 + $rate / 100;
            }

            return ($factor - 1) * 100;
        }

        return (float)\array_sum($rates);
    }

    /**
     * An order detail without taxes is untaxed, unless PrestaShop is just replacing its taxes, which it does with a
     * DELETE and an INSERT without a transaction: in Order::updateOrderDetailTax() (also after the order got its state)
     * and in OrderDetailUpdater::updateOrderDetailsTaxes() (when the order is edited in the back office).
     *
     * @param array $orderDetail
     * @phpstan-param array{
     *     id_order_detail: int|string,
     *     unit_price_tax_excl: float|string,
     *     unit_price_tax_incl: float|string,
     *     tax_rate: float|string,
     *     ecotax: float|string,
     *     ecotax_tax_rate: float|string
     *     } $orderDetail
     *
     * @return float
     * @throws \RuntimeException If the prices of the order detail are taxed.
     */
    private function getTaxRateWithoutTaxRows(array $orderDetail): float
    {
        // the prices include the ecotax, which PrestaShop taxes with a rate of its own
        $ecotax       = (float)$orderDetail['ecotax'];
        $ecotaxRate   = (float)$orderDetail['ecotax_tax_rate'];
        $productPrice = (float)$orderDetail['unit_price_tax_excl'] - $ecotax;
        $productGross = (float)$orderDetail['unit_price_tax_incl'] - $ecotax * (1 + $ecotaxRate / 100);
        // Prices and ecotax are saved to six decimals, the ecotax rate to three.
        $tolerance = 0.000001001 + \abs($ecotaxRate) * 0.000000005 + \abs($ecotax) * 0.000005;
        if ($productGross - $productPrice > $tolerance) {
            throw new \RuntimeException(\sprintf(
                'Order detail %s has taxed prices but no taxes in PrestaShop, so its tax rate is unknown',
                $orderDetail['id_order_detail']
            ));
        }

        // the prices of a free product cannot show its taxes: the tax rate that PrestaShop saved when it created the
        // order detail, which changes no amount (PrestaShop keeps it when it recalculates the taxes for another
        // address)
        if (\abs($productPrice) < 0.0000005) {
            return (float)$orderDetail['tax_rate'];
        }

        return 0.0;
    }

    /**
     * @param PrestaAddress  $prestaAddress
     * @param PrestaCustomer $prestaCustomer
     *
     * @return JtlCustomerOrderBillingAddress
     * @throws \PrestaShopDatabaseException
     * @throws \RuntimeException
     */
    protected function createJtlCustomerOrderBillingAddress(
        PrestaAddress  $prestaAddress,
        PrestaCustomer $prestaCustomer
    ): JtlCustomerOrderBillingAddress {
        try {
            $address = (new JtlCustomerOrderBillingAddress())
                ->setVatNumber($prestaAddress->vat_number)
                ->setCity($prestaAddress->city)
                ->setCompany($prestaAddress->company)
                ->setCountryIso($this->getJtlCountryIsoFromPrestaCountryId($prestaAddress->id_country))
                ->setEMail($prestaCustomer->email)
                ->setExtraAddressLine($prestaAddress->address2)
                ->setFirstName($prestaAddress->firstname)
                ->setLastName($prestaAddress->lastname)
                ->setMobile($prestaAddress->phone_mobile)
                ->setPhone($prestaAddress->phone)
                ->setSalutation($this->determineSalutation($prestaCustomer))
                ->setStreet($prestaAddress->address1)
                ->setZipCode($prestaAddress->postcode);
            // FIXME: wrong return type from core
            /** @var JtlCustomerOrderBillingAddress $address */
            return $address;
        } catch (\TypeError $e) {
            $message = \sprintf(
                'Error while creating Billing Address for Customer %s | Error: %s',
                $prestaCustomer->id,
                $e->getMessage()
            );
            $this->logger->info($message, ['customer' => $prestaCustomer, 'exception' => $e]);
            throw new \RuntimeException($message);
        }
    }

    /**
     * @param PrestaAddress  $prestaAddress
     * @param PrestaCustomer $prestaCustomer
     *
     * @return JtlCustomerOrderShippingAddress
     * @throws \PrestaShopDatabaseException
     * @throws \RuntimeException
     */
    protected function createJtlCustomerOrderShippingAddress(
        PrestaAddress  $prestaAddress,
        PrestaCustomer $prestaCustomer
    ): JtlCustomerOrderShippingAddress {
        try {
            $address = (new JtlCustomerOrderShippingAddress())
                ->setCity($prestaAddress->city)
                ->setCompany($prestaAddress->company)
                ->setCountryIso($this->getJtlCountryIsoFromPrestaCountryId($prestaAddress->id_country))
                ->setEMail($prestaCustomer->email)
                ->setExtraAddressLine($prestaAddress->address2)
                ->setFirstName($prestaAddress->firstname)
                ->setLastName($prestaAddress->lastname)
                ->setMobile($prestaAddress->phone_mobile)
                ->setPhone($prestaAddress->phone)
                ->setSalutation($this->determineSalutation($prestaCustomer))
                ->setStreet($prestaAddress->address1)
                ->setZipCode($prestaAddress->postcode);
            // FIXME: wrong return type from core
            /** @var JtlCustomerOrderShippingAddress $address */
            return $address;
        } catch (\TypeError $e) {
            $message = \sprintf(
                'Error while creating Shipping Address for Customer %s | Error: %s',
                $prestaCustomer->id,
                $e->getMessage()
            );
            $this->logger->info($message, ['customer' => $prestaCustomer, 'exception' => $e]);
            throw new \RuntimeException($message);
        }
    }

    /**
     * @param PrestaCustomerOrder $prestaOrder
     * @param JtlCustomerOrder    $jtlOrder
     *
     * @return void
     */
    private function setStates(PrestaCustomerOrder $prestaOrder, JtlCustomerOrder $jtlOrder): void
    {
        // CustomerOrders are always unpaid on first import, payment gets set via Payment pull
        $jtlOrder->setPaymentStatus(JtlCustomerOrder::PAYMENT_STATUS_UNPAID);
        if ($prestaOrder->hasBeenDelivered() == 1 || $prestaOrder->hasBeenShipped() == 1) {
            $jtlOrder->setStatus(JtlCustomerOrder::STATUS_SHIPPED);
        }
    }

    /**
     * @return Statistic
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \RuntimeException
     */
    public function statistic(): Statistic
    {
        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);
        $fromDate = !empty(\Configuration::get('jtlconnector_from_date'))
            ? 'AND o.date_add >= ' . \str_replace(
                '-',
                '',
                \Configuration::get('jtlconnector_from_date')
            )
            : '';

        $sql = $queryBuilder
            ->select('COUNT(*)')
            ->from(\_DB_PREFIX_ . 'orders', 'o')
            ->leftJoin(self::CUSTOMER_ORDER_LINKING_TABLE, 'l', 'o.id_order = l.endpoint_id')
            ->where('l.host_id IS NULL ' . $fromDate)
            // like the pull: an order without state is still being created
            ->where('o.current_state > 0');


        $sql2   = \sprintf("SHOW COLUMNS FROM `%sorders` LIKE 'deleted';", \_DB_PREFIX_);
        $result = $this->db->executeS($sql2);

        if (!\is_array($result)) {
            throw new \RuntimeException('Error while fetching deleted column from orders table');
        }

        if (\count($result) !== 0) {
            $sql->where('o.deleted = 0');
        }

        $result = $this->db->getValue($sql);

        return (new Statistic())
            ->setAvailable((int)$result)
            ->setControllerName($this->controllerName);
    }
}
