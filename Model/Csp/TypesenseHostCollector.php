<?php
declare(strict_types=1);

namespace MageCopilot\SearchIsland\Model\Csp;

use Magento\Csp\Api\Data\PolicyInterface;
use Magento\Csp\Api\PolicyCollectorInterface;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Dynamically whitelists the configured Typesense origin in CSP connect-src
 * so strict production CSP storefronts never block direct browser search queries.
 */
class TypesenseHostCollector implements PolicyCollectorInterface
{
    private const XML_PATH_ENABLED = 'magecopilot_search_island/general/enabled';
    private const XML_PATH_TYPESENSE_HOST = 'magecopilot_search_island/general/typesense_host';

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Collect CSP policies with dynamic Typesense host origin for connect-src.
     *
     * @param PolicyInterface[] $defaultPolicies
     * @return PolicyInterface[]
     */
    public function collect(array $defaultPolicies = []): array
    {
        if (!$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE)) {
            return $defaultPolicies;
        }

        $rawHost = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_TYPESENSE_HOST,
            ScopeInterface::SCOPE_STORE
        ));

        if ($rawHost === '') {
            return $defaultPolicies;
        }

        $origin = $this->extractOrigin($rawHost);
        if ($origin === null) {
            return $defaultPolicies;
        }

        $policies = $defaultPolicies;
        $policies[] = new FetchPolicy(
            'connect-src',
            false,
            [$origin],
            [],
            false,
            false,
            false,
            [],
            [],
            false,
            false
        );

        return $policies;
    }

    /**
     * Extract scheme://host[:port] origin from configured Typesense URL.
     *
     * @param string $rawHost
     * @return string|null
     */
    private function extractOrigin(string $rawHost): ?string
    {
        if (preg_match('#^(https?://[^/?\#\s]+)#i', $rawHost, $matches) !== 1) {
            return null;
        }

        return strtolower($matches[1]);
    }
}
