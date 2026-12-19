<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Test\Unit\Block;

use MageCopilot\SearchIsland\Block\SearchConfig;
use MageCopilot\SearchIsland\Service\TypesenseScopedKeyGenerator;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Layer;
use Magento\Catalog\Model\Layer\Resolver as LayerResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class SearchConfigTest extends TestCase
{
    private Context&Stub $contextMock;
    private ScopeConfigInterface&Stub $scopeConfigMock;
    private StoreManagerInterface&Stub $storeManagerMock;
    private Store&Stub $storeMock;
    private EncryptorInterface&Stub $encryptorMock;

    /**
     * @var TypesenseScopedKeyGenerator
     */
    private TypesenseScopedKeyGenerator $keyGenerator;

    /**
     * @var SearchConfig
     */
    private SearchConfig $block;

    private const PARENT_KEY = 'mcp_master_search_parent_secret_key_xyz';
    private const PUBLIC_KEY = 'mcp_public_search_fallback_key';

    protected function setUp(): void
    {
        $this->contextMock = $this->createStub(Context::class);
        $this->scopeConfigMock = $this->createStub(ScopeConfigInterface::class);
        $this->storeManagerMock = $this->createStub(StoreManagerInterface::class);
        $this->storeMock = $this->createStub(Store::class);
        $this->encryptorMock = $this->createStub(EncryptorInterface::class);
        $this->keyGenerator = new TypesenseScopedKeyGenerator();

        $this->storeManagerMock->method('getStore')->willReturn($this->storeMock);
        $this->storeMock->method('getId')->willReturn(1);
        $this->storeMock->method('getBaseUrl')->willReturn('https://example.com/');
        $this->storeMock->method('getCurrentCurrencyCode')->willReturn('USD');

        $this->block = new SearchConfig(
            $this->contextMock,
            $this->scopeConfigMock,
            $this->storeManagerMock,
            $this->keyGenerator,
            $this->encryptorMock
        );
    }

    public function testIsEnabledReturnsTrueWhenParentKeyConfigured(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->scopeConfigMock->method('getValue')->willReturnCallback(function ($path) {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/typesense_parent_search_key' => 'encrypted_token_123',
                default => null
            };
        });
        $this->encryptorMock->method('decrypt')->willReturnMap([
            ['encrypted_token_123', self::PARENT_KEY],
        ]);

        $this->assertTrue($this->block->isEnabled());
    }

    public function testGetFrontendConfigGeneratesScopedGuestKeyWhenParentKeyConfigured(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->scopeConfigMock->method('getValue')->willReturnCallback(function ($path) {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/typesense_parent_search_key' => 'encrypted_token_123',
                'magecopilot_search_island/general/collection_name' => 'products',
                'general/locale/code' => 'en_US',
                default => null
            };
        });
        $this->encryptorMock->method('decrypt')->willReturnMap([
            ['encrypted_token_123', self::PARENT_KEY],
        ]);

        $config = $this->block->getFrontendConfig();

        $this->assertTrue($config['enabled']);
        $this->assertSame(1, $config['storeId']);
        $this->assertSame('https://typesense.example.com', $config['typesenseHost']);
        $this->assertNotSame(self::PARENT_KEY, $config['typesenseKey']);
        $this->assertSame('en-US', $config['locale']);
        $this->assertSame('https://example.com/catalogsearch/result', $config['srpUrl']);
        $this->assertSame('https://example.com/catalogsearch/result', $config['footerLinkUrl']);
        $this->assertSame([], $config['suggestedTerms']);
        $this->assertSame('', $config['telemetryEndpoint']);

        // Decode the generated scoped key and verify it contains guest rules and 7-day TTL
        $decoded = $this->keyGenerator->decodeScopedKey($config['typesenseKey']);
        $this->assertSame('store_ids:=[1] && is_in_stock:=[true]', $decoded['params']['filter_by']);
        $expectedExclude = 'embedding,internal_margin,cost_price,supplier_sku,' .
            'group_prices,tier_prices,price_group_1,price_group_2,price_group_3';
        $this->assertSame($expectedExclude, $decoded['params']['exclude_fields']);

        $expectedMinExpires = (int) (ceil(time() / 86400) * 86400) + 604800;
        $this->assertSame($expectedMinExpires, $decoded['params']['expires_at']);
    }

    public function testGetFrontendConfigFallsBackToPublicKeyWhenParentKeyEmpty(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->scopeConfigMock->method('getValue')->willReturnCallback(function ($path) {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/typesense_parent_search_key' => '',
                'magecopilot_search_island/general/public_search_key' => self::PUBLIC_KEY,
                default => null
            };
        });

        $config = $this->block->getFrontendConfig();
        $this->assertSame(self::PUBLIC_KEY, $config['typesenseKey']);
        $this->assertArrayNotHasKey('categoryPlp', $config);
    }

    public function testIsCategoryPlpEnabledDefaultsToFalseAndRequiresMainEnableFlag(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(static function (string $path): bool {
            return match ($path) {
                'magecopilot_search_island/general/enabled' => true,
                'magecopilot_search_island/general/enable_category_plp' => false,
                default => false,
            };
        });
        $scopeConfig->method('getValue')->willReturnCallback(static function (string $path): mixed {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/public_search_key' => self::PUBLIC_KEY,
                default => null,
            };
        });

        $block = new SearchConfig(
            $this->contextMock,
            $scopeConfig,
            $this->storeManagerMock,
            $this->keyGenerator,
            $this->encryptorMock
        );

        $this->assertFalse($block->isCategoryPlpEnabled());
    }

    public function testGetCurrentCategoryContextReturnsNullOutsideCategoryViewWithoutTouchingLayer(): void
    {
        $requestStub = $this->createStub(HttpRequest::class);
        $requestStub->method('getFullActionName')->willReturn('cms_index_index');

        $contextStub = $this->createStub(Context::class);
        $contextStub->method('getRequest')->willReturn($requestStub);

        $layerResolverMock = $this->createMock(LayerResolver::class);
        $layerResolverMock->expects($this->never())->method('get');

        $block = new SearchConfig(
            $contextStub,
            $this->scopeConfigMock,
            $this->storeManagerMock,
            $this->keyGenerator,
            $this->encryptorMock,
            [],
            null,
            $layerResolverMock
        );

        $this->assertNull($block->getCurrentCategoryContext());
    }

    public function testGetFrontendConfigIncludesBoundedCategoryPlpContextWhenEnabledOnCategoryPage(): void
    {
        $requestStub = $this->createStub(HttpRequest::class);
        $requestStub->method('getFullActionName')->willReturn('catalog_category_view');

        $contextStub = $this->createStub(Context::class);
        $contextStub->method('getRequest')->willReturn($requestStub);

        $categoryStub = $this->createStub(Category::class);
        $categoryStub->method('getId')->willReturn(42);
        $categoryStub->method('getName')->willReturn('Industrial Valves');
        $categoryStub->method('getUrlKey')->willReturn('industrial-valves');
        $categoryStub->method('getData')->willReturnCallback(
            static fn(string $key = ''): mixed => $key === 'url_path' ? 'gear/industrial-valves' : null
        );

        $layerStub = $this->createStub(Layer::class);
        $layerStub->method('getCurrentCategory')->willReturn($categoryStub);

        $layerResolverStub = $this->createStub(LayerResolver::class);
        $layerResolverStub->method('get')->willReturn($layerStub);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturn(true);
        $scopeConfig->method('getValue')->willReturnCallback(static function (string $path): mixed {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/public_search_key' => self::PUBLIC_KEY,
                'magecopilot_search_island/general/category_plp_page_size' => '150',
                'magecopilot_search_island/general/category_plp_facets' => ' brand, color , brand , price ',
                'general/locale/code' => 'en_US',
                default => null,
            };
        });

        $block = new SearchConfig(
            $contextStub,
            $scopeConfig,
            $this->storeManagerMock,
            $this->keyGenerator,
            $this->encryptorMock,
            [],
            null,
            $layerResolverStub
        );

        $this->assertTrue($block->isCategoryPlpEnabled());

        $config = $block->getFrontendConfig();
        $this->assertArrayHasKey('categoryPlp', $config);
        $this->assertSame([
            'enabled' => true,
            'categoryId' => 42,
            'categoryName' => 'Industrial Valves',
            'urlKey' => 'industrial-valves',
            'urlPath' => 'gear/industrial-valves',
            'pageSize' => 96,
            'facets' => ['brand', 'color', 'price'],
        ], $config['categoryPlp']);
    }

    public function testGetCurrentCategoryContextReturnsNullForStaticBlockOnlyCategory(): void
    {
        $requestStub = $this->createStub(HttpRequest::class);
        $requestStub->method('getFullActionName')->willReturn('catalog_category_view');

        $contextStub = $this->createStub(Context::class);
        $contextStub->method('getRequest')->willReturn($requestStub);

        $categoryStub = $this->createStub(Category::class);
        $categoryStub->method('getId')->willReturn(99);
        $categoryStub->method('getDisplayMode')->willReturn(Category::DM_PAGE);

        $layerStub = $this->createStub(Layer::class);
        $layerStub->method('getCurrentCategory')->willReturn($categoryStub);

        $layerResolverStub = $this->createStub(LayerResolver::class);
        $layerResolverStub->method('get')->willReturn($layerStub);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturn(true);
        $scopeConfig->method('getValue')->willReturnCallback(static function (string $path): mixed {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/public_search_key' => self::PUBLIC_KEY,
                default => null,
            };
        });

        $block = new SearchConfig(
            $contextStub,
            $scopeConfig,
            $this->storeManagerMock,
            $this->keyGenerator,
            $this->encryptorMock,
            [],
            null,
            $layerResolverStub
        );

        $this->assertNull($block->getCurrentCategoryContext());
        $this->assertArrayNotHasKey('categoryPlp', $block->getFrontendConfig());
    }
}
