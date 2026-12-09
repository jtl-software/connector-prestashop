<?php

declare(strict_types=1);

namespace jtl\Connector\Presta\Controller;

use DI\Container;
use Jtl\Connector\Core\Model\AbstractModel;
use Jtl\Connector\Core\Model\QueryFilter;
use jtl\Connector\Presta\Mapper\PrimaryKeyMapper;
use jtl\Connector\Presta\Utils\QueryBuilder;
use PrestaShopDatabaseException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WhiteCube\Lingua\Service;

abstract class AbstractController implements LoggerAwareInterface
{
    protected \Db $db;

    protected Container $container;

    protected string $controllerName;

    protected LoggerInterface $logger;

    protected PrimaryKeyMapper $mapper;

    protected const
        CATEGORY_LINKING_TABLE       = 'jtl_connector_link_category',
        CUSTOMER_LINKING_TABLE       = 'jtl_connector_link_customer',
        CUSTOMER_ORDER_LINKING_TABLE = 'jtl_connector_link_customer_order',
        DELIVERY_NOTE_LINKING_TABLE  = 'jtl_connector_link_delivery_note',
        IMAGE_LINKING_TABLE          = 'jtl_connector_link_image',
        MANUFACTURER_LINKING_TABLE   = 'jtl_connector_link_manufacturer',
        PAYMENT_LINKING_TABLE        = 'jtl_connector_link_payment',
        PRODUCT_LINKING_TABLE        = 'jtl_connector_link_product',
        SPECIFIC_LINKING_TABLE       = 'jtl_connector_link_specific',
        SPECIFIC_VALUE_LINKING_TABLE = 'jtl_connector_link_specific_value',
        TAX_CLASS_LINKING_TABLE      = 'jtl_connector_link_tax_class';

    /**
     * @param PrimaryKeyMapper $mapper
     */
    public function __construct(PrimaryKeyMapper $mapper)
    {
        $this->db = \Db::getInstance();

        $reflect              = new \ReflectionClass($this);
        $this->controllerName = $reflect->getShortName();
        $this->logger         = new NullLogger();
        $this->mapper         = $mapper;
    }

    /**
     * @param LoggerInterface $logger
     * @return void
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Calls $handler for each model, in a plain loop, and returns the results.
     *
     * Not array_map(): the stack frame of a callback that an internal PHP function calls has no file and line.
     * Modules hooked into PrestaShop's actionObject*After hooks can trip over such a frame after PrestaShop saved the
     * object: ps_eventbus 4.1.1 (shipped with PrestaShop 9.2) reads the file of every frame in its error handler,
     * which runs when the shop isn't linked to a PrestaShop account, and throws a TypeError.
     *
     * @param AbstractModel[] $models
     * @param \Closure        $handler Called with each model, returns the model to respond with.
     * @phpstan-param \Closure(AbstractModel): AbstractModel $handler
     * @return AbstractModel[]
     */
    protected function forEachModel(array $models, \Closure $handler): array
    {
        $results = [];
        foreach ($models as $model) {
            $results[] = $handler($model);
        }

        return $results;
    }

    /**
     * Adds a new PrestaShop object and returns whether it was added, i.e. is in the database with an id.
     *
     * PrestaShop runs the actionObject*AddAfter hooks after the INSERT, so a module hooked there can throw although
     * the object was saved. Failing the push then would leave the object without a link, and the next sync would add
     * it again. So once the object has an id, such an error is logged as a warning and the object counts as added.
     * PrestaShop may not have finished it then, e.g. Category::add() assigns the customer groups after the hooks.
     *
     * The multilang fields are validated first: before 9.1, PrestaShop validates them only after the INSERT, and an
     * invalid value must fail the push instead of leaving a half-saved object that counts as added.
     *
     * If add() returns false although the object got an id, PrestaShop saved it only in part (e.g. without its _shop
     * or _lang rows). It is removed again, so that no unlinked object stays behind and the next sync adds it anew.
     *
     * @param \ObjectModel $object a new object, without an id
     * @return bool
     * @throws \PrestaShopException If a multilang field is invalid.
     * @throws \Throwable If adding the object fails before it got an id.
     */
    protected function addPrestaObject(\ObjectModel $object): bool
    {
        $isNew = empty($object->id);
        $object->validateFieldsLang();

        try {
            $added = $object->add();
        } catch (\Throwable $error) {
            if (!$isNew || empty($object->id)) {
                throw $error;
            }
            $this->logSavedDespiteError(\get_class($object), (string)$object->id, $error);

            return true;
        }

        if (!$added && $isNew && !empty($object->id)) {
            try {
                $object->delete();
            } catch (\Throwable $error) {
                $this->logger->warning(
                    \sprintf(
                        'Could not remove the partly saved %s %s: %s: %s',
                        \get_class($object),
                        (string)$object->id,
                        \get_class($error),
                        $error->getMessage()
                    ),
                    ['exception' => $error]
                );
            }

            return false;
        }

        return $added && !empty($object->id);
    }

