<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Test\Unit\Console\Command;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use MageCopilot\SearchIsland\Console\Command\DoctorCommand;
use MageCopilot\SearchIsland\Model\Csp\TypesenseHostCollector;
use MageCopilot\SearchIsland\Service\TypesenseScopedKeyGenerator;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class DoctorCommandTest extends TestCase
{
    private const PARENT_KEY = 'mcp_doctor_parent_search_key_12345';

    public function testExecutePassesAllFiveChecksAndOutputsJson(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnMap([
            ['magecopilot_search_island/general/enabled', ScopeInterface::SCOPE_STORE, 1, true],
            ['magecopilot_search_island/general/enabled', ScopeInterface::SCOPE_STORE, null, true],
            ['magecopilot_search_island/general/enable_category_plp', ScopeInterface::SCOPE_STORE, 1, true],
        ]);
        $scopeConfig->method('getValue')->willReturnCallback(static function (string $path): mixed {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com:8108',
                'magecopilot_search_island/general/typesense_parent_search_key' => 'enc_parent_key',
                'magecopilot_search_island/general/collection_name' => 'products',
                default => '',
            };
        });

        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($storeStub);

        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturn(self::PARENT_KEY);

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willReturnCallback(static function (string $method, string $url): Response {
            if (str_ends_with($url, '/health')) {
                return new Response(200, [], (string) json_encode(['ok' => true]));
            }
            if (str_contains($url, '/documents/search')) {
                return new Response(200, [], (string) json_encode(['hits' => [], 'found' => 0]));
            }
            if (str_contains($url, '/collections/products')) {
                return new Response(200, [], (string) json_encode([
                    'name' => 'products',
                    'fields' => [
                        ['name' => 'category_ids', 'type' => 'int32[]'],
                        ['name' => 'visibility', 'type' => 'int32'],
                        ['name' => 'store_ids', 'type' => 'int32[]'],
                        ['name' => 'url_path', 'type' => 'string'],
                    ],
                ]));
            }
            return new Response(404, [], '{}');
        });

        $command = new DoctorCommand(
            $scopeConfig,
            $storeManager,
            $encryptor,
            new TypesenseScopedKeyGenerator(),
            new TypesenseHostCollector($scopeConfig),
            $httpClient
        );

        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--json' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $payload = json_decode($tester->getDisplay(), true);
        $this->assertIsArray($payload);
        $this->assertSame('pass', $payload['status']);
        $this->assertCount(5, $payload['checks']);
        foreach ($payload['checks'] as $check) {
            $this->assertSame('PASS', $check['status'], $check['name'] . ': ' . $check['message']);
        }
    }

    public function testExecuteFailsWhenRequiredSchemaFieldsAreMissing(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturn(true);
        $scopeConfig->method('getValue')->willReturnCallback(static function (string $path): mixed {
            return match ($path) {
                'magecopilot_search_island/general/typesense_host' => 'https://typesense.example.com',
                'magecopilot_search_island/general/typesense_parent_search_key' => 'enc_parent_key',
                'magecopilot_search_island/general/collection_name' => 'products',
                default => '',
            };
        });

        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($storeStub);

        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturn(self::PARENT_KEY);

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willReturnCallback(static function (string $method, string $url): Response {
            if (str_ends_with($url, '/health')) {
                return new Response(200, [], (string) json_encode(['ok' => true]));
            }
            if (str_contains($url, '/documents/search')) {
                return new Response(200, [], (string) json_encode(['hits' => [], 'found' => 0]));
            }
            return new Response(200, [], (string) json_encode([
                'name' => 'products',
                'fields' => [
                    ['name' => 'category_ids', 'type' => 'int32[]'],
                    ['name' => 'store_ids', 'type' => 'int32[]'],
                ],
            ]));
        });

        $command = new DoctorCommand(
            $scopeConfig,
            $storeManager,
            $encryptor,
            new TypesenseScopedKeyGenerator(),
            new TypesenseHostCollector($scopeConfig),
            $httpClient
        );

        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('[FAIL] schema:', $display);
        $this->assertStringContainsString('visibility, url_path', $display);
    }
}
