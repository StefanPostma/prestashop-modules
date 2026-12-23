# kcm_markdown — Markdown for Agents

Serves a Markdown rendering of content pages to clients that ask for `Accept: text/markdown`, instead of
making an AI agent scrape the full theme HTML (navigation, header, footer, scripts and all). Browsers, which
don't send that `Accept` value, keep getting ordinary HTML — nothing changes for human visitors.

Modelled on Cloudflare's own [Markdown for Agents](https://developers.cloudflare.com/fundamentals/reference/markdown-for-agents/)
feature. That's product documentation, not a formal web standard, and it doesn't specify an HTML-to-Markdown
element mapping (headings, links, lists, tables, ...) — that mapping here is this module's own design.

## What it does

- Hooks PrestaShop's own `actionOutputHTMLBefore`, which fires once per front-office page with the final
  rendered HTML string by reference — the only point that works identically for every page without touching
  every controller individually.
- When the request's `Accept` header contains `text/markdown` (with a non-zero q-value), the HTML is
  converted to Markdown: YAML frontmatter (title/description/image from `<meta>` tags), the page body with
  headings, links, lists, tables, images and code blocks converted, and any `<script type="application/ld+json">`
  block appended as a fenced JSON block.
- Only the site's own header/footer chrome is stripped (matched by `id="header"` / `id="footer"` — adjust
  these two ids in `removeNoise()` if your theme uses different ones). In-content elements that happen to use
  a `<header>`, `<nav>` or `<footer>` tag — a per-page title wrapper, a breadcrumb, pagination — are left
  alone. Blanket-stripping those tags by name silently deletes pagination links and page titles; this module
  deliberately doesn't do that.
- Scope is an allow-list of front controllers (fail closed, not fail open): only content pages — home,
  category, product, CMS, manufacturer, supplier, search, catalog listings — get a Markdown rendering by
  default. Checkout, account and cart controllers are only included if you explicitly enable that in the
  module's settings, because leaking a half-rendered checkout/account page as "clean text for an agent" is a
  worse outcome than an agent occasionally getting full HTML there.
- `javascript:`/`data:` URLs are never surfaced as a link or image — only `http(s)`, `mailto`, `tel`, `sms`
  and relative/fragment URLs are.
- If [`kcm_contentsignals`](../kcm_contentsignals) is installed and its "Allow AI-assisted answers (ai-input)"
  switch is set to No, this module skips Markdown negotiation entirely for the whole site — that switch
  already means "don't let an AI assistant use this content live to answer a question," which is exactly what
  this module exists to serve.

## Settings

Two switches, under the module's configuration page:

- **Serve Markdown to agents** (default Yes)
- **Also on checkout and account pages** (default No)

## Important: check your CDN/cache configuration before enabling this

Markdown responses are sent with `Cache-Control: no-store`, `Vary: Accept`, and no `ETag`/`Last-Modified`.
That is enough for a cache that actually honours `Cache-Control` and varies on `Accept`. **It is not enough
for a cache that ignores `Cache-Control` on cached paths** — for example a Cloudflare Cache Rule set to
`edge_ttl: override_origin`, which caches the response regardless of what the origin's headers say and does
not split the cache by request header unless told to.

If you run behind such a rule, a Markdown response can get cached at the edge and served to ordinary browsers
and search crawlers until the TTL expires — and the reverse (HTML served to an agent) for the rest of that
window. Either exclude `Accept: text/markdown` requests from that rule, or add `Accept` to its cache key,
before turning this module on. For a Cloudflare Cache Rule, the exclusion looks like:

```
and not any(lower(http.request.headers["accept"][*])[*] contains "text/markdown")
```

Verify with `curl -H "Accept: text/markdown" ... -D -` and check `cf-cache-status` is not `HIT`/`EXPIRED`
(i.e. the request bypassed that rule) before relying on this in production.

## Troubleshooting: conversion looks wrong on some pages

The HTML-to-Markdown mapping is a reasonable best effort, not a general-purpose renderer:

- Elements it doesn't specifically recognise are passed through as plain text, so unusual custom components
  may just lose their formatting rather than converting cleanly.
- A link that wraps block-level content (a "card" linking an image + heading + text as one clickable unit)
  can't be expressed as inline `[text](url)` Markdown without corrupting the inner structure — this module
  renders the content as-is and puts the destination URL on its own line underneath instead.
- Icon-font glyphs (e.g. `<i class="material-icons">home</i>`) are detected by a `material-icons`/`icon-`/
  `fa-`/`glyphicon` class name and dropped, since their "text" is a ligature keyword selecting a glyph, not
  something meant to be read. A theme using a different icon-font convention may still leak glyph keywords
  into the output.
- A table nested inside another table's cell is rendered as inline pipe-escaped text within that cell rather
  than a second Markdown table, to avoid the exponential blow-up of naively re-processing nested rows.

## Security notes

No API keys or credentials of any kind. The two settings are plain Yes/No configuration values. The module
only ever reads already-rendered page HTML and already-public meta tags — it does not expose anything that
isn't already visible to any visitor loading the same page in a browser.
