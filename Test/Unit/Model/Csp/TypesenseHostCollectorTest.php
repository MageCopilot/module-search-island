<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Test\Unit\Model\Csp;

use MageCopilot\SearchIsland\Model\Csp\TypesenseHostCollector;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TypesenseHostCollectorTest extends TestCase
{
    /** @var ScopeConfigInterface&MockObject */
    private MockObject $scopeConfigMock;

    /** @var TypesenseHostCollector */
    private TypesenseHostCollector $collector;

    protected function setUp(): void
    {
        $this->scopeConfigMock = $this->createMock(ScopeConfigInterface::class);
        $this->collector = new TypesenseHostCollector($this->scopeConfigMock);
    }

    public function testCollectReturnsDefaultPoliciesWhenDisabled(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(false);

        $existing = [new FetchPolicy('default-src', false, [], [], true)];
        $result = $this->collector->collect($existing);

        $this->assertSame($existing, $result);
    }

    public function testCollectAppendsTypesenseOriginToConnectSrc(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->scopeConfigMock->method('getValue')->willReturn('https://Search.Example.com:8108/path/');

        $result = $this->collector->collect([]);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(FetchPolicy::class, $result[0]);
        $this->assertSame('connect-src', $result[0]->getId());
        $this->assertSame(['https://search.example.com:8108'], $result[0]->getHostSources());
    }

    public function testCollectIgnoresInvalidHostSchemes(): void
    {
        $this->scopeConfigMock->method('isSetFlag')->willReturn(true);
        $this->scopeConfigMock->method('getValue')->willReturn('javascript:alert(1)');

        $result = $this->collector->collect([]);

        $this->assertSame([], $result);
    }
}
