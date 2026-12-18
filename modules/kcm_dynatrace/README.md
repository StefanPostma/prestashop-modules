# kcm_dynatrace: Dynatrace RUM

Injects a Dynatrace RUM (Real User Monitoring) JavaScript tag into every page, as early in `<head>` as
PrestaShop allows - so page-load timing stays accurate, and the shop owner does not have to hand-edit the
theme (which does not survive a theme update/replacement) to add or change it.

## Setup

In Dynatrace: **Experience Vitals > Overview > Web > (your web application) > Settings tab > Manual
insertion > JavaScript tag section**. Copy the whole `<script>` snippet shown there and paste it into this
module's settings (Modules) - or just its `src` URL, either is accepted; the module extracts the URL either
way. Leave the field empty to disable the tag without uninstalling.

## Why `displayAfterTitleTag` and not `displayHeader`

In PrestaShop's classic theme, `<head>` renders in this order: charset/IE-compatibility meta tags, `<title>`,
hook `displayAfterTitleTag`, meta description/canonical/hreflang/JSON-LD/Open Graph tags, viewport, favicon
links, stylesheets, head JavaScript, then hook `displayHeader`. Most modules that add something to `<head>`
reach for `displayHeader`, since that is the common "add stuff to head" hook - but for a RUM tag, that is
too late: a lot of the page has already been parsed by the time it fires. `displayAfterTitleTag` fires right
after `<title>`, before everything else listed above, which keeps Core Web Vitals measurements (in
particular page-load timing) as accurate as hand-placing the tag at the very top of `<head>` would.

## Security notes

The module only stores the RUM script URL you enter (a `Configuration` value) and echoes it back into a
`<script src="...">` tag, escaped. No page content, visitor data or credentials pass through this module at
all - that all happens between the browser and Dynatrace directly, same as if you had pasted the tag into
the theme yourself.
