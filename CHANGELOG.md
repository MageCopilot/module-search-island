# Changelog

All notable changes to `magecopilot/module-search-island` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.3.2] - 2026-12-29

### Added
- **GitHub Actions CI Workflow (`.github/workflows/ci.yml`, `README.md`)**: Added continuous integration using `graycoreio/github-actions-magento2` for `composer validate --strict`, Magento Coding Standard (zero errors and zero warnings), PHPUnit unit tests, `setup:di:compile`, and PHPStan Level 7 with `bitexpert/phpstan-magento` against Magento 2.4.7-p4 (PHP 8.2) and 2.4.8-p3 (PHP 8.3).

### Fixed
- **Magento2 Coding Standard Hygiene (`Block\Adminhtml\System\Config\Notice`, `Block\SearchConfig`, `notice.phtml`, `SearchConfigTest`)**: Cleaned up docblocks, template line lengths, and PHPCS compliance across unit tests and Admin blocks so the module passes PHPCS with zero warnings.

## [1.3.1] - 2026-12-22

### Fixed
- **Global DI Registration for CSP Collector (`etc/di.xml`)**: Moved `Magento\Csp\Model\CompositePolicyCollector` configuration from `etc/frontend/di.xml` to global `etc/di.xml` so `setup:di:compile` preserves built-in `Magento_Csp` collectors (`script-src` with `unsafe-eval`) instead of overriding them in compiled frontend metadata, preventing Hyva 1.4/1.5+ from falling back to `alpine3-csp.min.js`.
- **Search Modal Input Focus Outline Reset (`view/frontend/web/css/magecopilot-search.css`)**: Increased selector specificity on `.mc-search-island .mc-search-input` and `.mc-search-island .mc-srp-input` across `:focus`, `:focus-visible`, and `:active` to neutralize Hyva Tailwind v4 `@layer base` form border-radius and focus ring styles.

## [1.3.0] - 2026-12-21

### Added
- **CLI Diagnostics Command (`Console\Command\DoctorCommand`)**: Added `bin/magento magecopilot:searchisland:doctor` (supporting `--store` and `--json`) wired into `etc/di.xml` to verify Admin configuration, Typesense `/health` and search latency (falling back cleanly to `magecopilot_edgesync/general/typesense_host` when the browser host is loopback/unreachable from PHP CLI inside Docker), cryptographic scoped key generation/decoding, required `v1.4.0` schema fields, and dynamic CSP `connect-src` alignment.
- **Quick Add-to-Cart & Dynamic Facets (`SearchIsland v1.3.0`)**: Added opt-in Admin configuration `magecopilot_search_island/general/enable_quick_add_to_cart` (`No` default), clickable configurable color swatches (`up to 5 + +N` updating image and variant price), AJAX Quick Add-to-Cart (`POST /checkout/cart/add/product/{id}/` with `form_key` and Hyva `reload-customer-section-data` dispatch), and dynamic `attr_*` EAV facet sidebar rendering and URL state synchronization in `SearchIslandPLP`.
- **Command Palette Multi-Search (`products` + `categories`)**: Updated the Search Island modal to issue a single `POST /multi_search` call querying both `products` (`visibility:=[3,4]`) and `categories` (`store_id` + `is_active:=true`) with silent 404 degradation when the `categories` collection is not yet populated.
- **Tax Display Mode, Shared Catalog & OOS Scoped Key Support (`Block\SearchConfig`, `CustomerData\SearchIslandData`, `Service\TypesenseScopedKeyGenerator`)**: Exposed `priceDisplayMode` (`excl` / `incl` from `tax/display/type`), added optional `enforceSharedCatalog` filtering (`allowed_customer_groups:=[...]`) when `Magento_SharedCatalog` is enabled, and honored `cataloginventory/options/show_out_of_stock` inside scoped search keys.
- **Unit & DI Wiring Coverage**: Added `DoctorCommandTest` and expanded `SearchConfigTest`, `SearchConfigDiWiringTest`, `SearchIslandDataTest`, and `TypesenseScopedKeyGeneratorTest`.

### Fixed
- **Canonical URL Suffix & Legacy Index Fallback**: Preferred `url_path` from `url_rewrite` (only appending `urlSuffix` when `url_path === url_key`) and added automatic retry (`fetchTypesenseWithFallback`) when querying legacy collections missing `visibility` or `cat_pos_*` fields.
- **Origin-Shielded Search Telemetry (`Block\SearchConfig`)**: Suppressed direct browser `telemetryEndpoint` emission when `MageCopilot_Core` Origin Shield is active (only emitting direct origin telemetry when `magecopilot/origin_shield/enabled = 0`), eliminating guest HTTP 403 console errors in Hyva/Luma.

## [1.2.0] - 2026-12-19

