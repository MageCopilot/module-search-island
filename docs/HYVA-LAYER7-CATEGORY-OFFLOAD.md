# Hyvä & Luma Layer 7 Category Flood Defense Playbook (`SearchIsland v1.2.0`)

> **Target Stack:** Magento 2.4.4+ / Mage-OS 1.0+ with Hyvä Themes or Luma + `MageCopilot_SearchIsland` (`v1.2.0+`) + Typesense `27.0+` / `30.2+`  
> **Objective:** Absorb Layer 7 combinatorial facet floods (`/women.html?color=red&size=m&p=3&sort=price_asc`) at the CDN Edge or Varnish layer (~100% cache HIT ratio, 0 PHP-FPM / MariaDB hits) while preserving browser query state for `<10ms` client-side filtering and full SSR SEO for crawlers.

---

## 1. Why Edge / Varnish Cache Key Normalization Is Mandatory

Enabling `Enable Category PLP Offload` (`magecopilot_search_island/general/enable_category_plp = 1`) moves interactive faceted filtering, sorting, and pagination off Magento PHP/MySQL and into the Preact `SearchIslandPLP` micro-island against Typesense RAM.

However, without a matching **Cache Key rule** at the CDN or Varnish layer:

1. A scraper or Layer 7 bot requesting `/women.html?color=red&size=999&p=47` generates a **unique cache key** per query-string permutation.
2. Each cache miss punches straight through to Magento PHP-FPM and MySQL/MariaDB just to render the HTML shell.
3. With cache-key normalization enabled on category routes, every permutation hits the exact same cached anonymous HTML shell (`X-Cache: HIT`), while real browsers still receive the full `?color=...&size=...` URL so `SearchIslandPLP` hydrates the requested filters instantaneously.

---

## 2. Prerequisites in Magento Admin

1. Navigate to **Stores > Configuration > MageCopilot > Search Island (Hyvä / Luma)**.
2. Set **Enable Search Island** = `Yes`.
3. Set **Enable Category PLP Offload** = `Yes` (`enable_category_plp = 1`).
4. Configure **Category PLP Page Size** (default `24`) and **Category PLP Facet Attributes** (default `brand,color,size,price,is_in_stock`).
5. Ensure `MageCopilot_EdgeSync` has indexed `category_ids`, `store_ids`, `brand`, `color`, `size`, `price`, `is_in_stock`, and `created_at` into Typesense.
6. Flush Magento configuration and full-page cache (`bin/magento cache:clean config full_page`).

---

## 3. Cloudflare Cache Rule (Custom Cache Key: Ignore Query String)

### Important Architectural Note on `Custom Cache Key`
- **Custom Cache Key (Ignore Query String)** removes query parameters **only from Cloudflare's internal cache lookup key**. It does **not** strip query parameters from the visitor's browser URL or `window.location.search`, which is critical so `SearchIslandPLP` can read initial filters (`?brand=...&color=...&size=...&price=...&in_stock=...&p=...&sort=...`).
- **Plan Availability:** **Custom Cache Key** requires **Cloudflare Enterprise**. If your store runs on Cloudflare Free, Pro, or Business, keep standard Cloudflare pass-through for HTML and apply the **Varnish VCL** rules in Section 4 on your origin/load balancer so Varnish absorbs 100% of the facet explosion before PHP-FPM.

### Cloudflare Rule Configuration

Create a **Cache Rule** under **Caching > Cache Rules**:

