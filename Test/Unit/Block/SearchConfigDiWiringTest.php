<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Test\Unit\Block;

use MageCopilot\SearchIsland\Block\SearchConfig;
use MageCopilot\SearchIsland\CustomerData\SearchIslandData;
use Magento\Catalog\Model\Layer\Resolver as LayerResolver;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\TestCase;

class SearchConfigDiWiringTest extends TestCase
{
    public function testSearchConfigOptionalArgumentsAreExplicitlyWiredInFrontendDiXml(): void
    {
        $diPath = dirname(__DIR__, 3) . '/etc/frontend/di.xml';
        $this->assertFileExists($diPath);

        $xml = simplexml_load_file($diPath);
        $this->assertNotFalse($xml, 'etc/frontend/di.xml must be valid XML');

        $searchConfigTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', SearchConfig::class)
        );
        $this->assertNotEmpty($searchConfigTypes, 'SearchConfig <type> declaration missing in etc/frontend/di.xml');

        $arguments = [];
        foreach ($searchConfigTypes[0]->arguments->argument ?? [] as $arg) {
            $arguments[(string) $arg['name']] = trim((string) $arg);
        }

        $this->assertSame(ModuleManager::class, $arguments['moduleManager'] ?? null);
        $this->assertSame(LayerResolver::class, $arguments['layerResolver'] ?? null);

        $sectionDataTypes = $xml->xpath(
            sprintf('/config/type[@name="%s"]', SearchIslandData::class)
        );
        $this->assertNotEmpty($sectionDataTypes, 'SearchIslandData <type> declaration missing in etc/frontend/di.xml');

        $sectionArgs = [];
        foreach ($sectionDataTypes[0]->arguments->argument ?? [] as $arg) {
            $sectionArgs[(string) $arg['name']] = trim((string) $arg);
        }
        $this->assertSame(ModuleManager::class, $sectionArgs['moduleManager'] ?? null);
    }
}
