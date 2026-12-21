# kcm_acp: Agentic Commerce discovery

Publishes a `.well-known/acp.json` discovery document and a read-only product search endpoint, so AI
shopping agents (and "agent readiness" scanners) can find your shop's catalog.

## Important: this is not the official Agentic Commerce Protocol

The real Agentic Commerce Protocol (ACP, developed by OpenAI and Stripe, see
[agenticcommerce.dev](https://agenticcommerce.dev)) does **not** define a discovery document at all - its
own spec explicitly rules this out ("creating a capability discovery service or registry" is listed as a
non-goal; capabilities are only exchanged per checkout session, through five REST endpoints this module does
not implement).

The schema this module publishes instead matches what third-party "agent readiness" scanners check for
under the ACP name - for example Cloudflare's own "Agent Readiness" dashboard tool and the public
[isitagentready.com](https://isitagentready.com) scanner, which is built on the same check. Installing this
module will make that specific check pass; it will not make your shop a real ACP-compliant checkout backend.

Because of that, `capabilities.services` only ever lists services this module actually implements -
currently just `product_search`, a genuine read-only endpoint. It deliberately never lists `checkout`:
this module has no real ACP checkout-session API, and advertising one would mislead any agent that tried to
use it.

## What it serves

`GET /.well-known/acp.json` (a plain static file, written once at install time):

```json
{
    "protocol": { "name": "acp", "version": "2026-12-21" },
    "api_base_url": "https://your-shop.example/module/kcm_acp",
    "transports": ["https"],
    "capabilities": { "services": ["product_search"] }
}
```

`protocol.version` must be a `YYYY-MM-DD` string (some scanners reject a semantic version here) - it is the
date this discovery document's own content was last revised, set as the `DOCUMENT_VERSION` constant in
`kcm_acp.php`. Bump it by hand whenever you change what the document declares, then reinstall (or call
`writeDiscoveryDocument()`) to regenerate the file.

`GET /module/kcm_acp/products?q=<search terms>`: runs the query through PrestaShop's own product search
index (`Search::find()`, the same one behind the shop's search box) and returns active, publicly visible
products as JSON (`id`, `name`, `price`, `currency`, `url`, `availability`).

## Setup

Install the module; it writes `.well-known/acp.json` at your webroot. If `/.well-known/` ever 404s after
installing, check whether your CDN/cache is serving a stale response from before the file existed (see
"Cloudflare cache" below) rather than assuming the module failed - confirm with a cache-busting query string
or by checking the file directly on the server first.

## Cloudflare cache

If your site is proxied through Cloudflare with a page/cache rule that caches HTML regardless of the
origin's own `Cache-Control` headers, a request made to `/.well-known/acp.json` *before* this module was
installed (for example while testing) can get cached as a 404 for as long as that rule's TTL, even though the
file exists and serves correctly straight from the origin. A "Custom Purge" or "Custom Invalidation" for that
exact URL in the Cloudflare dashboard does not reliably clear it in practice - the cache entry has only been
observed to clear once its TTL fully expired. Budget for that delay (or your TTL) when checking an
"agent readiness" score right after installing or updating this module.

## Security notes

`product_search` is unauthenticated and returns only what a normal visitor can already see in your shop's
own search results - no customer data, no stock-location detail beyond in/out of stock. No API keys, shop
data or credentials are stored by this module.