1. **Rule Name:** `MageCopilot Category PLP Layer 7 Offload`
2. **Filter Expression (Custom filter expression):**
   ```text
   (http.request.method in {"GET" "HEAD"})
   and not starts_with(http.request.uri.path, "/checkout")
   and not starts_with(http.request.uri.path, "/customer")
   and not starts_with(http.request.uri.path, "/graphql")
   and not starts_with(http.request.uri.path, "/rest")
   and not starts_with(http.request.uri.path, "/admin")
   and not starts_with(http.request.uri.path, "/magecopilot")
   and not starts_with(http.request.uri.path, "/catalogsearch")
   and not starts_with(http.request.uri.path, "/pub/")
   and not starts_with(http.request.uri.path, "/media/")
   and not starts_with(http.request.uri.path, "/static/")
   and not http.cookie contains "X-Magento-Vary="
   and not http.cookie contains "PHPSESSID="
   and (
     http.request.uri.query contains "brand="
     or http.request.uri.query contains "color="
     or http.request.uri.query contains "size="
     or http.request.uri.query contains "price="
     or http.request.uri.query contains "in_stock="
     or http.request.uri.query contains "p="
     or http.request.uri.query contains "sort="
     or http.request.uri.query contains "product_list_order="
     or http.request.uri.query contains "product_list_dir="
     or http.request.uri.query contains "product_list_limit="
   )
   ```
   > **Store-Specific URL Suffixes:** If your categories use `.html`, you can tighten the match further with `ends_with(http.request.uri.path, ".html")` (ensure product URLs vs. category URLs are unaffected or harmless, since PDP pages ignore those filter query strings).

3. **Cache Eligibility:** `Eligible for cache`
4. **Edge TTL:** `Respect origin` (or override e.g. `1 hour` if Magento sends `Cache-Control: public, max-age=86400` / Varnish headers cleanly).
5. **Cache Key > Query String:** Select **Ignore query string**.
6. **Cache Key > Cookie / Private Session Safety:**
   - The filter expression above **explicitly bypasses** requests carrying `X-Magento-Vary=` or `PHPSESSID=` (logged-in customers, B2B groups, or active cart sessions) so authenticated private state never leaks into the anonymous edge cache.
   - Anonymous and guest traffic (`~85-95%` of Layer 7 bot and organic category traffic) achieves near-100% Edge HITs.
   - Private B2B pricing (`customer_group_id` + `typesense_scoped_key`) continues to hydrate asynchronously via Magento's `/customer/section/load/?sections=magecopilot_search_island` (`SearchIslandData`), keeping the HTML shell completely anonymous and cacheable.

7. **Origin Cold-Miss Protection (Optional Cloudflare Transform Rule):**
   - On a cold cache miss for `/women.html?color=99999&p=999`, Cloudflare still forwards the query string to origin unless stripped on the origin-facing fetch.
   - To prevent even that single cold miss from running deep Magento `Layer` SQL queries, pair the Cache Rule with a **URL Rewrite Rule** or let the Varnish VCL (`vcl_backend_fetch`) in Section 4 strip facet query parameters strictly on the origin backend fetch.

---

## 4. Varnish 6 / 7 VCL Equivalent (`vcl_recv`, `vcl_hash`, `vcl_backend_fetch`)

This snippet integrates directly into Magento's official `varnish6.vcl` / `varnish7.vcl` (see `vendor/mage-os/module-page-cache/etc/varnish7.vcl`).

### Why `return (lookup);` in `vcl_hash` Matters
In Varnish, if `sub vcl_hash` does not end with `return (lookup);`, Varnish falls through to its built-in `vcl_hash` which always executes `hash_data(req.url)` including the full query string. To ignore facet parameters in the cache key **without mutating the browser URL**, normalize inside `sub vcl_hash` and call `return (lookup);`, while optionally stripping facet params from `bereq.url` inside `sub vcl_backend_fetch`.

