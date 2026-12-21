<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Console\Command;

use GuzzleHttp\Client;
use MageCopilot\SearchIsland\Model\Csp\TypesenseHostCollector;
use MageCopilot\SearchIsland\Service\TypesenseScopedKeyGenerator;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI diagnostic tool verifying SearchIsland configuration, Typesense connectivity,
 * cryptographic scoped keys, schema readiness, and CSP policy alignment.
 */
class DoctorCommand extends Command
{
    private const OPTION_STORE = 'store';
    private const OPTION_JSON = 'json';

    private const XML_PATH_ENABLED = 'magecopilot_search_island/general/enabled';
    private const XML_PATH_CATEGORY_PLP = 'magecopilot_search_island/general/enable_category_plp';
    private const XML_PATH_HOST = 'magecopilot_search_island/general/typesense_host';
    private const XML_PATH_PARENT_KEY = 'magecopilot_search_island/general/typesense_parent_search_key';
    private const XML_PATH_PUBLIC_KEY = 'magecopilot_search_island/general/public_search_key';
    private const XML_PATH_COLLECTION = 'magecopilot_search_island/general/collection_name';
    private const XML_PATH_EDGESYNC_HOST = 'magecopilot_edgesync/general/typesense_host';

    private const REQUIRED_SCHEMA_FIELDS = [
        'category_ids',
        'visibility',
        'store_ids',
        'url_path',
    ];

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param EncryptorInterface $encryptor
     * @param TypesenseScopedKeyGenerator $keyGenerator
     * @param TypesenseHostCollector $cspCollector
     * @param Client|null $httpClient
     * @param string|null $name
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly EncryptorInterface $encryptor,
        private readonly TypesenseScopedKeyGenerator $keyGenerator,
        private readonly TypesenseHostCollector $cspCollector,
        private ?Client $httpClient = null,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * Configure CLI command name, description, and options.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('magecopilot:searchisland:doctor')
            ->setDescription('Run diagnostics on SearchIsland config, Typesense health, scoped keys, schema, and CSP')
            ->addOption(
                self::OPTION_STORE,
                's',
                InputOption::VALUE_OPTIONAL,
                'Store ID or code to inspect (defaults to active store)'
            )
            ->addOption(
                self::OPTION_JSON,
                null,
                InputOption::VALUE_NONE,
                'Output machine-readable JSON diagnostics'
            );
    }

    /**
     * Execute SearchIsland diagnostic checks.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeId = $this->resolveStoreId($input->getOption(self::OPTION_STORE));
        $asJson = (bool) $input->getOption(self::OPTION_JSON);

        $enabled = $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
        $plpEnabled = $this->scopeConfig->isSetFlag(
            self::XML_PATH_CATEGORY_PLP,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $host = rtrim(
            trim((string) $this->scopeConfig->getValue(self::XML_PATH_HOST, ScopeInterface::SCOPE_STORE, $storeId)),
            '/'
        );
        $collection = trim((string) (
            $this->scopeConfig->getValue(self::XML_PATH_COLLECTION, ScopeInterface::SCOPE_STORE, $storeId) ?: 'products'
        ));
        $parentKey = $this->decryptKey(
            (string) $this->scopeConfig->getValue(self::XML_PATH_PARENT_KEY, ScopeInterface::SCOPE_STORE, $storeId)
        );
        $publicKey = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_PUBLIC_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        $effectiveKey = $parentKey !== '' ? $parentKey : $publicKey;
        $probe = $this->resolveProbeHost($host, $storeId);
        $probeHost = $probe['host'];
        $hostNote = $probe['fallbackUsed']
            ? sprintf(' (via EdgeSync host %s; browser host %s unreachable from CLI)', $probeHost, $host)
            : '';

        $checks = [
            $this->checkConfig($enabled, $plpEnabled, $host, $effectiveKey),
            $this->checkConnectivityAndLatency($probeHost, $collection, $effectiveKey, $hostNote),
            $this->checkScopedKey($storeId, $parentKey, $publicKey),
            $this->checkSchemaFields($probeHost, $collection, $effectiveKey, $storeId, $hostNote),
            $this->checkCspPolicy($host),
        ];

        $hasFailures = false;
        foreach ($checks as $check) {
            if ($check['status'] === 'FAIL') {
                $hasFailures = true;
                break;
            }
        }

        if ($asJson) {
            $output->writeln((string) json_encode([
                'status' => $hasFailures ? 'fail' : 'pass',
                'store_id' => $storeId,
                'collection' => $collection,
                'checks' => $checks,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $output->writeln(sprintf(
                'MageCopilot SearchIsland Doctor (store_id=%d, collection=%s)',
                $storeId,
                $collection
            ));
            foreach ($checks as $check) {
                $output->writeln(sprintf('[%s] %s: %s', $check['status'], $check['name'], $check['message']));
            }
        }

        return $hasFailures ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Check 1: SearchIsland admin configuration completeness.
     *
     * @param bool $enabled
     * @param bool $plpEnabled
     * @param string $host
     * @param string $effectiveKey
     * @return array{name: string, status: string, message: string}
     */
    private function checkConfig(bool $enabled, bool $plpEnabled, string $host, string $effectiveKey): array
    {
        if (!$enabled) {
            return [
                'name' => 'config',
                'status' => 'FAIL',
                'message' => 'SearchIsland is disabled (magecopilot_search_island/general/enabled = 0).',
            ];
        }

        if ($host === '' || $effectiveKey === '') {
            return [
                'name' => 'config',
                'status' => 'FAIL',
                'message' => 'Missing typesense_host or search API key.',
            ];
        }

        return [
            'name' => 'config',
            'status' => 'PASS',
            'message' => sprintf(
                'Enabled (host=%s, category_plp=%s, key_configured=true).',
                $host,
                $plpEnabled ? 'enabled' : 'disabled'
            ),
        ];
    }

    /**
     * Check 2: Typesense /health connectivity and live search latency.
     *
     * @param string $host
     * @param string $collection
     * @param string $effectiveKey
     * @param string $hostNote
     * @return array{name: string, status: string, message: string, latency_ms?: float}
     */
    private function checkConnectivityAndLatency(
        string $host,
        string $collection,
        string $effectiveKey,
        string $hostNote = ''
    ): array {
        if ($host === '') {
            return [
                'name' => 'connectivity',
                'status' => 'FAIL',
                'message' => 'Skipped: typesense_host is not configured.',
            ];
        }

        $client = $this->getHttpClient();
        try {
            $healthRes = $client->request('GET', $host . '/health', ['timeout' => 2.0, 'http_errors' => false]);
            $healthData = json_decode((string) $healthRes->getBody(), true);
            if ($healthRes->getStatusCode() !== 200 || !is_array($healthData) || empty($healthData['ok'])) {
                return [
                    'name' => 'connectivity',
                    'status' => 'FAIL',
                    'message' => sprintf(
                        'Typesense /health returned HTTP %d%s.',
                        $healthRes->getStatusCode(),
                        $hostNote
                    ),
                ];
            }

            if ($effectiveKey === '') {
                return [
                    'name' => 'connectivity',
                    'status' => 'WARN',
                    'message' => 'Typesense /health OK, but no API key available to measure search latency.'
                        . $hostNote,
                ];
            }

            $t0 = microtime(true);
            $searchUrl = sprintf(
                '%s/collections/%s/documents/search?q=*&per_page=1',
                $host,
                rawurlencode($collection)
            );
            $searchRes = $client->request('GET', $searchUrl, [
                'timeout' => 2.0,
                'http_errors' => false,
                'headers' => ['X-TYPESENSE-API-KEY' => $effectiveKey],
            ]);
            $latencyMs = round((microtime(true) - $t0) * 1000, 2);

            if ($searchRes->getStatusCode() !== 200) {
                return [
                    'name' => 'connectivity',
                    'status' => 'FAIL',
                    'message' => sprintf(
                        'Health OK, but search query returned HTTP %d (%.2f ms)%s.',
                        $searchRes->getStatusCode(),
                        $latencyMs,
                        $hostNote
                    ),
                    'latency_ms' => $latencyMs,
                ];
            }

            return [
                'name' => 'connectivity',
                'status' => $latencyMs > 50.0 ? 'WARN' : 'PASS',
                'message' => sprintf('Health OK; live search latency %.2f ms%s.', $latencyMs, $hostNote),
                'latency_ms' => $latencyMs,
            ];
        } catch (\Throwable $e) {
            return [
                'name' => 'connectivity',
                'status' => 'FAIL',
                'message' => 'HTTP error connecting to Typesense: ' . $e->getMessage() . $hostNote,
            ];
        }
    }

    /**
     * Check 3: Cryptographic scoped search key generation and decode verification.
     *
     * @param int $storeId
     * @param string $parentKey
     * @param string $publicKey
     * @return array{name: string, status: string, message: string}
     */
    private function checkScopedKey(int $storeId, string $parentKey, string $publicKey): array
    {
        if ($parentKey === '') {
            if ($publicKey !== '') {
                return [
                    'name' => 'scoped_key',
                    'status' => 'WARN',
                    'message' => 'Using static public_search_key; configure parent key for HMAC scoped isolation.',
                ];
            }

            return [
                'name' => 'scoped_key',
                'status' => 'FAIL',
                'message' => 'No parent or public search key configured.',
            ];
        }

        try {
            $scoped = $this->keyGenerator->generateScopedKey($parentKey, $storeId, 0, 604800);
            $decoded = $this->keyGenerator->decodeScopedKey($scoped);
            $filterBy = (string) ($decoded['params']['filter_by'] ?? '');
            $expiresAt = (int) ($decoded['params']['expires_at'] ?? 0);

            if (!str_contains($filterBy, sprintf('store_ids:=[%d]', $storeId)) || $expiresAt <= time()) {
                return [
                    'name' => 'scoped_key',
                    'status' => 'FAIL',
                    'message' => 'Decoded scoped key payload failed store_ids or expires_at verification.',
                ];
            }

            return [
                'name' => 'scoped_key',
                'status' => 'PASS',
                'message' => sprintf('Scoped key verified (filter_by="%s").', $filterBy),
            ];
        } catch (\Throwable $e) {
            return [
                'name' => 'scoped_key',
                'status' => 'FAIL',
                'message' => 'Scoped key verification failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Check 4: Required v1.4.0 schema fields exist on active Typesense collection.
     *
     * @param string $host
     * @param string $collection
     * @param string $effectiveKey
     * @param int $storeId
     * @param string $hostNote
     * @return array{name: string, status: string, message: string}
     */
    private function checkSchemaFields(
        string $host,
        string $collection,
        string $effectiveKey,
        int $storeId,
        string $hostNote = ''
    ): array {
        if ($host === '' || $effectiveKey === '') {
            return [
                'name' => 'schema',
                'status' => 'FAIL',
                'message' => 'Skipped: missing typesense_host or API key.',
            ];
        }

        $client = $this->getHttpClient();
        try {
            $colRes = $client->request('GET', $host . '/collections/' . rawurlencode($collection), [
                'timeout' => 2.0,
                'http_errors' => false,
                'headers' => ['X-TYPESENSE-API-KEY' => $effectiveKey],
            ]);

            if ($colRes->getStatusCode() === 200) {
                $colData = json_decode((string) $colRes->getBody(), true);
                $fields = is_array($colData['fields'] ?? null) ? $colData['fields'] : [];
                $fieldNames = array_column($fields, 'name');
                $missing = array_values(array_diff(self::REQUIRED_SCHEMA_FIELDS, $fieldNames));

                if ($missing !== []) {
                    return [
                        'name' => 'schema',
                        'status' => 'FAIL',
                        'message' => 'Missing required schema fields: ' . implode(', ', $missing) . $hostNote,
                    ];
                }

                return [
                    'name' => 'schema',
                    'status' => 'PASS',
                    'message' => 'All required fields present: '
                        . implode(', ', self::REQUIRED_SCHEMA_FIELDS)
                        . $hostNote
                        . '.',
                ];
            }

            // Search-only keys cannot read /collections/{name}; probe fields via /documents/search
            $probeUrl = sprintf(
                '%s/collections/%s/documents/search?%s',
                $host,
                rawurlencode($collection),
                http_build_query([
                    'q' => '*',
                    'per_page' => 1,
                    'query_by' => 'url_path',
                    'filter_by' => sprintf('store_ids:=[%d] && category_ids:>0 && visibility:=[1,2,3,4]', $storeId),
                ])
            );
            $probeRes = $client->request('GET', $probeUrl, [
                'timeout' => 2.0,
                'http_errors' => false,
                'headers' => ['X-TYPESENSE-API-KEY' => $effectiveKey],
            ]);

            if ($probeRes->getStatusCode() === 200) {
                return [
                    'name' => 'schema',
                    'status' => 'PASS',
                    'message' => 'Required fields verified via search probe: '
                        . implode(', ', self::REQUIRED_SCHEMA_FIELDS)
                        . $hostNote
                        . '.',
                ];
            }

            return [
                'name' => 'schema',
                'status' => 'FAIL',
                'message' => sprintf(
                    'Schema verification failed (HTTP %d): %s%s',
                    $probeRes->getStatusCode(),
                    substr((string) $probeRes->getBody(), 0, 200),
                    $hostNote
                ),
            ];
        } catch (\Throwable $e) {
            return [
                'name' => 'schema',
                'status' => 'FAIL',
                'message' => 'Schema check error: ' . $e->getMessage() . $hostNote,
            ];
        }
    }

    /**
     * Check 5: CSP connect-src policy includes the configured Typesense origin.
     *
     * @param string $host
     * @return array{name: string, status: string, message: string}
     */
    private function checkCspPolicy(string $host): array
    {
        if ($host === '' || preg_match('#^(https?://[^/?\#\s]+)#i', $host, $matches) !== 1) {
            return [
                'name' => 'csp',
                'status' => 'FAIL',
                'message' => 'Cannot extract scheme://host origin from typesense_host.',
            ];
        }

        $expectedOrigin = strtolower($matches[1]);
        $policies = $this->cspCollector->collect([]);

        foreach ($policies as $policy) {
            if ($policy instanceof FetchPolicy && $policy->getId() === 'connect-src') {
                $hostSources = array_map('strtolower', $policy->getHostSources());
                if (in_array($expectedOrigin, $hostSources, true)) {
                    return [
                        'name' => 'csp',
                        'status' => 'PASS',
                        'message' => sprintf('CSP connect-src includes origin %s.', $expectedOrigin),
                    ];
                }
            }
        }

        return [
            'name' => 'csp',
            'status' => 'FAIL',
            'message' => sprintf('CSP connect-src is missing Typesense origin %s.', $expectedOrigin),
        ];
    }

    /**
     * Resolve target store ID from CLI --store option or StoreManager default.
     *
     * @param mixed $storeOption
     * @return int
     */
    private function resolveStoreId(mixed $storeOption): int
    {
        try {
            if (is_string($storeOption) && trim($storeOption) !== '') {
                $store = $this->storeManager->getStore(trim($storeOption));
                $id = (int) $store->getId();
                return $id > 0 ? $id : 1;
            }
            $id = (int) $this->storeManager->getStore()->getId();
            return $id > 0 ? $id : 1;
        } catch (\Throwable) {
            return 1;
        }
    }

    /**
     * Decrypt stored encrypted config key with plain fallback.
     *
     * @param string $rawValue
     * @return string
     */
    private function decryptKey(string $rawValue): string
    {
        $trimmed = trim($rawValue);
        if ($trimmed === '') {
            return '';
        }

        try {
            $decrypted = trim((string) $this->encryptor->decrypt($trimmed));
            return $decrypted !== '' ? $decrypted : $trimmed;
        } catch (\Throwable) {
            return $trimmed;
        }
    }

    /**
     * Resolve Typesense endpoint reachable from PHP CLI.
     *
     * @param string $browserHost
     * @param int $storeId
     * @return array{host: string, fallbackUsed: bool}
     */
    private function resolveProbeHost(string $browserHost, int $storeId): array
    {
        if ($browserHost === '') {
            return ['host' => '', 'fallbackUsed' => false];
        }

        $edgeHost = rtrim(
            trim((string) $this->scopeConfig->getValue(
                self::XML_PATH_EDGESYNC_HOST,
                ScopeInterface::SCOPE_STORE,
                $storeId
            )),
            '/'
        );
        if ($edgeHost === '' || $edgeHost === $browserHost) {
            return ['host' => $browserHost, 'fallbackUsed' => false];
        }

        try {
            $this->getHttpClient()->request(
                'GET',
                $browserHost . '/health',
                ['timeout' => 1.5, 'http_errors' => false]
            );
            return ['host' => $browserHost, 'fallbackUsed' => false];
        } catch (\Throwable) {
            return ['host' => $edgeHost, 'fallbackUsed' => true];
        }
    }

    /**
     * Lazily create HTTP client with bounded timeout when not injected.
     *
     * @return Client
     */
    private function getHttpClient(): Client
    {
        if ($this->httpClient === null) {
            $this->httpClient = new Client(['timeout' => 2.5]);
        }

        return $this->httpClient;
    }
}
