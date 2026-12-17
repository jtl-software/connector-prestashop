<?php

declare(strict_types=1);

namespace jtl\Connector\Presta\Controller;

use DI\Container;
use Jtl\Connector\Core\Definition\Action;
use Jtl\Connector\Core\Model\AbstractModel;
use Jtl\Connector\Core\Model\QueryFilter;
use Jtl\Connector\Core\SyncError\SyncErrorCollectorAwareInterface;
use Jtl\Connector\Core\SyncError\SyncErrorCollectorInterface;
use jtl\Connector\Presta\Mapper\PrimaryKeyMapper;
use jtl\Connector\Presta\Utils\QueryBuilder;
use PrestaShopDatabaseException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WhiteCube\Lingua\Service;

abstract class AbstractController implements LoggerAwareInterface, SyncErrorCollectorAwareInterface
{
    protected \Db $db;

    protected Container $container;

    protected string $controllerName;

    protected LoggerInterface $logger;

    protected PrimaryKeyMapper $mapper;

    protected ?SyncErrorCollectorInterface $syncErrorCollector = null;

    /** @var array<string, true>|null pull errors collected in this sync, by controller and id; loaded once */
    private ?array $collectedPullErrors = null;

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
     * @param SyncErrorCollectorInterface $collector
     * @return void
     */
    public function setSyncErrorCollector(SyncErrorCollectorInterface $collector): void
    {
        $this->syncErrorCollector  = $collector;
        $this->collectedPullErrors = null;
    }

    /**
     * Skips a record that the pull cannot map, instead of failing the whole pull: the record stays unlinked, so it
     * would fail every following pull as well and keep JTL-Wawi from pulling all other records (CO-3860).
     *
     * The error is logged and collected with the PrestaShop id of the record; the core reports the collected errors to
     * JTL-Wawi at the end of the sync (core.connector.finish). Every pull of a sync selects the record again, it is
     * collected only once per sync.
     *
     * Known limitation: the pull queries select the unlinked records without order, so skipped records keep coming
     * first. If a pull gets only records it has to skip, it returns none, and the following records of that type are
     * not pulled until the skipped ones are fixed in PrestaShop.
     *
     * @param string     $controller JTL controller name, e.g. Controller::CUSTOMER_ORDER
     * @param string     $endpointId PrestaShop id of the record
     * @param \Throwable $error
     * @return void
     */
    protected function skipPulledRecord(string $controller, string $endpointId, \Throwable $error): void
    {
        $this->logger->error(
            \sprintf(
                'Skipped %s %s in the pull, it is pulled again on the next sync: %s: %s',
                $controller,
                $endpointId,
                \get_class($error),
                $error->getMessage()
            ),
            ['exception' => $error]
        );

        if ($this->syncErrorCollector === null) {
            return;
        }

        $key = $controller . "\0" . $endpointId;
        try {
            if ($this->collectedPullErrors === null) {
                $collected = [];
                foreach ($this->syncErrorCollector->getAll() as $entry) {
                    if ($entry->getAction() === Action::PULL) {
                        $collected[$entry->getController() . "\0" . $entry->getEntityId()] = true;
                    }
                }
                $this->collectedPullErrors = $collected;
            }

            if (isset($this->collectedPullErrors[$key])) {
                return;
            }

            // JTL-Wawi gets the errors of pushes with its own ids, so the message says which id this is
            $this->syncErrorCollector->collect(
                $controller,
                Action::PULL,
                $endpointId,
                new \RuntimeException(
                    \sprintf('PrestaShop id %s: %s', $endpointId, $error->getMessage()),
                    0,
                    $error
                )
            );
            $this->collectedPullErrors[$key] = true;
        } catch (\Throwable $collectError) {
            // reporting the error must not fail the pull either
            $this->logger->warning(
                \sprintf(
                    'Could not collect the sync error of %s %s: %s: %s',
                    $controller,
                    $endpointId,
                    \get_class($collectError),
                    $collectError->getMessage()
                ),
                ['exception' => $collectError]
            );
        }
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
     * @return string the ISO code, or an empty string if PrestaShop has no country with this id
     * @throws PrestaShopDatabaseException
     * @throws \RuntimeException If the country cannot be loaded.
     */
    protected function getJtlCountryIsoFromPrestaCountryId(int|string $languageId): string
    {
        $sql = (new QueryBuilder())
            ->select('iso_code')
            ->from('country')
            ->where('id_country = ' . (int)$languageId);

        /** @var array<int, array{iso_code: string}>|false $result */
        $result = $this->db->executeS($sql->build());
        if (!\is_array($result)) {
            // not an empty country: the record would be linked without it and not pulled again
            throw new \RuntimeException(
                \sprintf('Could not load the country with id "%s" from PrestaShop', $languageId)
            );
        }

        if (!isset($result[0]['iso_code'])) {
            // PrestaShop does not check that the country of an address exists, and a country can be deleted (CO-3860)
            $this->logger->warning(\sprintf('Country with id "%s" not found in PrestaShop', $languageId));

            return '';
        }

        return $result[0]['iso_code'];
    }


    //TODO: Rewrite to support multiple leftjoins or remove.
    /**
     * @param QueryFilter $queryFilter
     * @param string      $linkingTable
     * @param string      $prestaTable
     * @param string      $columns
     * @param string|null $fromDate
     *
     * @return array<int, array<string, string>>
     * @throws PrestaShopDatabaseException|\PrestaShopException
     */
    protected function getNotLinkedEntities(
        QueryFilter $queryFilter,
        string $linkingTable,
        string $prestaTable,
        string $columns,
        ?string $fromDate = null
    ): array {
        $queryBuilder = new QueryBuilder();
        $queryBuilder->setUsePrefix(false);

        $fromDate = $fromDate !== null ? \str_replace('-', '', $fromDate) : null;

        $where = $fromDate === null ? '' : " AND pt.date_add >= $fromDate";
        $sql   = $queryBuilder
            ->select($columns)
            ->from(\_DB_PREFIX_ . $prestaTable, 'pt')
            ->leftJoin($linkingTable, 'lt', "pt.$columns = lt.endpoint_id")
            ->where('lt.host_id IS NULL' . $where)
            ->limit($queryFilter->getLimit());

        // if order table, check if order has deleted column
        if ($linkingTable === self::CUSTOMER_ORDER_LINKING_TABLE) {
            // PrestaShop writes the items, carrier and cart rules of a new order after the order itself and gives it
            // its state last: an order without state is still being created (or its creation failed)
            $sql->where('pt.current_state > 0');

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