    /**
     * @param string     $objectType
     * @param string     $id
     * @param \Throwable $error
     * @return void
     */
    protected function logSavedDespiteError(string $objectType, string $id, \Throwable $error): void
    {
        $this->logger->warning(
            \sprintf(
                'PrestaShop saved %s %s, but an error occurred afterwards, e.g. in a module hooked into it: %s: %s.'
                . ' The connector links it anyway; check it in the PrestaShop back office.',
                $objectType,
                $id,
                \get_class($error),
                $error->getMessage()
            ),
            ['exception' => $error]
        );
    }

    /**
     * @param numeric-string|int $langId
     * @return string
     * @throws PrestaShopDatabaseException
     * @throws \RuntimeException
     */
    protected function getJtlLanguageIsoFromLanguageId(string|int $langId): string
    {
        $sql = (new QueryBuilder())
            ->select('language_code, iso_code')
            ->from('lang')
            ->where("id_lang = $langId");

        /** @var array<int, array{language_code: string, iso_code: string}> $result */
        $result = $this->db->executeS($sql->build());

        if (empty($result)) {
            throw new \RuntimeException(
                \sprintf('Language with id "%s" not found in PrestaShop', $langId)
            );
        }

        $code = $result[0]['language_code'] ?: $result[0]['iso_code'];
        $code = \explode('-', $code)[0];

        if (\trim($code) === '') {
            throw new \RuntimeException(
                \sprintf('Language with id "%s" has no language code configured in PrestaShop', $langId)
            );
        }

        try {
            $linguaConverter = Service::createFromISO_639_1($code);
            return $linguaConverter->toISO_639_2b();
        } catch (\Exception $e) {
            throw new \RuntimeException(
                \sprintf('Unsupported ISO 639-1 language code "%s" for lang id "%s"', $code, $langId),
                0,
                $e
            );
        }
    }

    /**
     * @param string $languageIso
     * @throws PrestaShopDatabaseException
     * @throws \RuntimeException
     *
     * @return int
     */
    protected function getPrestaLanguageIdFromIso(string $languageIso): int
    {
        $languageIso = \trim($languageIso);
        if ($languageIso === '') {
            throw new \RuntimeException('Empty language ISO code provided');
        }
        if (\strlen($languageIso) === 3) {
            try {
                $linguaConverter = Service::createFromISO_639_2b($languageIso);
                $languageIso     = $linguaConverter->toISO_639_1();
            } catch (\Exception $e) {
                throw new \RuntimeException(
                    \sprintf('Unsupported ISO 639-2b language code: "%s"', $languageIso),
                    0,
                    $e
                );
            }
        }

        $sql = (new QueryBuilder())
            ->select('id_lang')
            ->from('lang')
            ->where("iso_code = '" . \pSQL($languageIso) . "'");

        /** @var array{0: array{id_lang: string|null}} $result */
        $result = $this->db->executeS($sql->build());

        if (\is_null($result[0]['id_lang'])) {
            throw new \RuntimeException("Language '$languageIso' is missing in Prestashop");
        }

        return (int)$result[0]['id_lang'];
    }

    /**
     * @param string $languageIso
     * @return int|null
     * @throws PrestaShopDatabaseException
     */
    protected function getPrestaCountryIdFromIso(string $languageIso): ?int
    {
        $sql = (new QueryBuilder())
            ->select('id_country')
            ->from('country')
            ->where("iso_code = '" . \pSQL($languageIso) . "'");

        /** @var array{0: array{id_country: string|null}}|array{} $result */
        $result = $this->db->executeS($sql->build());
        if (\count($result) === 0 || !isset($result[0]['id_country'])) {
            return null;
        }
        return (int)$result[0]['id_country'];
    }

    /**
     * @return int
     * @throws PrestaShopDatabaseException|\PrestaShopException|\RuntimeException
     */
    protected function getDefaultPrestaShopCountryId(): int
    {
        $sql = (new QueryBuilder())
            ->select('value')
            ->from('configuration')
            ->where("name = 'PS_COUNTRY_DEFAULT'");

        $result = $this->db->getValue($sql);

        if (!$result) {
            throw new \RuntimeException('Default country not found in PrestaShop configuration');
        }

        return (int)$result;
    }

