## unreleased
- CVE-2026-149603 - update symfony/http-foundation to 7.4.27: a crafted multipart request could make FileBag create an UploadedFile with a server path chosen by the client
- CO-3860 - a customer, order or payment that the pull cannot map no longer fails the pull of all of them on every sync: it is skipped and reported to JTL-Wawi with its PrestaShop id at the end of the sync, and pulled again on the next sync
  Skipped records still come first in every pull: if a pull gets only records that it has to skip, the records after them are pulled once the skipped ones are fixed in PrestaShop.
- CO-3860 - fix pulling customers and orders whose address has a country that does not exist in PrestaShop (PrestaShop does not check it when a visitor saves an address): they are pulled without country
- CO-3860 - fix pulling orders without carrier, e.g. of only virtual products: they are pulled without shipping method, and with a shipping item only if they have shipping costs, which are taken from the order if PrestaShop saved no carrier for it. PrestaShop then saves no tax rate for the shipping costs either: an order with taxed shipping costs and without carrier (as with PrestaShop's beta feature improved_shipment, which the connector does not support) is skipped and reported
- CO-3860 - fix pulling orders with a free gift cart rule of value 0, e.g. if the gift is sold out (division by zero)
- CO-3861 - an order of a split cart (PrestaShop splits a cart if no carrier delivers all of its products) is pulled with its own items instead of all items of the cart. The items are read from the order details, so they carry the product name as ordered, with the attributes of a variant as PrestaShop shows them
  Orders of split carts that JTL-Wawi imported with earlier versions keep all items of the cart there: correct them in JTL-Wawi by hand.
- CO-3861 - orders are pulled only once PrestaShop has given them a state: PrestaShop writes the order details after the order, so an order pulled while PrestaShop was still creating it could lack items. An order whose creation failed before it got a state is pulled only once it gets one, e.g. set in the PrestaShop back office
  The order details and their taxes, the cart rules and the message of an order are read from the primary database, like the order, not from a replica that may lag behind. If one of them cannot be read, the order is skipped and reported, and pulled again on the next sync.
- CO-3861 - the payment of a split cart, whose amount is the total of all orders of the cart, is pulled once instead of once for every order of the cart: for the order of the cart with the lowest id that JTL-Wawi has imported. This order shows as overpaid in JTL-Wawi: split the payment over the orders of the cart there by hand
  A payment that earlier versions pulled for every order of a split cart stays booked on all of them in JTL-Wawi: correct it there by hand.

## 3.0.0 _2026-11-12_
- CO-3743 - PrestaShop 9 only: 3.0.0 requires PrestaShop 9.0 or later (and PHP 8.3)
- CO-3743 - the module's back office menu entry opened "page not found" on PrestaShop 9, which requires an admin controller for it; the 3.0.0 upgrade migrates the menu entry of earlier releases and keeps its permissions
- CO-3743 - fix a JavaScript error on the configuration page on PrestaShop 9 (`displayFlags is not defined`)
- CO-3743 - PrestaShop 9 removed the meta keywords of products, categories and manufacturers: the connector no longer maps them (pulling manufacturers logged PHP warnings)
- CO-3684 - update jtl/connector core to 6 (includes CO-3671 authenticate before resolving the RPC method, CVE-2026-108082 ReDoS fix in symfony/http-foundation, and CO-3709 reject sessions that never passed core.connector.auth so a failed authentication can no longer be replayed as jtlauth)
  The bundled libraries are now prefixed with `JtlConnectorPrestaVendor\` so they no longer clash with PrestaShop's own Symfony, Monolog and Doctrine versions.
  Connector plugins in `plugins/` that type-hint `DI\Container`, `Noodlehaus\ConfigInterface` or Symfony's `EventDispatcher` have to use the prefixed class names.
  Requires `jtl/connector ^6.0.1` (the released CO-3709 security fix).
- CO-3684 - compare the connector token in constant time (CO-3468)
- CO-3744 - generate the connector token on install with a cryptographically secure random generator instead of the time-based `uniqid()`
  Existing shops keep their token: set a new random password on the module's configuration page and in JTL-Wawi.
- CO-3747 - resetting the links of one entity type (core.linker.clear) no longer deletes the links of all entity types (types sharing a link table, i.e. customers and customer groups or the image types, are still cleared together), and deleting a link without endpoint and host id no longer deletes the whole link table
- CO-3745 - escape the values from JTL-Wawi in SQL queries: endpoint ids in the ID mapping and in the combination image link, variation and variation value names (a name with an apostrophe created another attribute group or attribute on every push), and language and country ISO codes
- CO-3745 - escape PrestaShop's order reference when pulling orders (other modules can set any value)
- CO-3748 - downloading the logs on the configuration page no longer leaves an empty temp file behind
- CO-3746 - protect the var/ (sessions, logs), plugins/ and tmp/ directories against web access like config/ and db/, and move the legacy logs/ directory to var/log also when upgrading (it was only moved on install)
- CO-3746 - the release ZIP no longer stores every directory as world-writable (0777), which applied when it was unpacked manually on the server; only config/, db/, tmp/ and var/ stay writable
- CO-3735 - pushes no longer fail after PrestaShop saved the object when ps_eventbus is active without a linked PrestaShop account (as on a fresh PrestaShop 9.2), which saved no link, so the next sync added the entity again
  ps_eventbus 4.1.1 throws in its hooks when the call stack contains a callback called by a PHP function (upstream bug: https://github.com/PrestaShopCorp/ps_eventbus/issues/499); the connector no longer calls its push and delete handlers that way.
  If adding an object still fails after PrestaShop saved it, e.g. in a module hooked into it, the connector links the object anyway and logs a warning. Invalid translated fields still fail the push: they are now validated before the object is added, also on PrestaShop before 9.1.
- CO-3735 - every pushed entity is linked as soon as PrestaShop saved it: new manufacturers were linked with endpoint and host id swapped, and new customers, specifics and specific values were not linked at all, so every sync added them again
  If the rest of the push fails, the next sync completes it: a customer without an address gets one, and a variant image is assigned to its combination. New products and variants are still removed again when the rest of their push fails with an error. Existing specific values are updated now; a specific, specific value or product image deleted in the shop is added and linked again. A new object that PrestaShop saves only in part is removed again, as before for categories.
  The 3.0.0 upgrade removes the broken manufacturer link that earlier versions saved. Manufacturers, customers, specifics and specific values pushed with earlier versions stay unlinked: duplicates created that way have to be removed by hand. PrestaShop 9.1 and later refuse a second registered customer with the same e-mail address, so pushing such a customer again fails, with a message that names the customer already in the shop.
- CO-3734 - fix image pull and statistic on PrestaShop 9 (undefined constant _PS_PROD_IMG_DIR_)
- CO-3664 - fix inverted delete condition in ProductController that deleted the whole base product when deleting a single variant, and silently did nothing when deleting a plain product
- CO-3664 - fix possible SQL injection in ImageController::getPrestaImageI18n()
- CO-2117 - fix delivery time not set
- CO-3382 - fix customer group prices not saved as specific prices
- CO-3498 - fix main_category_id attribute imported as free text instead of integer
- CO-3385 - fix send stock
- CO-3684 - raise minimum PHP version to 8.3 (required by jtl/connector 6)

## 2.0.3 _2026-08-18_
- CO-2904 - fix broken linkings for categories
- CO-3043 - fix taxrate not found
- CO-2793 - fix base price not set
- CO-3585 - update jtl/connector core to 5.3.2: CO-3583 store session ids hashed (SHA-256) in SqliteSessionHandler instead of in plaintext

## 2.0.2 _2025-11-02_
- CO-2508 - Use wawi tracking lists
- CO-2686 - fix missing customer website
- CO-2786 - fix missing tab name
- CO-2764 - Prestashop 8.2 compatibility
- CO-2773 - add gpsr metadata to product description
- CO-2806 - add gpsr data to product features
- CO-2853 - fix language iso type

## 2.0.1 _2024-07-05_
- Fixed type errors

## 2.0.0 _2024-06-19_
- CO-2404 Update to Connector Core 5.2
  This update is no longer compatible with old Connector Plugins

## 1.13.4 _2023-08-08_
- CO-2373 - Fix database exception when rrp > net price

## 1.13.3 _2023-04-11_
- CO-2323 - Fixed wrong Presta Version in Wawi License check
- CO-2291 - Fix possible sql injections

## 1.13.2 _2022-11-08_
- CO-2103 - duplicate products on invalid characters

## 1.13.1  _2022-05-20_
- CO-2018 - Hotfix for product feature query

## 1.13.0 _2022-05-19_
- CO-1999 - Added support for watermark generation
- CO-1883 - Added support for product shipping carriers

## 1.12.1 _2022-03-15_
- Added missing product type on customer order line item
- CO-1951 - Fixed update procedure

## 1.12.0 _2022-02-01_
- CO-1881 - Added saving manufacturer part number in shop
- CO-1216 - Added recommended retail price as attribute in shop
- CO-1839 - Enabled updating customer data in shop
- CO-1877 - Fixed importing customer data
- CO-1804 - Fixed tax rate value when importing coupons in customer order
- CO-1776 - Fixed import articles with inactive languages

## 1.11.0 _2021-07-05_
- CO-1340 - Fixed multiple creation of images
- CO-1244 - Feature replaced connector.phar by lib/ folder
- Fixed table prefix in order pull

## 1.10.0 _2021-06-23_
- CO-314  - Added config option to decide if unknown product attributes should get deleted or not
- CO-1224 - Fixed problem with importing splitted orders
- CO-1463 - Added product tax class guessing on product push
- CO-1500 - Added support for not overriding features.json file on connector update
- CO-1525 - Added product tags handling support by using "tags" attribute

## 1.9.0 _2021-04-13_
- Increased minimum PHP version to 7.1.3, updated connector core to version 3 
- CO-1450 - Feature do not allow saving duplicated tracking codes
- CO-1395 - Feature added payment mappings
- CO-1309 - Feature added attribute 'delivery_out_stock' to control delivery time that are not in stock
- CO-1096 - Fixed use language code instead of country code 
- CO-817 - Fixed find tax rule for non german rates
- CO-418 - Added support for radio and select variation types

## 1.8.0 _2021-03-03_
- CO-1324 - Fixed image assignments for variations are deleted 
- CO-1064 - Improved base price handling
- CO-1050 - Transfer customer order messages in CustomerOrder notes

## 1.7.3 _2020-12-01_
- CO-1219 - Allow for save html or just iframe in product and category description (needs to be enabled in presta backend)

## 1.7.2 _2020-11-18_
- CO-1163 Fixed cover image not set
- CO-621 Fixed setting shipment tracking id

## 1.7.1 _2020-08-17_
- Fixed problem with not existing main category id during product import in JTL-Wawi

## 1.7.0 _2020-08-04_
- CO-854 - Added main category support by product attribute "main_category_id" (Category id from JTL-Wawi [kKategorie] has to be set)
- CO-974 - Added fix that payments can be pulled only when related order was pulled first into JTL-Wawi
- CO-1042 - Added importing product image titles as alt text
- CO-1044 - Fixed problem with translations from deactivated shop languages

## 1.6.3.1 _2020-06-15_
- CO-1003 - Fixed image alt text wasn't saved on push
- CO-864 - Added improvements in tax calculations

## 1.6.3 _2020-03-24_
- CO-845 - Add sort to product attributes
- CO-802 - Special prices fix

## 1.6.2.1
- CO-700 - Products with an endpoint_id of 0 are now ignored on stats and pull.
- Fixed the Delete call of the primarykeymapper

## 1.6.2
- CO-620 - Fixed division by zero error on CustomerOrder Pull (price = 0)
- CO-585 - Fixed default currency detection
- CO-604 - Fixed connector linking table collation on install/update
- CO-448 - Added Integrationtests
- CO-575 - Attributes are no longer pulled as Specifics
- CO-579 - Added ISBN, keywords, variation->values-> ean, stocklevel and sku are now filled on product pull
- CO-587 - Added Product price will now be set on the product itself instead of only in customer group prices
- CO-635 - Fixed ProductPrice push, previously failing on updating multiple prices at once

## 1.6.1
- Linking table access is now fixed
- Fixed image push (Error on setting the cover)

## 1.5.9
- CO-489 - Corrected Taxes for orders
- CO-366 - The linking table was split into seperate tables to improve performance
- CO-521 - Fixed a bug regarding cover images
- CO-530 - Implemented product special attributes like "products_status"

## 1.5.8.1
- Fixed a bug on ProductAttr push
- CO-489 - Corrected Taxes for order items

## 1.5.8
- CO-461 - Article prices that are too precise should now be rounded to 4 decimals
- CO-460 - Fixed Category-Parent for import
- CO-459 - Fixed Log-Downloading
- CO-458 - Products without consider_stock can now be bought
- CO-456 - Creation of duplicates should now be prevented

## 1.5.7
- CO-388 - Reworked the configuration page
- CO-390 - Refactoring to reduce logs
- CO-322 - Added Coupon handling

## 1.5.6
- CO-432 - Added support for purchase-price (wholesaleprice)

## 1.5.5
- Improved error messages
- Updated deprecated functions
- CO-360 - Added missing translations 
- CO-358 - Added an feature to delete inconsistent specific data through the module configuration 

## 1.5.4
- Added Connector Plugin support
- Added support for product specifics 
- Varcombi child attributes are now ignored because they are not supported. (And are now no longer removing varcombi father attributes)

## 1.5.3
- Fixed out of stock feature 
- CO-311 - Filled id_category_default with the first category that is sent.
- Added new build mechanism
- Extend build.xml

## 1.5.2
- Changed to new version management
- Added PriceGross on ShippingOrderItem
- Removed unnecessary exceptions

## 1.5.1
- Set salutation only in case a known id_gender value exists

## 1.4.1
- [fb8bc5b]
  bugfix for presta cover images

- [da36d83]
  added gross prices

- [54eda2d]
  changes to comply presta module validation requirements

- [0edc6f9]
  added module key for presta market

- [24b843a]
  bugfix for variation price
  add link table index checks

- [f610bd0]
  added order attribute for gift and gift message

## 1.4
- [5bc2177]
  added special price push

- [9f15251]
  added additional requirement checks on module install

## 1.3
- [d86b933]
  fixed tax rule selection on push

- [d28c9f3]
  check and set default varcombi on push
  set min quantity to 1 instead of 0

- [81b51e0]
  fixed permitNegativeStock

- [899b727]
  fixed tax group query

- [9014a86]
  workaround for invalid creationDate

- [098537b]
  updated changelog

- [c34590e]
  fixed db prefixes

## 1.2

## 1.1
- [841f053]
  fixed product attributes

- [a31ef49]
  updated changelog.md

## 1.0.9
- [edd0881]
  fixed product attr i18ns
  fixed shipping price quantity
  cleaned up old code

- [7ab567f]
  updated changelog

## 1.0.8
- [2c0ddfc]
  raised connector version

- [e66193c]
  changelog update

## 1.0.7
- [5f24bc6]
  removed direct function calls on getters
  fixed method definitions

- [bbaab76]
  added changelog

## 1.0.6
- [43abfb5]
  added writable-check on module install

