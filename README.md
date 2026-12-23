# PrestaShop modules

<a href="https://buymeacoffee.com/stefanpostma"><img src="https://img.buymeacoffee.com/button-api/?text=Buy%20me%20a%20coffee&emoji=&slug=stefanpostma&button_colour=FFDD00&font_colour=000000&font_family=Cookie&outline_colour=000000&coffee_colour=ffffff" alt="Buy me a coffee" height="36"></a>

Small, self-contained modules for PrestaShop 8 and 9, written for a Dutch webshop and shared as-is. Each module declares the exact highest PrestaShop version it was tested on (currently 9.2.1, PHP 8.4).
Each module lives in `modules/<name>` and can be zipped and uploaded through *Modules > Module manager > Upload a module*,
or copied into the `modules/` folder of the shop and installed from the Module manager.

| Module | What it does |
|---|---|
| [`kcm_postcode`](modules/kcm_postcode) | Accepts Dutch postcodes typed without a space (`1234AB`) in the address forms; PrestaShop 8/9 otherwise rejects them because the country format is `NNNN LL`. |
| [`kcm_aidescribe`](modules/kcm_aidescribe) | Adds a button to the product page that writes the product description (and short description) with OpenAI or Anthropic, based on the product photos and the text you already typed. |
| [`kcm_turnstile`](modules/kcm_turnstile) | Cloudflare Turnstile bot check on account creation, the guest step of the checkout, the contact form and the newsletter form; each place can be switched on or off, with theme, appearance and a test mode. |
| [`kcm_blockspam`](modules/kcm_blockspam) | Blocks account creation, guest checkout and contact-form messages from blocked e-mail domains or addresses, disposable e-mail domains and messages with blocked words; keeps a log of blocked attempts. |
| [`kcm_pickuponly`](modules/kcm_pickuponly) | Replaces the misleading "Shipping: Free" in the cart and checkout summary by the pickup carrier's name when every delivery option of the cart is a pickup carrier (collect-only products). |
| [`kcm_producttext`](modules/kcm_producttext) | One back-office page that lists all product descriptions by length, generates AI drafts in batches through `kcm_aidescribe`, and lets you review, edit, save and restore them product by product. Requires `kcm_aidescribe`. |
| [`kcm_gfeed`](modules/kcm_gfeed) | Product feed for Google Merchant Center (RSS with the `g:` attributes) with a `shipping_label` that separates shippable from collect-only products, sale prices, a local inventory feed for free local listings, and the Google Customer Reviews survey opt-in on the order confirmation page. |
| [`kcm_dynatrace`](modules/kcm_dynatrace) | Injects a Dynatrace RUM (Real User Monitoring) JavaScript tag as early as possible in `<head>` (hook `displayAfterTitleTag`, earlier than the usual `displayHeader`), so page-load timing stays accurate and the tag survives a theme update. Paste the script tag Dynatrace gives you into the settings. |
| [`kcm_dtrum`](modules/kcm_dtrum) | Links a shopping cart to its Dynatrace RUM session and shows a "View in Dynatrace" link on the cart back-office page - handy for diagnosing abandoned carts. Needs a Dynatrace RUM agent already active (see `kcm_dynatrace`) with cookie persistence enabled. |
| [`kcm_acp`](modules/kcm_acp) | Publishes a `.well-known/acp.json` discovery document plus a real, read-only product search endpoint, so "agent readiness" scanners find something genuine rather than an empty 404. Not the official Agentic Commerce Protocol - see the module's own README before relying on it. |
| [`kcm_contentsignals`](modules/kcm_contentsignals) | Adds a `Content-Signal` line to `robots.txt` ([contentsignals.org](https://contentsignals.org/)) declaring your preferences for AI training, search indexing and AI-assisted answers; survives every robots.txt regeneration via PrestaShop's own hook instead of editing the generated file. |
| [`kcm_markdown`](modules/kcm_markdown) | Serves a Markdown rendering of content pages to clients that request `Accept: text/markdown`, modelled on Cloudflare's Markdown for Agents - browsers keep getting ordinary HTML. Check your CDN/cache configuration before enabling it; see the module's own README. |

The `kcm_` prefix is just the author's module prefix. The back-office texts of the modules are in Dutch.

## Zipping a module

```sh
cd modules && zip -r ../kcm_postcode.zip kcm_postcode -x '*.DS_Store'
```

## Security notes

* No API keys or shop data are stored in this repository. `kcm_aidescribe` stores the API keys you enter in the
  PrestaShop configuration table of your own shop.
* `kcm_gfeed` protects its feed URLs with a random token that is generated on install and stored in the
  configuration table of your own shop. With the Google Customer Reviews opt-in switched on, the order reference,
  e-mail address, delivery country and estimated delivery date of an order are passed to Google on the order
  confirmation page; mention this in your privacy statement.
* `kcm_dtrum`'s lookup endpoint is not gated behind an admin token - see the module's own README for why that
  was a deliberate choice (it exposes no customer data, only an opaque session id).
* `kcm_acp`'s product search endpoint is unauthenticated and only returns what a visitor can already see in
  the shop's own search results; it deliberately never advertises a checkout capability it does not have -
  see the module's own README for why its discovery document is not the official ACP.
* `kcm_contentsignals` only stores three Yes/No preferences; it declares intent in `robots.txt`, which is
  not an access control and is not honoured by every crawler.
* `kcm_markdown` only converts already-rendered, already-public page HTML - it exposes nothing a visitor
  couldn't already see in a browser. It sends `Cache-Control: no-store` on its Markdown responses, but a CDN
  cache rule that ignores origin cache-control headers can still cache them regardless; see the module's own
  README before enabling it on a site behind such a rule.
* Report problems through the issue tracker of this repository.

## License

[MIT](LICENSE).
