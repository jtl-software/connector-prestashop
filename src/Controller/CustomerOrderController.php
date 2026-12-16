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
use OrderDetail as PrestaOrderDetail;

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
            ->setNote($prestaOrder->getFirstMessage() ?: '')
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

        if ($prestaOrder->getCartRules() > 0) {
            $this->addDiscountItems($prestaOrder, $jtlOrder);
        }

        $this->setStates($prestaOrder, $jtlOrder);

        return $jtlOrder;
    }

    /**
     * @param PrestaCustomerOrder $prestaOrder
     * @param JtlCustomerOrder    $jtlOrder
     *
     * @return void
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    private function addDiscountItems(PrestaCustomerOrder $prestaOrder, JtlCustomerOrder $jtlOrder): void
    {
        $rules = $prestaOrder->getCartRules();
        /** @var array{
         *     id_order_cart_rule: int,
         *     id_order: int,
         *     id_cart_rule: int,
         *     id_order_invoice: int,
         *     name: string,
         *     value: float,
         *     value_tax_excl: float,
         *     free_shipping: int,
         *     deleted: int,
         *     } $rule
         */
        foreach ($rules as $rule) {
            $item = new JtlCustomerOrderItem();
            $code = "";
            if ($rule['id_cart_rule']) {
                $cartRule = new \CartRule($rule['id_cart_rule']);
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
            // PrestaShop saves no order carrier for an order without carrier, e.g. with its feature improved_shipment,
            // which keeps the shipping costs in the order only, and sets no carrier tax rate for it (CO-3860)
            $price      = (float)$prestaOrder->total_shipping_tax_excl;
            $priceGross = (float)$prestaOrder->total_shipping_tax_incl;
            if ($vat === 0.0 && $price !== 0.0) {
                $vat = \round(($priceGross / $price - 1) * 100, 2);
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
     * @param PrestaCustomerOrder $prestaOrder
     *
     * @return array<JtlCustomerOrderItem>
     * @throws \PrestaShopDatabaseException|\RuntimeException
     */
    protected function getCustomerOrderItems(PrestaCustomerOrder $prestaOrder): array
    {
        $orderDetails = $prestaOrder->getProductsDetail();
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
             *     unit_price_tax_incl: float|string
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
     *     unit_price_tax_incl: float|string
     *     } $orderDetail
     *
     * @return JtlCustomerOrderItem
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
            ->setVat($this->getOrderDetailTaxRate((int)$orderDetail['id_order_detail']));
    }

    /**
     * Returns the tax rate of an order detail as PrestaShop computes it for the order (Order::setProductPrices()).
     *
     * @param int $orderDetailId
     *
     * @return float
     */
    protected function getOrderDetailTaxRate(int $orderDetailId): float
    {
        return (float)PrestaOrderDetail::getTaxCalculatorStatic($orderDetailId)->getTotalRate();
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
