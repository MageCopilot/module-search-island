<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Test\Unit\CustomerData;

use MageCopilot\SearchIsland\CustomerData\SearchIslandData;
use MageCopilot\SearchIsland\Service\TypesenseScopedKeyGenerator;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SearchIslandDataTest extends TestCase
{
    /** @var CustomerSession&MockObject */
    private MockObject $customerSessionMock;

    /** @var StoreManagerInterface&MockObject */
    private MockObject $storeManagerMock;

    /** @var StoreInterface&MockObject */
    private MockObject $storeMock;

    /** @var ScopeConfigInterface&MockObject */
    private MockObject $scopeConfigMock;

    /** @var EncryptorInterface&MockObject */
    private MockObject $encryptorMock;

    /**
     * @var TypesenseScopedKeyGenerator
     */
    private TypesenseScopedKeyGenerator $keyGenerator;

    /**
     * @var SearchIslandData
     */
    private SearchIslandData $sectionData;

    private const SAMPLE_PARENT_KEY = 'mcp_master_search_parent_secret_key_777';

    protected function setUp(): void
    {
        $this->customerSessionMock = $this->createMock(CustomerSession::class);
        $this->storeManagerMock = $this->createMock(StoreManagerInterface::class);
        $this->storeMock = $this->createMock(StoreInterface::class);
        $this->scopeConfigMock = $this->createMock(ScopeConfigInterface::class);
        $this->encryptorMock = $this->createMock(EncryptorInterface::class);
        $this->keyGenerator = new TypesenseScopedKeyGenerator();

        $this->storeManagerMock->method('getStore')->willReturn($this->storeMock);
        $this->storeMock->method('getId')->willReturn(1);

        $this->sectionData = new SearchIslandData(
            $this->customerSessionMock,
            $this->storeManagerMock,
            $this->scopeConfigMock,
            $this->encryptorMock,
            $this->keyGenerator
        );
    }

    public function testGetSectionDataReturnsEmptyWhenDisabled(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(false);

        $result = $this->sectionData->getSectionData();
        $this->assertSame(0, $result['customer_group_id']);
        $this->assertSame('', $result['typesense_scoped_key']);
    }

    public function testGetSectionDataReturnsGuestWhenNotLoggedIn(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(false);
        $this->customerSessionMock->method('getCustomerGroupId')->willReturn(0);

        $result = $this->sectionData->getSectionData();
        $this->assertSame(0, $result['customer_group_id']);
        $this->assertSame('', $result['typesense_scoped_key']);
    }

    public function testGetSectionDataGeneratesB2BScopedKeyWhenLoggedIn(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturnCallback(
            static fn(string $path): bool => $path !== 'cataloginventory/options/show_out_of_stock'
        );
        $this->customerSessionMock->method('isLoggedIn')->willReturn(true);
        $this->customerSessionMock->method('getCustomerGroupId')->willReturn(2); // Wholesale
        $this->scopeConfigMock->method('getValue')->willReturn('encrypted_parent_secret');
        $this->encryptorMock->method('decrypt')->willReturn(self::SAMPLE_PARENT_KEY);

        $result = $this->sectionData->getSectionData();
        $this->assertSame(2, $result['customer_group_id']);
        $this->assertNotEmpty($result['typesense_scoped_key']);

        $decoded = $this->keyGenerator->decodeScopedKey($result['typesense_scoped_key']);
        $this->assertSame('store_ids:=[1] && is_in_stock:=[true]', $decoded['params']['filter_by']);
        $this->assertArrayHasKey('exclude_fields', $decoded['params']);
        $this->assertSame(
            'embedding,internal_margin,cost_price,supplier_sku,group_prices,price_group_1,price_group_3',
            $decoded['params']['exclude_fields']
        );
    }

    public function testGetSectionDataEnforcesSharedCatalogAndShowOutOfStockWhenConfigured(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(true);
        $this->customerSessionMock->method('getCustomerGroupId')->willReturn(3);
        $this->scopeConfigMock->method('getValue')->willReturn('encrypted_parent_secret');
        $this->encryptorMock->method('decrypt')->willReturn(self::SAMPLE_PARENT_KEY);

        $moduleManagerStub = $this->createStub(\Magento\Framework\Module\Manager::class);
        $moduleManagerStub->method('isEnabled')->willReturnCallback(
            static fn(string $module): bool => $module === 'Magento_SharedCatalog'
        );

        $sectionData = new SearchIslandData(
            $this->customerSessionMock,
            $this->storeManagerMock,
            $this->scopeConfigMock,
            $this->encryptorMock,
            $this->keyGenerator,
            $moduleManagerStub
        );

        $result = $sectionData->getSectionData();
        $decoded = $this->keyGenerator->decodeScopedKey($result['typesense_scoped_key']);
        $this->assertSame('store_ids:=[1] && allowed_customer_groups:=[3]', $decoded['params']['filter_by']);
    }
}
