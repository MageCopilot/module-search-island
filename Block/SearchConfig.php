<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Block;

use MageCopilot\SearchIsland\Service\TypesenseScopedKeyGenerator;
use Magento\Catalog\Model\Category as CatalogCategory;
use Magento\Catalog\Model\Layer\Resolver as LayerResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Provides secure frontend configuration for the MageCopilot Search Island micro-island.
 * Generates cryptographic scoped search keys with 7-day TTL to guarantee zero FPC/Varnish desync.
 */
class SearchConfig extends Template
{
    private const XML_PATH_ENABLED = 'magecopilot_search_island/general/enabled';
    private const XML_PATH_TYPESENSE_HOST = 'magecopilot_search_island/general/typesense_host';
    private const XML_PATH_PARENT_KEY = 'magecopilot_search_island/general/typesense_parent_search_key';
    private const XML_PATH_PUBLIC_KEY = 'magecopilot_search_island/general/public_search_key';
    private const XML_PATH_COLLECTION = 'magecopilot_search_island/general/collection_name';
    private const XML_PATH_PLACEHOLDER = 'magecopilot_search_island/general/placeholder';
    private const XML_PATH_URL_SUFFIX = 'magecopilot_search_island/general/url_suffix';
    private const XML_PATH_CATEGORY_PLP_ENABLED = 'magecopilot_search_island/general/enable_category_plp';
    private const XML_PATH_CATEGORY_PLP_PAGE_SIZE = 'magecopilot_search_island/general/category_plp_page_size';
    private const XML_PATH_CATEGORY_PLP_FACETS = 'magecopilot_search_island/general/category_plp_facets';
    private const XML_PATH_QUICK_ADD_TO_CART = 'magecopilot_search_island/general/enable_quick_add_to_cart';
    private const XML_PATH_TAX_DISPLAY_TYPE = 'tax/display/type';
    private const XML_PATH_SHOW_OUT_OF_STOCK = 'cataloginventory/options/show_out_of_stock';
    private const XML_PATH_ORIGIN_SHIELD_ENABLED = 'magecopilot/origin_shield/enabled';
    private const DEFAULT_CATEGORY_PLP_FACETS = 'brand,color,size,price,is_in_stock';

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var TypesenseScopedKeyGenerator
     */
    private TypesenseScopedKeyGenerator $keyGenerator;

    /**
     * @var EncryptorInterface
     */
    private EncryptorInterface $encryptor;

    /**
     * @var ModuleManager|null
     */
    private ?ModuleManager $moduleManager;

    /**
     * @var LayerResolver|null
     */
    private ?LayerResolver $layerResolver;

    /**
     * @param Context $context
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param TypesenseScopedKeyGenerator $keyGenerator
     * @param EncryptorInterface $encryptor
     * @param array $data
     * @param ModuleManager|null $moduleManager
     * @param LayerResolver|null $layerResolver
     * @phpstan-param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        TypesenseScopedKeyGenerator $keyGenerator,
        EncryptorInterface $encryptor,
        array $data = [],
        ?ModuleManager $moduleManager = null,
        ?LayerResolver $layerResolver = null
    ) {
        parent::__construct($context, $data);
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
        $this->keyGenerator = $keyGenerator;
        $this->encryptor = $encryptor;
        $this->moduleManager = $moduleManager;
        $this->layerResolver = $layerResolver;
    }

    /**
     * Check if the Search Island feature is enabled for the current store.
     *
     * Requires the enable flag AND valid configured Typesense host and key (parent or public).
     */
    public function isEnabled(): bool
    {
        if (!$this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE
        )) {
            return false;
        }

