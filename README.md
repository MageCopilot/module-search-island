# MageCopilot Search Island

[![License: OSL-3.0](https://img.shields.io/badge/License-OSL--3.0-blue.svg)](https://opensource.org/licenses/OSL-3.0)
[![Packagist](https://img.shields.io/packagist/v/magecopilot/module-search-island.svg)](https://packagist.org/packages/magecopilot/module-search-island)
[![CI](https://github.com/MageCopilot/module-search-island/actions/workflows/ci.yml/badge.svg)](https://github.com/MageCopilot/module-search-island/actions/workflows/ci.yml)

Fast, lightweight search island for Magento 2, Adobe Commerce, and Mage-OS storefronts running Hyvä Themes or Luma, powered by Preact and Typesense.

## Overview

MageCopilot_SearchIsland replaces the default store search input with an instant modal dialog (Command Palette / Spotlight style triggered via `Cmd+K` or search input click). Queries are resolved directly against an in-memory Typesense cluster in milliseconds.

The frontend bundle is compiled as a self-contained Preact IIFE (~19.6 KB gzipped) with scoped styles (`:where()` zero-specificity reset and CSS custom properties), preventing CSS or JavaScript conflicts with Hyvä Tailwind v3/v4, Luma LESS, or Alpine.js.

## Key Features

- Fast Search Queries: Requests hit Typesense memory directly without invoking PHP-FPM, MySQL, or Elasticsearch on keystrokes.
- Cryptographic Scoped Search Keys: Uses HMAC-SHA256 scoped keys to restrict front-end query permissions. Wholesale prices, internal margins, and embedding vectors are excluded for guest users.
- Graceful Fallback: Built-in circuit breaker detects connection timeouts or network errors. If Typesense is unreachable, queries automatically fall back to the native Magento search results page.
- Keyboard Navigation: Supports `Cmd+K` / `Ctrl+K`, forward slash (`/`), Up/Down arrow keys, and `Enter`.
- Zero Core Overwrites: Cart, quote, customer account, and checkout flows remain completely untouched.

## Compatibility

- Magento Open Source / Adobe Commerce 2.4.4+
- Mage-OS 1.0+
- Hyvä Themes (1.2+, 1.3+, 1.4+, 1.5+ with Tailwind CSS v3 & v4), Luma, Blank, or custom themes
- Typesense 27.0+ or 30.2+

## Hyvä & Tailwind CSS v4 Compatibility

Search Island ships as a standalone Preact IIFE bundle with its own encapsulated CSS (`magecopilot-search.css`), so it does not require `tailwind.config.js` merging, `@source` directives, or `npx hyva-sources` rebuilds when upgrading to Hyvä 1.4+ / Tailwind CSS v4.

- **Automatic `@theme` Token Inheritance**: In Hyvä 1.4+ / 1.5+ Tailwind v4 themes, `.mc-search-island` automatically inherits `--color-primary`, `--color-on-primary`, `--color-surface`, `--color-bg`, `--color-fg`, `--color-fg-secondary`, `--font-sans`, and `--radius-lg` with clean fallback defaults for Hyvä v3 and Luma.
- **Easy CSS Custom Property Overrides**: Override `--mc-accent`, `--mc-bg`, `--mc-surface`, `--mc-text`, `--mc-border`, `--mc-font`, or `--mc-radius` under `.mc-search-island` to customize styling without fighting CSS specificity.
- **Native Hyvä Header & Private Content Support**: Capture-phase event delegation intercepts `#menu-search-icon` and `Cmd+K` / `Ctrl+K` cleanly without opening Hyvä's native search drawer underneath, and listens to `private-content-loaded` (and `Alpine.store('privateContent')`) for instant B2B scoped key hydration.
- **CSP-Safe SRP & Fallback**: Search Results Page hiding and Hyvä multi-column grid collapse are driven by CSS `:has(#magecopilot-srp-root)` and `.mc-srp-offline` without inline `<style>` tags.

## Installation

Install using Composer:

```bash
composer require magecopilot/module-search-island
bin/magento module:enable MageCopilot_SearchIsland
bin/magento setup:upgrade
bin/magento cache:clean
```

## Typesense Setup

You can run Typesense on the same host or a dedicated server using Docker:

```yaml
version: '3.8'
services:
  typesense:
    image: typesense/typesense:30.2
    container_name: typesense
    restart: unless-stopped
    ports:
      - "8108:8108"
    volumes:
      - typesense_data:/data
    command: '--data-dir /data --api-key=YOUR_ADMIN_API_KEY --enable-cors=true'

volumes:
  typesense_data:
```

## Admin Configuration

In the Magento Admin Panel, navigate to:
**Stores > Configuration > MageCopilot > Search Island (Hyvä / Luma)**

| Setting | Default | Description |
| :--- | :--- | :--- |
| Enable Search Island | `No` (`0`) | Opt-in: enables or disables the frontend search modal. |
| Typesense Host | `http://localhost:8108` | URL of the Typesense cluster. |
| Parent / Admin Search Key | Empty | Master search key used by Magento to generate scoped search tokens. |
| Public Search Key | Empty | Static read-only search key (used if parent key generation is disabled). |
| Collection Name | `products` | Typesense collection storing catalog documents. |
| Input Placeholder | `Search by product name, SKU, or category...` | Placeholder text inside the search modal. |
| Product URL Suffix | `.html` | Product URL suffix configured for your store. |
| Enable Category PLP Offload | `No` (`0`) | Opt-in: offload category product listings and facets to Typesense with native fallback. |
| Category PLP Page Size | `24` | Products per page on offloaded category listings (`1` to `96`). |
| Category PLP Facet Attributes | `brand,color,size,price,is_in_stock` | Comma-separated Typesense facet fields rendered in category sidebars (supports dynamic `attr_*` EAV fields). |
| Enable Quick Add to Cart | `No` (`0`) | Opt-in: render AJAX Add to Cart buttons on simple in-stock product cards in Search and Category PLP. |

The configuration panel also displays a live **Endpoint Mode** notice (`Managed Memory Grid Cloud`, `Local Self-Hosted Docker`, or `Custom Remote Node`) based on the configured Typesense Host. All features run cleanly with local or self-hosted Typesense clusters under OSL-3.0.

## Layer 7 Category Offload & Edge Caching (`v1.2.0`)

When **Enable Category PLP Offload** is enabled, `SearchIslandPLP` mounts on `catalog_category_view`, preserves SEO markup (`h1`, breadcrumbs, canonical URL, and native SSR fallback), and filters category products in `<10ms` against Typesense without PHP reloads.

To absorb Layer 7 facet query-string floods at the CDN/Varnish layer (`~100%` cache HIT ratio), apply the edge caching rules documented in [`docs/HYVA-LAYER7-CATEGORY-OFFLOAD.md`](./docs/HYVA-LAYER7-CATEGORY-OFFLOAD.md):
- **Cloudflare Enterprise:** Cache Rule with **Custom Cache Key (Ignore Query String)** excluding checkout, customer, API, and admin routes.
- **Varnish 6/7 (Non-Enterprise / Origin):** `vcl_recv` + `vcl_hash` (`return (lookup);`) + `vcl_backend_fetch` normalization preserving browser `window.location.search`.

## JavaScript Events and API

You can open or close the modal programmatically:

```javascript
// Open the modal
window.MageCopilotSearch.open();

// Close the modal
window.MageCopilotSearch.close();

// Or dispatch custom DOM events
window.dispatchEvent(new CustomEvent('magecopilot:search:open'));
window.dispatchEvent(new CustomEvent('magecopilot:search:close'));
```

## Testing

Run unit tests via PHPUnit:

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/MageCopilot/SearchIsland/Test/Unit
```

Run static analysis:

```bash
vendor/bin/phpstan analyse --level 1 app/code/MageCopilot/SearchIsland
vendor/bin/phpcs --standard=Magento2 app/code/MageCopilot/SearchIsland
```

## CLI Diagnostics (`v1.3.0`)

Verify configuration, Typesense health and search latency, HMAC scoped key generation, required schema fields, and CSP alignment in a single command:

```bash
bin/magento magecopilot:searchisland:doctor
bin/magento magecopilot:searchisland:doctor --store=default --json
```

## License

Open Software License v3.0 (OSL-3.0).
