<?php
/**
 * Reads TackQuote configuration (Stores > Configuration > TackQuote > TackQuote Settings).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model;

use Magento\Store\Model\ScopeInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class Config
{
    private const XML_PATH_ENABLED = 'tackquote_quotes/general/enabled';
    private const XML_PATH_API_BASE_URL = 'tackquote_quotes/general/api_base_url';
    private const XML_PATH_API_KEY = 'tackquote_quotes/general/api_key';

    /** The configuration path of the API key, for the Connect writer (Model\Connect\KeyStore). */
    public const API_KEY_PATH = self::XML_PATH_API_KEY;
    private const XML_PATH_SHOW_BUTTON = 'tackquote_quotes/storefront/show_button';
    private const XML_PATH_BUTTON_LABEL = 'tackquote_quotes/storefront/button_label';
    private const XML_PATH_SHOW_ADD_TO_QUOTE = 'tackquote_quotes/storefront/show_add_to_quote';
    private const XML_PATH_ADD_TO_QUOTE_LABEL = 'tackquote_quotes/storefront/add_to_quote_label';
    private const XML_PATH_SHOW_ON_LISTING = 'tackquote_quotes/storefront/show_on_listing';
    private const XML_PATH_CHECKOUT_LABEL = 'tackquote_quotes/storefront/checkout_button_label';

    // "Connect with TackQuote": how the saved default-scope key arrived, and when.
    // Written only by Model\Connect\KeyStore. KEY_SHA256 is the SHA-256 of the key Connect
    // saved: a key pasted later no longer matches it, so it reads as pasted with no observer
    // and no reliance on how the obscured field reports "changed".
    public const XML_PATH_CONNECTED_VIA = 'tackquote_quotes/general/connected_via';
    public const XML_PATH_CONNECTED_AT = 'tackquote_quotes/general/connected_at';
    public const XML_PATH_CONNECTED_KEY_SHA256 = 'tackquote_quotes/general/connected_key_sha256';

    /** The saved key came from "Connect with TackQuote". */
    public const VIA_CONNECT = 'connect';
    /** The saved key was pasted (or saved before Connect existed). */
    public const VIA_KEY = 'key';

    // Quote-only / B2B catalog mode (1.3.0).
    private const XML_PATH_QUOTE_ONLY_ENABLED = 'tackquote_quotes/quote_only/enabled';
    private const XML_PATH_QUOTE_ONLY_SCOPE = 'tackquote_quotes/quote_only/applies_to';
    private const XML_PATH_QUOTE_ONLY_GROUPS = 'tackquote_quotes/quote_only/customer_groups';
    private const XML_PATH_QUOTE_ONLY_HIDE_PRICES = 'tackquote_quotes/quote_only/hide_prices';

    // B2B display on the product page (account price, volume table, order-limit notice,
    // buyer-group badge). Every switch defaults to 0 in etc/config.xml.
    private const XML_PATH_B2B_PREFIX = 'tackquote_quotes/b2b/';
    private const XML_PATH_B2B_GROUPS = 'tackquote_quotes/b2b/customer_groups';

    // B2B checkout enforcement (cart and checkout charge the account price; order limits are
    // refused). Both default to 0 in etc/config.xml.
    private const XML_PATH_ENFORCE_PRICES = 'tackquote_quotes/b2b_checkout/enforce_prices';
    private const XML_PATH_ENFORCE_ORDER_LIMITS = 'tackquote_quotes/b2b_checkout/enforce_order_limits';

    /**
     * Magento's own "Catalog Prices: Including Tax" setting. The same path as
     * Magento\Tax\Model\Config::CONFIG_XML_PATH_PRICE_INCLUDES_TAX (Tax/Model/Config.php:37),
     * read here so the module does not take a dependency on Magento_Tax for one flag.
     */
    private const XML_PATH_PRICE_INCLUDES_TAX = 'tax/calculation/price_includes_tax';

    /** Accepted quote checkout link (lane MG-QUOTE-CHECKOUT-LINK). */
    private const XML_PATH_QUOTE_CHECKOUT_ENABLED = 'tackquote_quotes/quote_checkout/enabled';

    /** "Your account price", with the store's own price struck through. */
    public const B2B_ACCOUNT_PRICE = 'enable_account_price';
    /** The quantity-break ("volume pricing") table. */
    public const B2B_QUANTITY_BREAKS = 'enable_quantity_breaks';
    /** "Order between X and Y units of this product." */
    public const B2B_ORDER_LIMITS = 'enable_order_limits';
    /** The buyer-group badge ("Tier 2"). */
    public const B2B_BUYER_GROUP = 'enable_buyer_group_badge';

    /** Every B2B display switch, in the order the admin screens list them. */
    public const B2B_FEATURES = [
        self::B2B_ACCOUNT_PRICE,
        self::B2B_QUANTITY_BREAKS,
        self::B2B_ORDER_LIMITS,
        self::B2B_BUYER_GROUP,
    ];

    // Wholesale and net-terms account tabs (lane MG-FORMS-TERMS). Both default to 0.
    private const XML_PATH_FORMS_WHOLESALE_TAB = 'tackquote_quotes/forms/enable_wholesale_tab';
    private const XML_PATH_FORMS_WHOLESALE_SLUG = 'tackquote_quotes/forms/wholesale_form_slug';
    private const XML_PATH_FORMS_NET_TERMS_TAB = 'tackquote_quotes/forms/enable_net_terms_tab';
    private const XML_PATH_FORMS_MY_QUOTES_TAB = 'tackquote_quotes/forms/enable_my_quotes_tab';
    /** The "Pay on net terms" method's own PO-number switch (Sales > Payment Methods path). */
    private const XML_PATH_NET_TERMS_PO_NUMBER = 'payment/tackquote_net_terms/po_number';
    /** This install's id, written ONCE by Setup\Patch\Data\CreateInstallId (default scope). */
    public const XML_PATH_INSTALL_ID = 'tackquote_quotes/identity/install_id';

    private const DEFAULT_API_BASE_URL = 'https://api.tackquote.com/v1';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * Holds the revoked-key flag (lane n10 G5). Null in unit tests that build Config with
     * two arguments: then no key is ever treated as revoked.
     *
     * @var CacheInterface|null
     */
    private $cache;

    /** Cache key prefix of the revoked-key flag; the suffix is a hash of the key itself. */
    private const REVOKED_CACHE_PREFIX = 'tackquote_key_revoked_';

    /** A year: the flag lasts until a Test connection passes or another key is saved. */
    private const REVOKED_CACHE_TTL = 31536000;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param CacheInterface|null $cache
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        ?CacheInterface $cache = null
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->cache = $cache;
    }

    /**
     * Whether TackQuote refused this scope's API key (a 401 with `code: api_key_invalid`).
     *
     * Keyed by a hash of the key, so a newly saved key starts clean.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isKeyRevoked(?int $storeId = null): bool
    {
        $key = $this->getApiKey($storeId);

        return $this->cache !== null && $key !== ''
            && (string) $this->cache->load($this->revokedCacheKey($key)) === '1';
    }

    /**
     * Remember that TackQuote refused this API key.
     *
     * @param string $apiKey
     * @return void
     */
    public function markKeyRevoked(string $apiKey): void
    {
        if ($this->cache !== null && $apiKey !== '') {
            $this->cache->save('1', $this->revokedCacheKey($apiKey), [], self::REVOKED_CACHE_TTL);
        }
    }

    /**
     * Forget that this API key was refused.
     *
     * @param string $apiKey
     * @return void
     */
    public function clearKeyRevoked(string $apiKey): void
    {
        if ($this->cache !== null && $apiKey !== '') {
            $this->cache->remove($this->revokedCacheKey($apiKey));
        }
    }

    /**
     * The cache id for one API key, which never contains the key itself.
     *
     * @param string $apiKey
     * @return string
     */
    private function revokedCacheKey(string $apiKey): string
    {
        return self::REVOKED_CACHE_PREFIX . substr(hash('sha256', $apiKey), 0, 16);
    }

    /**
     * Whether the module is enabled for the current website scope.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnabled(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The TackQuote API base URL for the given store.
     *
     * @param int|null $storeId
     * @return string Base URL without trailing slash.
     */
    public function getApiBaseUrl(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_API_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $value = rtrim(trim($value), '/');

        return $value !== '' ? $value : self::DEFAULT_API_BASE_URL;
    }

    /**
     * The API key, decrypted.
     *
     * The field uses Magento\Config\Model\Config\Backend\Encrypted, so what is stored —
     * and what ScopeConfig hands back — is CIPHERTEXT of the form "0:3:…". Returning that
     * directly meant the module authenticated to TackQuote with an encrypted blob and
     * every request came back "Invalid API key", no matter how correct the key was. The
     * encrypted backend model encrypts on write; nothing decrypts on read unless it is
     * done here.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getApiKey(?int $storeId = null): string
    {
        $stored = (string) $this->scopeConfig->getValue(
            self::XML_PATH_API_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($stored === '') {
            return '';
        }

        $decrypted = trim((string) $this->encryptor->decrypt($stored));
        if ($decrypted !== '') {
            return $decrypted;
        }

        // A value written straight to core_config_data (bin/magento config:set on an older
        // Magento, a migration, a fixture) is not ciphertext, and decrypt() returns ''
        // for it. Falling back to the raw value keeps those installs working rather than
        // silently treating a valid key as absent.
        return trim($stored);
    }

    /**
     * One value per TackQuote connection: a hash of the API base URL and the API key.
     *
     * Store views with the same two settings share it, and so share what TackQuote answered.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getCredentialsHash(?int $storeId = null): string
    {
        return hash('sha256', $this->getApiBaseUrl($storeId) . "\n" . $this->getApiKey($storeId));
    }

    /**
     * How the DEFAULT-scope key arrived: VIA_CONNECT, VIA_KEY, or '' when no key
     * is saved. VIA_CONNECT only while the saved key is still the one Connect
     * saved (its SHA-256 matches the record); a key pasted afterwards, or saved
     * before Connect existed, reads as VIA_KEY.
     *
     * @return string
     */
    public function getConnectedVia(): string
    {
        $key = $this->getDefaultApiKey();
        if ($key === '') {
            return '';
        }
        $default = ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        $via = (string) $this->scopeConfig->getValue(self::XML_PATH_CONNECTED_VIA, $default);
        $recorded = (string) $this->scopeConfig->getValue(self::XML_PATH_CONNECTED_KEY_SHA256, $default);

        return $via === self::VIA_CONNECT && $recorded !== '' && hash_equals($recorded, hash('sha256', $key))
            ? self::VIA_CONNECT
            : self::VIA_KEY;
    }

    /**
     * Unix time of the last successful Connect, or 0.
     *
     * @return int
     */
    public function getConnectedAt(): int
    {
        return (int) $this->scopeConfig->getValue(
            self::XML_PATH_CONNECTED_AT,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
    }

    /**
     * The DEFAULT-scope API key, decrypted: the one Connect writes and
     * Disconnect clears. A website-scope key, where set, overrides it on that
     * website's storefront (README, Known limitations).
     *
     * @return string
     */
    public function getDefaultApiKey(): string
    {
        $stored = (string) $this->scopeConfig->getValue(
            self::XML_PATH_API_KEY,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
        if ($stored === '') {
            return '';
        }
        $decrypted = trim((string) $this->encryptor->decrypt($stored));

        return $decrypted !== '' ? $decrypted : trim($stored);
    }

    /**
     * Whether the module is enabled AND has an API key, i.e. can actually call TackQuote.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isConfigured(?int $storeId = null): bool
    {
        return $this->isEnabled($storeId) && $this->getApiKey($storeId) !== '';
    }

    /**
     * Whether the single-product "Request a Quote" button renders on product pages.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isButtonEnabled(?int $storeId = null): bool
    {
        // Lane n10 G5: a key TackQuote refused hides the button until Test connection passes.
        return $this->isConfigured($storeId) && !$this->isKeyRevoked($storeId) && (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_SHOW_BUTTON,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Label for the single-product "Request a Quote" button.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getButtonLabel(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_BUTTON_LABEL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        // The default is translated into the store's locale (i18n/*.csv); a merchant's own label is not.
        return $value !== '' ? $value : (string) __('Request a Quote');
    }

    /**
     * Whether shoppers can collect several products into a quote list.
     *
     * Gated on isConfigured() for the same reason as the single-product button: without
     * an API key nothing can be submitted, so offering the control would only produce a
     * dead end.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isAddToQuoteEnabled(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && !$this->isKeyRevoked($storeId) && (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_SHOW_ADD_TO_QUOTE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Label for the "Add to Quote" control.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getAddToQuoteLabel(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_ADD_TO_QUOTE_LABEL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value !== '' ? $value : (string) __('Add to Quote');
    }

    /**
     * Whether the "Add to Quote" control also appears on category and search listings.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isListingButtonEnabled(?int $storeId = null): bool
    {
        return $this->isAddToQuoteEnabled($storeId) && (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_SHOW_ON_LISTING,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The merchant's quote-only switch, as stored.
     *
     * Raw on purpose: this is only half the question. Whether the mode applies to the
     * visitor in front of you is QuoteOnlyMode::isActive(), which also refuses to enforce
     * on a store that has no API key. Calling this directly to decide whether to refuse a
     * request would skip that guard.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isQuoteOnlyEnabled(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_QUOTE_ONLY_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Who quote-only mode applies to: one of the QuoteOnlyRules::SCOPE_* constants.
     *
     * Normalised on read as well as on write. An unrecognised value becomes SCOPE_ALL
     * rather than throwing or matching nobody — see QuoteOnlyRules::normaliseScope().
     *
     * @param int|null $storeId
     * @return string
     */
    public function getQuoteOnlyScope(?int $storeId = null): string
    {
        return QuoteOnlyRules::normaliseScope(
            $this->scopeConfig->getValue(
                self::XML_PATH_QUOTE_ONLY_SCOPE,
                ScopeInterface::SCOPE_STORE,
                $storeId
            )
        );
    }

    /**
     * The selected customer groups, for the "selected groups" scope.
     *
     * Returned RAW (Magento stores a multiselect as "0,1,3"); QuoteOnlyRules::normaliseGroups()
     * turns it into int[]. Kept raw here so the admin validator and the storefront share one
     * parser rather than two that can disagree about whether "0" counts.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getQuoteOnlyCustomerGroups(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_QUOTE_ONLY_GROUPS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The merchant's "Price on request" switch, as stored. Off by default (etc/config.xml).
     *
     * Raw on purpose, like isQuoteOnlyEnabled(): whether prices are actually hidden for the
     * visitor in front of you is QuoteOnlyMode::shouldHidePrices(), which also requires the
     * store-wide mode to apply to them.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isQuoteOnlyHidePrices(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_QUOTE_ONLY_HIDE_PRICES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The merchant's B2B display switch for one feature, as stored.
     *
     * Raw on purpose, for the admin dashboard, which reports what the merchant switched
     * on even while the module cannot act on it yet. Whether the storefront shows the
     * feature is isB2bFeatureEnabled(), which also requires a working connection. An
     * unknown feature name is OFF rather than an exception: a typo must not switch on a
     * display nobody configured.
     *
     * @param string $feature One of the B2B_* constants.
     * @param int|null $storeId
     * @return bool
     */
    public function isB2bSwitchOn(string $feature, ?int $storeId = null): bool
    {
        if (!in_array($feature, self::B2B_FEATURES, true)) {
            return false;
        }

        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_B2B_PREFIX . $feature,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Whether the storefront shows a B2B display feature.
     *
     * Requires isConfigured() for the same reason as every other storefront control: with
     * no API key nothing can be asked, so the display would only ever be empty.
     *
     * @param string $feature One of the B2B_* constants.
     * @param int|null $storeId
     * @return bool
     */
    public function isB2bFeatureEnabled(string $feature, ?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && $this->isB2bSwitchOn($feature, $storeId);
    }

    /**
     * The B2B display features the storefront shows, in B2B_FEATURES order.
     *
     * @param int|null $storeId
     * @return string[]
     */
    public function getEnabledB2bFeatures(?int $storeId = null): array
    {
        if (!$this->isConfigured($storeId)) {
            return [];
        }

        return array_values(array_filter(
            self::B2B_FEATURES,
            function (string $feature) use ($storeId): bool {
                return $this->isB2bSwitchOn($feature, $storeId);
            }
        ));
    }

    /**
     * Customer groups allowed to see B2B data.
     *
     * Customer groups allowed to see B2B data, raw ("1,3"); '' means every signed-in
     * customer. Parsed by QuoteOnlyRules::normaliseGroups(), the module's one group parser.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getB2bCustomerGroups(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_B2B_GROUPS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Label for the button that submits the whole quote list.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getCheckoutButtonLabel(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_CHECKOUT_LABEL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value !== '' ? $value : (string) __('Request quote for these items');
    }

    /**
     * Whether the "Wholesale account" tab shows in My Account.
     *
     * Whether the "Wholesale account" tab shows in My Account. Requires isConfigured():
     * with no API key the form could not even be read.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isWholesaleTabEnabled(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_FORMS_WHOLESALE_TAB,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The TackQuote wholesale form slug, or '' for the seller's default form.
     *
     * Only the characters a TackQuote slug may hold survive, so the value is safe in a URL
     * path segment.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getWholesaleFormSlug(?int $storeId = null): string
    {
        $value = strtolower(trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_FORMS_WHOLESALE_SLUG,
            ScopeInterface::SCOPE_STORE,
            $storeId
        )));

        return preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $value) === 1 ? $value : '';
    }

    /**
     * Whether the "Net terms" tab shows in My Account.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isNetTermsTabEnabled(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_FORMS_NET_TERMS_TAB,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Whether the "My Quotes" tab is shown in My Account (needs a TackQuote API key too).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isMyQuotesTabEnabled(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_FORMS_MY_QUOTES_TAB,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Whether "Pay on net terms" asks for an optional PO number.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isNetTermsPoNumberEnabled(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_NET_TERMS_PO_NUMBER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * This Magento install's own id (a UUID), or '' when the setup patch has not run.
     *
     * TackQuote namespaces a Magento customer id by it (`magento_customer` +
     * `<install id>:<customer id>`), so customer 7 here is never customer 7 of another
     * install on the same TackQuote workspace. '' means no customer id is ever sent:
     * account features then fail closed rather than guess.
     *
     * @return string
     */
    public function getInstallId(): string
    {
        $value = strtolower(trim((string) $this->scopeConfig->getValue(self::XML_PATH_INSTALL_ID)));

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1
            ? $value
            : '';
    }

    /**
     * The merchant's "Charge account prices in the cart" switch, as stored (raw, for the
     * admin dashboard). Whether the cart actually charges them is
     * Model\Enforce\PriceEnforcementSwitch::isOn(), which also requires a working
     * connection and a net-price catalog.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnforcePricesSwitchOn(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENFORCE_PRICES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The price-enforcement switch AND a working connection.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnforcePricesEnabled(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && $this->isEnforcePricesSwitchOn($storeId);
    }

    /**
     * The merchant's "Enforce order limits" switch, as stored (raw, for the admin dashboard).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnforceOrderLimitsSwitchOn(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENFORCE_ORDER_LIMITS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The order-limit switch AND a working connection.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnforceOrderLimitsEnabled(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && $this->isEnforceOrderLimitsSwitchOn($storeId);
    }

    /**
     * Whether catalog prices are entered INCLUDING tax (Magento's tax setting, not ours).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function catalogPricesIncludeTax(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_PRICE_INCLUDES_TAX,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The merchant's "Open accepted quotes in the checkout" switch, as stored.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isQuoteCheckoutEnabled(?int $storeId = null): bool
    {
        return (bool) $this->scopeConfig->isSetFlag(
            self::XML_PATH_QUOTE_CHECKOUT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Whether accepted-quote checkout is active.
     *
     * The quote-checkout switch AND a working connection: whether the landing route serves
     * and whether the ping advertises it (Model\QuoteCheckout\LandingUrl).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isQuoteCheckoutActive(?int $storeId = null): bool
    {
        return $this->isConfigured($storeId) && $this->isQuoteCheckoutEnabled($storeId);
    }
}