### Added
- **Category PLP Offload (`catalog_category_view`)**: Added opt-in admin configuration (`enable_category_plp`, `category_plp_page_size`, `category_plp_facets`), `catalog_category_view.xml` layout handle, and CSP-safe `plp.phtml` template to offload category product grids and layered facet filtering directly to Typesense via Preact (`#magecopilot-plp-root`).
- **Layer 7 Defense Playbook**: Added `docs/HYVA-LAYER7-CATEGORY-OFFLOAD.md` inside the Composer package with ready-to-use Cloudflare Custom Cache Key rules, Varnish 6/7 VCL normalization, SEO canonical preservation guidance, and circuit breaker verification checklists.
- **Explicit DI Wiring & Tests**: Wired `ModuleManager` and `LayerResolver` for `Block\SearchConfig` in `etc/frontend/di.xml` and added `SearchConfigDiWiringTest` alongside `SearchConfigTest` category context and `DM_PAGE` exclusion tests.

### Changed
- **Preact Search Island Bundle**: Updated compiled `magecopilot-search.iife.js` and `magecopilot-search.css` with shared `SearchIslandPLP` category listing components, compact sliding-window pagination, Hyvä `1.2-1.5+` descendant grid selectors, and `2500ms` circuit breaker native grid fallback.
- **Documentation**: Updated `README.md` to document Category PLP Offload settings (`No (0)` default) and link to `./docs/HYVA-LAYER7-CATEGORY-OFFLOAD.md`.

## [1.1.0] - 2026-12-03

### Added
- **Hyvä 1.4+ / 1.5+ & Tailwind CSS v4 Support**: Added automatic inheritance of Hyvä `@theme` CSS variables (`--color-primary`, `--color-surface`, `--color-bg`, `--color-fg`, `--font-sans`, `--radius-lg`) mapped to `--mc-*` custom properties, plus `:where()` zero-specificity reset and defensive form element styles against `@tailwindcss/forms`.
- **Native Hyvä Header & Private Content Hydration**: Added capture-phase event delegation for `#menu-search-icon`, `button[aria-controls="search-content"]`, and `Cmd+K` / `Ctrl+K` (preventing double drawer open with Alpine.js), along with real-time `private-content-loaded` and `Alpine.store('privateContent')` B2B key hydration.
- **CSP-Safe Hyvä SRP Multi-Column Handling**: Replaced inline `<style>` in `srp.phtml` with `:has(#magecopilot-srp-root)` and `.mc-srp-offline` rules to collapse Hyvä 2-column/3-column layouts cleanly and restore native Hyvä results on circuit breaker trip.
- **Automatic Dynamic CSP `connect-src` Whitelisting**: Added `Model\Csp\TypesenseHostCollector` implementing `Magento\Csp\Api\PolicyCollectorInterface` to automatically authorize the configured `typesense_host` origin in `connect-src` for strict production CSP stores.

### Fixed
- Synced modal mouse hover (`onMouseEnter`) with keyboard `selectedIndex` so hover and arrow-key navigation never highlight two items simultaneously.
- Eliminated duplicate `#magecopilot-search-config`, CSS, and JS tags on `/catalogsearch/result` when `default.xml` global assets block is already present.
- Normalized Magento underscore locales (e.g. `de_DE`, `en_US`) to BCP-47 (`de-DE`, `en-US`) for `Intl.NumberFormat` currency formatting.
- Removed headless-storefront-only fallback requests (`/api/search/key`, `/images/placeholder-product.svg`, `/catalog`) and guarded telemetry beacon emission to active `MageCopilot_Core` installations.
- Standardized Search Island CSS sizing to `px` so modal and SRP proportions match identically on Luma (`62.5%` root font-size) and Hyvä (`100%` root font-size).

## [1.0.2] - 2026-11-17

### Added
- **Admin Endpoint Mode Detection**: Added automatic endpoint classification in `Block\Adminhtml\System\Config\Notice` (`notice.phtml`) to indicate whether the active Typesense host targets Managed Memory Grid Cloud, Local Self-Hosted Docker, or a Custom Remote Node while confirming unrestricted OSL-3.0 self-hosted operation.
- **Unit Tests**: Added `Test/Unit/Block/Adminhtml/System/Config/NoticeTest.php` covering endpoint mode classification.

### Changed
- **Frontend Bundle**: Refreshed the compiled Preact search modal bundle (`view/frontend/web/js/magecopilot-search.iife.js`).
- **License & Metadata**: Updated `LICENSE.txt` and changelog formatting.

## [1.0.1] - 2026-11-09

### Added
- Circuit breaker with graceful fallback to native Magento search when Typesense connection latency exceeds 2500ms.
- Granular administrative ACL permission resource (`MageCopilot_SearchIsland::config`).
- Exclusion of competitor customer group prices in client-side scoped search key generation.

### Changed
- Replaced destructive layout block removal with scoped CSS fallback in search result page template.
- Updated Preact IIFE search island bundle.
- Enforced strict Composer semver constraints.

## [1.0.0] - 2026-10-31

### Added
- Initial enterprise release of MageCopilot SearchIsland.
- Preact-based micro-island for instant search results and faceted filtering.
- Scoped search key generation with HMAC-SHA256 signature support.
- Native theme compatibility with Hyvä Themes and Luma.
- Customer session data section for client-side search key retrieval.