        $host = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_TYPESENSE_HOST,
            ScopeInterface::SCOPE_STORE
        ));

        $parentKey = $this->getDecryptedParentKey();
        $publicKey = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_PUBLIC_KEY,
            ScopeInterface::SCOPE_STORE
        ));

        return !empty($host) && (!empty($parentKey) || !empty($publicKey));
    }

    /**
     * Check whether Category PLP offload to Typesense is enabled for the current store.
     *
     * @return bool
     */
    public function isCategoryPlpEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(
            self::XML_PATH_CATEGORY_PLP_ENABLED,
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Resolve current category context strictly on catalog_category_view requests.
     *
     * @return array{id: int, name: string, urlKey: string, urlPath: string}|null
     */
    public function getCurrentCategoryContext(): ?array
    {
        if ($this->layerResolver === null) {
            return null;
        }

        $request = $this->getRequest();
        if (!$request instanceof HttpRequest || $request->getFullActionName() !== 'catalog_category_view') {
            return null;
        }

        try {
            $category = $this->layerResolver->get()->getCurrentCategory();
        } catch (\Throwable $e) {
            $this->_logger->debug(
                '[MageCopilot_SearchIsland] Unable to resolve current category context: ' . $e->getMessage()
            );
            return null;
        }

        $categoryId = (int) $category->getId();
        if ($categoryId <= 0 || $category->getDisplayMode() === CatalogCategory::DM_PAGE) {
            return null;
        }

        return [
            'id' => $categoryId,
            'name' => (string) $category->getName(),
            'urlKey' => (string) $category->getUrlKey(),
            'urlPath' => (string) ($category->getData('url_path') ?: ''),
        ];
    }

    /**
     * Retrieve secure client-side configuration array.
     *
     * @return array<string, mixed>
     */
    public function getFrontendConfig(): array
    {
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->storeManager->getStore();
        $storeId = (int) $store->getId();
        $baseUrl = rtrim((string) $store->getBaseUrl(), '/');

        // Resolve search key: Prefer cryptographic scoped key with 7-day TTL
        $searchKey = $this->resolveFrontendSearchKey($storeId);

        $rawLocale = (string) ($this->scopeConfig->getValue(
            'general/locale/code',
            ScopeInterface::SCOPE_STORE
        ) ?: 'en_US');
        $locale = str_replace('_', '-', $rawLocale);

        $taxDisplayType = (int) $this->scopeConfig->getValue(
            self::XML_PATH_TAX_DISPLAY_TYPE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $priceDisplayMode = in_array($taxDisplayType, [2, 3], true) ? 'incl' : 'excl';

        $frontendConfig = [
            'enabled' => $this->isEnabled(),
            'storeId' => $storeId,
            'typesenseHost' => trim((string) $this->scopeConfig->getValue(
                self::XML_PATH_TYPESENSE_HOST,
                ScopeInterface::SCOPE_STORE
            )),
            'typesenseKey' => $searchKey,
            'collection' => (string) ($this->scopeConfig->getValue(
                self::XML_PATH_COLLECTION,
                ScopeInterface::SCOPE_STORE
            ) ?: 'products'),
            'placeholder' => (string) ($this->scopeConfig->getValue(
                self::XML_PATH_PLACEHOLDER,
                ScopeInterface::SCOPE_STORE
            ) ?: 'Search by product name, SKU, or category...'),
            'urlSuffix' => (string) ($this->scopeConfig->getValue(
                self::XML_PATH_URL_SUFFIX,
                ScopeInterface::SCOPE_STORE
            ) ?: '.html'),
            'baseUrl' => $baseUrl,
            'srpUrl' => $baseUrl . '/catalogsearch/result',
            'footerLinkUrl' => $baseUrl . '/catalogsearch/result',
            'suggestedTerms' => [],
            'telemetryEndpoint' => $this->isDirectOriginTelemetryAllowed()
                ? $baseUrl . '/magecopilot/search/telemetry'
                : '',
            'currency' => (string) $store->getCurrentCurrencyCode(),
            'locale' => $locale,
            'priceDisplayMode' => $priceDisplayMode,
            'enableQuickAddToCart' => $this->scopeConfig->isSetFlag(
                self::XML_PATH_QUICK_ADD_TO_CART,
                ScopeInterface::SCOPE_STORE,
                $storeId
            ),
        ];

        if ($this->isCategoryPlpEnabled()) {
            $categoryContext = $this->getCurrentCategoryContext();
            if ($categoryContext !== null) {
                $rawPageSize = (int) $this->scopeConfig->getValue(
                    self::XML_PATH_CATEGORY_PLP_PAGE_SIZE,
                    ScopeInterface::SCOPE_STORE
                );
                $pageSize = $rawPageSize > 0 ? max(1, min(96, $rawPageSize)) : 24;

                $rawFacets = (string) ($this->scopeConfig->getValue(
                    self::XML_PATH_CATEGORY_PLP_FACETS,
                    ScopeInterface::SCOPE_STORE
                ) ?: self::DEFAULT_CATEGORY_PLP_FACETS);
                $parsedFacets = array_values(array_unique(array_filter(
                    array_map('trim', explode(',', $rawFacets)),
                    static fn(string $facet): bool => $facet !== ''
                )));
                if ($parsedFacets === []) {
                    $parsedFacets = explode(',', self::DEFAULT_CATEGORY_PLP_FACETS);
                }

                $frontendConfig['categoryPlp'] = [
                    'enabled' => true,
                    'categoryId' => $categoryContext['id'],
                    'categoryName' => $categoryContext['name'],
                    'urlKey' => $categoryContext['urlKey'],
                    'urlPath' => $categoryContext['urlPath'],
                    'pageSize' => $pageSize,
                    'facets' => $parsedFacets,
                ];
            }
        }

        return $frontendConfig;
    }

    /**
     * Check whether the global Search Island block is present in the layout.
     *
     * Prevents SRP template from duplicating config JSON, CSS, and JS tags.
     */
    public function hasGlobalAssetsBlock(): bool
    {
        try {
            $layout = $this->getLayout();
            return (bool) $layout->getBlock('magecopilot.search.island');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Return JSON string of frontend configuration.
     */
    public function getFrontendConfigJson(): string
    {
        return (string) json_encode(
            $this->getFrontendConfig(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Resolve frontend search key.
     * When parent key is available, generates an HMAC-SHA256 scoped key for guest (customerGroupId = 0)
     * with a 7-day TTL aligned to midnight boundary.
     *
     * @param int $storeId
     * @return string
     */
    private function resolveFrontendSearchKey(int $storeId): string
    {
        $parentKey = $this->getDecryptedParentKey();
        if (!empty($parentKey) && strlen($parentKey) >= 4) {
            $enforceSharedCatalog = $this->moduleManager !== null
                && $this->moduleManager->isEnabled('Magento_SharedCatalog');
            $showOutOfStock = $this->scopeConfig->isSetFlag(
                self::XML_PATH_SHOW_OUT_OF_STOCK,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );

            return $this->keyGenerator->generateScopedKey(
                $parentKey,
                $storeId,
                0, // Guest scope for public cached block
                604800, // 7 days TTL to outlive Varnish FPC
                $enforceSharedCatalog,
                $showOutOfStock
            );
        }

        // Fallback to legacy static public search key
        return trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_PUBLIC_KEY,
            ScopeInterface::SCOPE_STORE
        ));
    }

    /**
     * Direct browser telemetry on the Magento origin requires Origin Shield to be explicitly disabled.
     *
     * @return bool
     */
    private function isDirectOriginTelemetryAllowed(): bool
    {
        if (!$this->moduleManager || !$this->moduleManager->isEnabled('MageCopilot_Core')) {
            return false;
        }

        $shieldEnabled = $this->scopeConfig->getValue(
            self::XML_PATH_ORIGIN_SHIELD_ENABLED,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );

        return $shieldEnabled !== null && (string) $shieldEnabled === '0';
    }

    /**
     * Retrieve decrypted Typesense parent search key from configuration.
     *
     * @return string
     */
    private function getDecryptedParentKey(): string
    {
        $encrypted = (string) $this->scopeConfig->getValue(
            self::XML_PATH_PARENT_KEY,
            ScopeInterface::SCOPE_STORE
        );

        if (empty($encrypted)) {
            return '';
        }

        try {
            $decrypted = $this->encryptor->decrypt($encrypted);
            return trim((string) $decrypted);
        } catch (\Throwable) {
            return '';
        }
    }
}
