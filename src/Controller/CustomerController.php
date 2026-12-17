<?php

declare(strict_types=1);

namespace jtl\Connector\Presta\Controller;

use Jtl\Connector\Core\Controller\DeleteInterface;
use Jtl\Connector\Core\Controller\PullInterface;
use Jtl\Connector\Core\Controller\PushInterface;
use Jtl\Connector\Core\Definition\Controller;
use Jtl\Connector\Core\Definition\IdentityType;
use Jtl\Connector\Core\Model\AbstractModel;
use Jtl\Connector\Core\Model\Identity;
use Jtl\Connector\Core\Model\QueryFilter;
use Jtl\Connector\Core\Model\Statistic;
use jtl\Connector\Presta\Utils\QueryBuilder;
use Jtl\Connector\Core\Model\Customer as JtlCustomer;
use Customer as PrestaCustomer;
use Address as PrestaAddress;
use PrestaShop\PrestaShop\Core\Foundation\IoC\Exception;

class CustomerController extends AbstractController implements PullInterface, PushInterface, DeleteInterface
{
    /**
     * @param QueryFilter $queryFilter
     * @return array|AbstractModel[]
     * @throws \PrestaShopDatabaseException
     */
    public function pull(QueryFilter $queryFilter): array
    {
        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);

        $sql = $queryBuilder
            ->select('c.*, c.id_customer AS cid, a.*, co.iso_code, cg.id_group')
            ->from(\_DB_PREFIX_ . 'customer', 'c')
            ->leftJoin(\_DB_PREFIX_ . 'address', 'a', 'a.id_customer = c.id_customer')
            ->leftJoin(\_DB_PREFIX_ . 'country', 'co', 'co.id_country = a.id_country')
            ->leftJoin(\_DB_PREFIX_ . 'customer_group', 'cg', 'c.id_customer = cg.id_customer')
            ->leftJoin(self::CUSTOMER_LINKING_TABLE, 'l', 'c.id_customer = l.endpoint_id')
            ->where('l.host_id IS NULL AND a.id_address IS NOT NULL')
            ->groupBy('c.id_customer')
            ->limit((int)$this->db->escape((string)$queryFilter->getLimit()));

        $results = $this->db->executeS($sql);

        $jtlCustomers = [];

        if (\is_array($results) && !empty($results)) {
            foreach ($results as $result) {
                try {
                    $jtlCustomers[] = $this->createJtlCustomer($result);
                } catch (\Throwable $error) {
                    $this->skipPulledRecord(Controller::CUSTOMER, (string)$result['id_customer'], $error);
                }
            }
        }

