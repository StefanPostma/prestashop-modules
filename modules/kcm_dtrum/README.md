# kcm_dtrum: Dynatrace cart link

Links a shopping cart to its Dynatrace RUM (Real User Monitoring) session, and shows a "View in Dynatrace"
link on the cart back-office page (Shopping carts > Cart #N) - useful for diagnosing abandoned carts when
the "Customer information" block is empty (guest / not-yet-logged-in visitor).

## Requirements

- A Dynatrace RUM agent already active on the storefront (this module does not add it - see
  [`kcm_dynatrace`](../kcm_dynatrace) if you need that too), with **cookie persistence enabled** in its app
  configuration. Without it, the session id lives in localStorage instead of a cookie and this module finds
  nothing (fails silently, no error, the link just never appears).
- PrestaShop installed at the web root. A subdirectory install needs the fetch path in
  `views/PrestaShop/Admin/Sell/Order/Cart/view.html.twig` adjusted by hand (see the comment in that file for
  why `app.request.basePath` does not work here - it resolves to the admin folder's own name, not the shop's
  install path).

## Setup

Install the module, then open its settings (Modules) and fill in your Dynatrace environment URL, e.g.
`https://abc12345.apps.dynatrace.com` - the same one you use to log in. Nothing else to configure.

## How it works

- A hook (`displayBeforeBodyClosingTag`, scoped to the cart, one-page-checkout and order-confirmation pages
  only) reads the RUM agent's own `dtSN_*` cookie client-side. Its value already contains the session id in
  the exact form Dynatrace's own tooling expects (`{16 hex}-{n}`) - no Dynatrace JavaScript API call needed,
  and none is reliably available for this (an earlier assumption that `window.dtrum.getSessionId()` exists
  turned out to be wrong; it does not).
- The id is sent via `navigator.sendBeacon` to this module's own front controller, which resolves the
  *current* cart from the request itself - never from anything the client sends - and stores
  `(id_cart, rum_session_id)` in a small table.
- The admin Cart view page has no hook anywhere on it in PrestaShop 9 (checked against core source, not
  guessed), so the extra block is added through the documented module-level Twig override
  (`views/PrestaShop/...`, loaded by core's `ModuleTemplateLoader`) rather than by editing any core file.
  Only the `cart_customer_information` block is overridden, and `{{ parent() }}` keeps the existing content,
  so every other block on the page keeps coming straight from core.
- The link itself is built from Dynatrace's own `dynatrace.users.sessions/session-details-from-event` Intent
  - a documented, stable deep-link mechanism, not a guessed URL pattern.

## A tried-and-reverted approach, in case you are extending this module

Passing the session id into the Twig override via a registered Twig function (`config/services.yml` + a
tagged `twig.extension` service) is the mechanism PrestaShop documents for this, but it broke the *entire*
admin backend here (every admin page, not just this one) with a `ClassNotFoundError` while the Symfony
container was compiling, because the module's PHP class was not reliably loaded yet at that point. The
module instead fetches the link client-side from its own second front controller
(`controllers/front/dtlink.php`) - no custom Symfony service at all.

## Security notes

The lookup endpoint (`dtlink.php`) is not gated behind an admin token: it returns only an opaque Dynatrace
session id/URL for a given numeric cart id, never a customer's name, e-mail, address or order contents, and
that id is useless without a separate login to your own Dynatrace tenant.