```vcl
# 1. Mark candidate category/listing requests with facet query params in vcl_recv
#    Do NOT rewrite req.url destructively so client-side SearchIslandPLP keeps window.location.search.
sub vcl_recv {
    unset req.http.X-MC-PLP-Facet-Offload;

    if ((req.method == "GET" || req.method == "HEAD")
        && req.url !~ "^/(checkout|customer|graphql|rest|admin|magecopilot|catalogsearch|pub/|media/|static/|health_check\.php)"
        && req.url ~ "\?(.*&)?(brand|color|size|price|in_stock|p|page|sort|product_list_order|product_list_dir|product_list_limit|product_list_mode)=") {
        set req.http.X-MC-PLP-Facet-Offload = "1";
    }

    # ... existing Magento varnish7.vcl vcl_recv logic continues ...
}

# 2. Normalize cache hash to base path (without query string) for offloaded category routes
sub vcl_hash {
    if ((req.url !~ "/graphql" || !req.http.X-Magento-Cache-Id) && req.http.cookie ~ "X-Magento-Vary=") {
        hash_data(regsub(req.http.cookie, "^.*?X-Magento-Vary=([^;]+);*.*$", "\1"));
    }

    if (req.http.X-Forwarded-Proto) {
        hash_data(req.http.X-Forwarded-Proto);
    }

    if (req.url ~ "/graphql") {
        call process_graphql_headers;
    }

    if (req.http.X-MC-PLP-Facet-Offload == "1") {
        # Hash ONLY the clean base category path (e.g. /women.html) + host
        hash_data(regsub(req.url, "\?.*$", ""));
        if (req.http.host) {
            hash_data(req.http.host);
        } else {
            hash_data(server.ip);
        }
        return (lookup);
    }

    # Default fall-through to built-in vcl_hash for all non-offloaded URLs
}

# 3. Strip facet query params strictly on backend fetch (cold cache miss protection)
#    Origin PHP renders canonical page 1 HTML shell (full SEO H1 + breadcrumbs + SSR products)
#    and never executes deep combinatorial EAV/MySQL filter queries.
sub vcl_backend_fetch {
    if (bereq.http.X-MC-PLP-Facet-Offload == "1") {
        set bereq.url = regsub(bereq.url, "\?.*$", "");
        unset bereq.http.X-MC-PLP-Facet-Offload;
    }
}
```

> **Note:** Replace `X-Forwarded-Proto` with your load balancer's SSL offloaded header (`Ssl-Offloaded` or `X-Forwarded-Proto`) matching Magento's `varnish7.vcl` configuration.

---

## 5. SEO, Crawlability & Progressive Fallback Guarantees

1. **Canonical URL Integrity:**
   - Because Magento renders the category page from its clean base path (and `SearchIslandPLP` does not mutate `<head>`), `<link rel="canonical">` always points to the clean base category URL (e.g. `https://store.example.com/women.html`), preventing faceted duplicate-content indexation bloat.
2. **Full SSR Content for Non-JS Crawlers:**
   - `SearchIsland/view/frontend/templates/plp.phtml` mounts `<div id="magecopilot-plp-root">` **without** removing Magento's native `h1.page-title`, `.breadcrumbs`, `.category-description`, `.category-image`, or native SSR product HTML.
   - Hiding `.products.wrapper` and `.sidebar-main` happens purely via progressive CSS (`html:not(.mc-plp-offline):has(#magecopilot-plp-root)` and `html.mc-plp-active`), so crawlers or users without JS still receive complete semantic HTML.
3. **Automatic `2500ms` Circuit Breaker Fallback:**
   - If Typesense is unreachable or exceeds `2500ms`, `SearchIslandPLP` adds `.mc-plp-offline` to `<html>`, removes `.mc-plp-active`, and unmounts cleanly, revealing Hyvä/Luma's native catalog grid with zero broken UI.
4. **Pagination SEO Hygiene (Optional `robots` Header):**
   - For high-cardinality filter URLs (`?color=...&brand=...`), optionally emit `X-Robots-Tag: noindex, follow` at Cloudflare Transform Rules or Nginx when multiple facet params are present so crawl budget stays focused on canonical categories and PDPs.

---

## 6. Verification Checklist

1. **Verify Cache HIT across arbitrary facet combinations:**
   ```bash
   # Prime base category HTML
   curl -sI "https://store.example.com/women.html" | grep -iE "HTTP/|X-Magento-Cache-Debug|CF-Cache-Status"

   # Random Layer 7 facet combination must return HIT (0 origin hits)
   curl -sI "https://store.example.com/women.html?color=red&size=m&brand=FlowMaster&p=19" | grep -iE "HTTP/|X-Magento-Cache-Debug|CF-Cache-Status"
   ```
2. **Verify browser URL preservation & Typesense hydration:**
   - Open `https://store.example.com/women.html?color=Red&p=2` in DevTools.
   - Confirm `window.location.search` remains `?color=Red&p=2`.
   - Confirm Network tab shows `GET .../collections/products/documents/search?...category_ids:=[...]...` returning in `<10ms` with **0** document reloads to PHP.
3. **Verify private / checkout exclusions:**
   - Confirm `/checkout/`, `/customer/account/`, `/customer/section/load`, and `/catalogsearch/result/?q=valve` never return cached HTML across users.