        return $jtlCustomers;
    }

    /**
     * @param array $prestaCustomer
     * @phpstan-param  array{
     *     id_customer: int,
     *     id_shop_group: int,
     *     id_shop: int,
     *     id_gender: int,
     *     id_default_group: int,
     *     id_lang: int,
     *     id_risk: int,
     *     company: string,
     *     siret: string,
     *     ape: string,
     *     firstname: string,
     *     lastname: string,
     *     email: string,
     *     passwd: string,
     *     last_passwd_gen: string,
     *     birthday: string,
     *     newsletter: int,
     *     ip_registration_newsletter: string,
     *     newsletter_date_add: string,
     *     optin: int,
     *     website: string|null,
     *     outstanding_allow_amount: string,
     *     show_public_prices: int,
     *     max_payment_days: int,
     *     secure_key: string,
     *     note: string,
     *     active: int,
     *     is_guest: int,
     *     deleted: int,
     *     date_add: string,
     *     date_upd: string,
     *     reset_password_token: string,
     *     reset_password_validity: string,
     *     cid: int,
     *     id_address: int,
     *     id_country: int,
     *     id_state: int,
     *     id_manufacturer: int,
     *     id_supplier: int,
     *     id_warehouse: int,
     *     alias: string,
     *     address1: string,
     *     address2: string,
     *     postcode: string,
     *     city: string,
     *     other: string,
     *     phone: string,
     *     phone_mobile: string,
     *     vat_number: string,
     *     dni: string,
     *     iso_code: string|null,
     *     id_group: int
     * } $prestaCustomer
     * @return JtlCustomer
     * @throws \PrestaShopDatabaseException
     */
    protected function createJtlCustomer(array $prestaCustomer): JtlCustomer
    {
        // the country is left-joined: PrestaShop does not check that the country of an address exists (CO-3860)
        if ($prestaCustomer['iso_code'] === null) {
            $this->logger->warning(\sprintf(
                'Country of the address of customer %s not found in PrestaShop, the customer is pulled without country',
                $prestaCustomer['id_customer']
            ));
        }

        $jtlCustomer = (new JtlCustomer())
            ->setId(new Identity((string)$prestaCustomer['id_customer']))
            ->setCustomerGroupId(new Identity((string)$prestaCustomer['id_group']))
            ->setBirthday($prestaCustomer['birthday'] === '0000-00-00'
                ? null
                : new \DateTime($prestaCustomer['birthday']))
            ->setCity($prestaCustomer['city'])
            ->setCompany($prestaCustomer['company'])
            ->setCountryIso($prestaCustomer['iso_code'] ?? '')
            ->setCreationDate(new \DateTime($prestaCustomer['date_add']))
            ->setCustomerNumber((string)$prestaCustomer['id_customer'])
            ->setEMail($prestaCustomer['email'])
            ->setExtraAddressLine($prestaCustomer['address2'])
            ->setFirstName($prestaCustomer['firstname'])
            ->setHasCustomerAccount(true)
            ->setHasNewsletterSubscription((bool)$prestaCustomer['newsletter'])
            ->setIsActive((bool)$prestaCustomer['active'])
            ->setLanguageIso($this->getJtlLanguageIsoFromLanguageId($prestaCustomer['id_lang']))
            ->setLastName($prestaCustomer['lastname'])
            ->setMobile($prestaCustomer['phone_mobile'])
            ->setPhone($prestaCustomer['phone'])
            ->setSalutation($this->determineSalutation(new PrestaCustomer($prestaCustomer['id_gender'])))
            ->setStreet($prestaCustomer['address1'])
            ->setVatNumber($prestaCustomer['vat_number'])
            ->setWebsiteUrl($prestaCustomer['website'] ?? '')
            ->setZipCode($prestaCustomer['postcode']);

        return $jtlCustomer;
    }

    /**
     * @param AbstractModel ...$jtlCustomer
     * @return AbstractModel[]
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException|Exception|\Exception
     */
    public function push(AbstractModel ...$jtlCustomer): array
    {
        return $this->forEachModel($jtlCustomer, fn(AbstractModel $model): AbstractModel => $this->pushOne($model));
    }

    /**
     * @param AbstractModel $jtlCustomer
     * @return AbstractModel
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException|Exception
     * @throws \Exception
     */
    private function pushOne(AbstractModel $jtlCustomer): AbstractModel
    {
        /** @var JtlCustomer $jtlCustomer */
        $endpoint = $jtlCustomer->getId()->getEndpoint();
        $isNew    = $endpoint === '';

        if (!$isNew) {
            $prestaCustomer = $this->createPrestaCustomer($jtlCustomer, new PrestaCustomer((int)$endpoint));
            if (!$prestaCustomer->update()) {
                throw new \Exception('Error updating Customer' . $jtlCustomer->getCustomerNumber());
            }
            $this->changeCustomerGroup($jtlCustomer, $prestaCustomer, empty($jtlCustomer->getId()->getEndpoint()));
            if (!$prestaCustomer->update()) {
                throw new \Exception('Error updating address on Customer' . $jtlCustomer->getCustomerNumber());
            }
            // The customer is linked right after it was added, so an earlier push may have failed on its address.
            // Not for a customer deleted in PrestaShop: it has no id, or its addresses are deleted on every update.
            if (
                !empty($prestaCustomer->id)
                && !$prestaCustomer->deleted
                && !PrestaAddress::getFirstCustomerAddressId((int)$prestaCustomer->id, false)
            ) {
                $this->addPrestaAddress($jtlCustomer, $prestaCustomer);
            }

            return $jtlCustomer;
        }

        $prestaCustomer = $this->createPrestaCustomer($jtlCustomer, new PrestaCustomer());
        if (!$this->addPrestaObject($prestaCustomer)) {
            // PrestaShop 9.1 and later refuse a second registered customer with the same e-mail address
            $existingId = PrestaCustomer::customerExists($jtlCustomer->getEMail(), true);
            $reason     = \is_int($existingId) && $existingId > 0
                ? ': PrestaShop already has a registered customer with this e-mail address (id ' . $existingId . ')'
                : '';
            throw new \RuntimeException('Error adding customer ' . $jtlCustomer->getCustomerNumber() . $reason);
        }
        // link right away, so that the next sync updates the customer even if the rest fails
        $jtlCustomer->getId()->setEndpoint((string)$prestaCustomer->id);
        $this->mapper->save(
            IdentityType::CUSTOMER,
            $jtlCustomer->getId()->getEndpoint(),
            $jtlCustomer->getId()->getHost()
        );

        $this->changeCustomerGroup($jtlCustomer, $prestaCustomer, true);
        $this->addPrestaAddress($jtlCustomer, $prestaCustomer);

        return $jtlCustomer;
    }

    /**
     * @param JtlCustomer    $jtlCustomer
     * @param PrestaCustomer $prestaCustomer
     * @return void
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \RuntimeException
     */
    private function addPrestaAddress(JtlCustomer $jtlCustomer, PrestaCustomer $prestaCustomer): void
    {
        $prestaAddress = $this->createPrestaAddress($jtlCustomer, new PrestaAddress(), $prestaCustomer);
        if (!$this->addPrestaObject($prestaAddress)) {
            throw new \RuntimeException('Error adding the address of customer ' . $jtlCustomer->getCustomerNumber());
        }
    }

    /**
     * @param JtlCustomer    $jtlCustomer
     * @param PrestaCustomer $prestaCustomer
     * @return PrestaCustomer
     * @throws \PrestaShopDatabaseException
     * @throws Exception
     */
    protected function createPrestaCustomer(JtlCustomer $jtlCustomer, PrestaCustomer $prestaCustomer): PrestaCustomer
    {
        $genPassword = \Tools::passwdGen(24);
        if (!\is_string($genPassword)) {
            throw new Exception('Error generating password');
        }
        $password = empty($prestaCustomer->passwd) ? \Tools::hash($genPassword) : $prestaCustomer->passwd;

        $prestaCustomer->id_shop = $this->getPrestaContextShopId();
        if ($jtlCustomer->getBirthday() !== null) {
            $prestaCustomer->birthday = $jtlCustomer->getBirthday()->format('Y-m-d');
        }
        $prestaCustomer->company    = $jtlCustomer->getCompany();
        $prestaCustomer->email      = $jtlCustomer->getEMail();
        $prestaCustomer->firstname  = $jtlCustomer->getFirstName();
        $prestaCustomer->newsletter = $jtlCustomer->getHasNewsletterSubscription();
        $prestaCustomer->active     = $jtlCustomer->getIsActive();
        $prestaCustomer->id_lang    = $this->getPrestaLanguageIdFromIso($jtlCustomer->getLanguageIso());
        $prestaCustomer->lastname   = $jtlCustomer->getLastName();
        $prestaCustomer->id_gender  = $jtlCustomer->getSalutation() === 'm' ? 1 : 0;
        $prestaCustomer->website    = $jtlCustomer->getWebsiteUrl();
        $prestaCustomer->passwd     = $password;

        return $prestaCustomer;
    }

    /**
     * @param JtlCustomer    $jtlCustomer
     * @param PrestaCustomer $prestaCustomer
     * @param bool           $isNew
     * @return void
     */
    protected function changeCustomerGroup(JtlCustomer $jtlCustomer, PrestaCustomer $prestaCustomer, bool $isNew): void
    {
        $isNew
            ? $prestaCustomer->addGroups([$jtlCustomer->getCustomerGroupId()->getEndpoint()])
            : $prestaCustomer->updateGroup([$jtlCustomer->getCustomerGroupId()->getEndpoint()]);
    }

    /**
     * @param JtlCustomer    $jtlCustomer
     * @param PrestaAddress  $prestaAddress
     * @param PrestaCustomer $prestaCustomer
     * @return PrestaAddress
     *
     * @throws \PrestaShopDatabaseException
     */
    protected function createPrestaAddress(
        JtlCustomer $jtlCustomer,
        PrestaAddress $prestaAddress,
        PrestaCustomer $prestaCustomer
    ): PrestaAddress {
        $countryId = $this->getPrestaCountryIdFromIso($jtlCustomer->getCountryIso());

        $prestaAddress->id_customer  = $prestaCustomer->id;
        $prestaAddress->alias        = $jtlCustomer->getStreet();
        $prestaAddress->firstname    = $jtlCustomer->getFirstName();
        $prestaAddress->lastname     = $jtlCustomer->getLastName();
        $prestaAddress->address1     = $jtlCustomer->getStreet();
        $prestaAddress->address2     = $jtlCustomer->getExtraAddressLine();
        $prestaAddress->postcode     = $jtlCustomer->getZipCode();
        $prestaAddress->city         = $jtlCustomer->getCity();
        $prestaAddress->phone        = $jtlCustomer->getPhone();
        $prestaAddress->phone_mobile = $jtlCustomer->getMobile();
        $prestaAddress->vat_number   = $jtlCustomer->getVatNumber();

        if ($countryId !== null) {
            $prestaAddress->id_country = $countryId;
        }

        return $prestaAddress;
    }

    /**
     * @param AbstractModel ...$model
     * @return AbstractModel[]
     * @throws \PrestaShopException
     */
    public function delete(AbstractModel ...$model): array
    {
        return $this->forEachModel($model, fn(AbstractModel $model): AbstractModel => $this->deleteOne($model));
    }

    /**
     * @param AbstractModel $model
     * @return AbstractModel
     * @throws \PrestaShopException
     */
    private function deleteOne(AbstractModel $model): AbstractModel
    {
        /** @var JtlCustomer $model */
        $customer = new PrestaCustomer((int)$model->getId()->getEndpoint());

        $customer->delete();

        return $model;
    }

    /**
     * @return Statistic
     */
    public function statistic(): Statistic
    {
        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);

        $sql = $queryBuilder
            ->select('COUNT(DISTINCT(c.id_customer))')
            ->from(\_DB_PREFIX_ . 'customer', 'c')
            ->leftJoin(self::CUSTOMER_LINKING_TABLE, 'l', 'c.id_customer = l.endpoint_id')
            ->leftJoin(\_DB_PREFIX_ . 'address', 'a', 'c.id_customer = a.id_customer')
            ->where('l.host_id IS NULL AND a.id_address IS NOT NULL');

        $result = $this->db->getValue($sql);

        return (new Statistic())
            ->setAvailable((int)$result)
            ->setControllerName($this->controllerName);
    }
}