    /**
     * @param int|string $languageId
     * @return string
     * @throws PrestaShopDatabaseException
     */
    protected function getJtlCountryIsoFromPrestaCountryId(int|string $languageId): string
    {
        $sql = (new QueryBuilder())
            ->select('iso_code')
            ->from('country')
            ->where("id_country = $languageId");

        /** @var array{0: array{iso_code: string}} $result */
        $result = $this->db->executeS($sql->build());
        return $result[0]['iso_code'];
    }


    //TODO: Rewrite to support multiple leftjoins or remove.
    /**
     * Converts a configured date (YYYY-MM-DD, optionally followed by a time) to the number YYYYMMDD.
     *
     * @param string $date
     *
     * @return int
     * @throws \InvalidArgumentException
     */
    protected function toDateNumber(string $date): int
    {
        if (\preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:\s.*)?$/', \trim($date), $matches) !== 1) {
            throw new \InvalidArgumentException(\sprintf('Invalid date "%s", expected YYYY-MM-DD', $date));
        }

        return (int)($matches[1] . $matches[2] . $matches[3]);
    }

    /**
     * @param QueryFilter $queryFilter
     * @param string      $linkingTable
     * @param string      $prestaTable
     * @param string      $columns
     * @param string|null $fromDate
     *
     * @return array<int, array<string, string>>
     * @throws PrestaShopDatabaseException|\PrestaShopException
     * @throws \InvalidArgumentException
     */
    protected function getNotLinkedEntities(
        QueryFilter $queryFilter,
        string $linkingTable,
        string $prestaTable,
        string $columns,
        ?string $fromDate = null
    ): array {
        foreach ([$linkingTable, $prestaTable, $columns] as $identifier) {
            if (\preg_match('/^[A-Za-z0-9_]+$/', $identifier) !== 1) {
                throw new \InvalidArgumentException(\sprintf('Invalid SQL identifier "%s"', $identifier));
            }
        }

        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);

        $where = $fromDate === null ? '' : \sprintf(' AND pt.date_add >= %d', $this->toDateNumber($fromDate));
        $sql   = $queryBuilder
            ->select($columns)
            ->from(\sprintf('%s%s', \_DB_PREFIX_, $prestaTable), 'pt')
            ->leftJoin($linkingTable, 'lt', \sprintf('pt.%s = lt.endpoint_id', $columns))
            ->where(\sprintf('lt.host_id IS NULL%s', $where))
            ->limit($queryFilter->getLimit());

        // if order table, check if order has deleted column
        if ($linkingTable === self::CUSTOMER_ORDER_LINKING_TABLE) {
            $sql2 = \sprintf("SHOW COLUMNS FROM `%s%s` LIKE 'deleted';", \_DB_PREFIX_, $prestaTable);
            /** @var array<int, array<string, string>> $result */
            $result = $this->db->executeS($sql2);
            if (\count($result) !== 0) {
                $sql->where('pt.deleted = 0');
            }
        }

        /** @var array<int, array<string, string>> $return */
        $return = $this->db->executeS($sql->build());
        return $return;
    }

    /**
     * @param \Customer $prestaCustomer
     * @return string
     */
    protected function determineSalutation(\Customer $prestaCustomer): string
    {
        $mappings = ['1' => 'm', '2' => 'w'];
        if (isset($mappings[$prestaCustomer->id_gender])) {
            return $mappings[$prestaCustomer->id_gender];
        }

        return '';
    }

    /**
     * @param string|null $date
     * @return \DateTimeInterface|null
     * @throws \Exception
     */
    protected function createDateTime(?string $date): ?\DateTimeInterface
    {
        if ($date === null) {
            return null;
        }

        if ($date === '0000-00-00') {
            return null;
        }

        $object = new \DateTime($date);

        if ($object < new \DateTime('1970-01-01 00:00:00')) {
            return null;
        }

        return $object;
    }

    /**
     * @return int
     * @throws \RuntimeException
     */
    protected function getPrestaContextLanguageId(): int
    {
        $language = \Context::getContext()?->language ?? throw new \RuntimeException('Language not found');

        // if prestashop ever fixes their doctypes, this can be removed
        /** @var \Language $language */
        return $language->id;
    }

    /**
     * @return int
     * @throws \RuntimeException
     */
    protected function getPrestaContextShopId(): int
    {
        return \Context::getContext()?->shop?->id ?? throw new \RuntimeException('Shop not found');
    }
}
