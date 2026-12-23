<?php
/**
 * Markdown content negotiation for AI agents, modelled on Cloudflare's "Markdown for Agents" feature
 * (https://developers.cloudflare.com/fundamentals/reference/markdown-for-agents/): a request whose Accept
 * header lists `text/markdown` (with a non-zero q-value) gets a Markdown rendering of the page instead of
 * the full theme HTML (site header/footer and script/style/iframe/svg stripped); browsers keep receiving
 * ordinary HTML. This is not a formal web standard - Cloudflare's own documented behaviour is the only prior
 * art, and this module's HTML-to-Markdown element mapping (headings, links, lists, tables, ...) is this
 * module's own design, since Cloudflare's docs don't specify one.
 *
 * Hooks `actionOutputHTMLBefore`, which PrestaShop fires once per page with the final rendered HTML string
 * by reference - the only point that works identically for every front-office page without touching every
 * controller individually.
 *
 * IMPORTANT - Cloudflare prerequisite: this zone's existing Cache Rule caches HTML with
 * `edge_ttl: override_origin`, which ignores this module's `Cache-Control: no-store` and does not vary on
 * the Accept header. Enabling this module WITHOUT first excluding `Accept: text/markdown` requests from
 * that Cache Rule (or adding Accept to its cache key) risks a Markdown response being cached at the edge and
 * served to ordinary browsers/crawlers for up to an hour. That Cloudflare change is out of this module's
 * control and must be made first - see the module's README.
 *
 * Scope is an allow-list of front controllers (fail closed, not fail open): only content pages - home,
 * category, product, CMS, manufacturer, supplier, search, catalog listings - get a Markdown rendering by
 * default. Checkout, account and cart controllers are only included if explicitly enabled, because leaking
 * a half-rendered checkout/account page as "clean text for an agent" is a worse outcome than an agent
 * occasionally getting full HTML there.
 *
 * Only the site's own header/footer chrome (matched by `id="header"` / `id="footer"`, this theme's actual
 * wrapper ids - see templates/layouts/layout-both-columns.tpl) is stripped. In-content elements that happen
 * to use a <header>, <nav> or <footer> tag - the per-page title wrapper, breadcrumb, and pagination are all
 * real <nav>/<header> elements in this theme - are deliberately left alone; blanket-stripping those tags
 * silently deletes pagination links and page titles.
 *
 * If the kcm_contentsignals module is installed and its "Allow AI-assisted answers (ai-input)" switch is set
 * to No, this module skips Markdown negotiation entirely - that switch already means "don't let an AI
 * assistant use this content live to answer a question", which is exactly what this module exists to serve.
 *
 * Markdown responses are sent with `Cache-Control: no-store` so that, once the Cloudflare prerequisite above
 * is in place, the (low-volume) Markdown variant is never cached at all rather than relying on a cache key
 * change staying correct forever.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Kcm_Markdown extends Module
{
    const ENABLED = 'KCM_MD_ENABLED';
    const ON_CHECKOUT = 'KCM_MD_ON_CHECKOUT';

    /** Allow-listed by default: pages whose content is meant to be read, not filled in or paid through. */
    const CONTENT_CONTROLLERS = [
        'IndexController', 'CategoryController', 'ProductController', 'CmsController',
        'ManufacturerController', 'SupplierController', 'SearchController',
        'BestSalesController', 'NewProductsController', 'PricesDropController',
    ];

    /** Only added to the allow-list when KCM_MD_ON_CHECKOUT is explicitly enabled. Exact PS 9 class names. */
    const CHECKOUT_CONTROLLERS = [
        'CartController', 'OrderController', 'OrderConfirmationController', 'AuthController',
        'AddressController', 'AddressesController', 'IdentityController', 'OrderDetailController',
        'HistoryController', 'OrderFollowController', 'OrderReturnController', 'OrderSlipController',
        'GuestTrackingController', 'PasswordController', 'DiscountController', 'MyAccountController',
        'RegistrationController',
    ];

    /** Resolved once per conversion, used to make relative links/images absolute against the actual page. */
    private ?string $baseUrl = null;

    public function __construct()
    {
        $this->name = 'kcm_markdown';
        $this->tab = 'front_office_features';
        $this->version = '1.0.0';
        $this->author = 'StefanPostma';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.2.1'];
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->trans('Markdown for Agents', [], 'Modules.Kcmmarkdown.Admin');
        $this->description = $this->trans('Serves a Markdown rendering of content pages to clients that request Accept: text/markdown, instead of making AI agents scrape the full theme HTML.', [], 'Modules.Kcmmarkdown.Admin');
    }

    public function install()
    {
        return parent::install() && $this->ensureInstalled();
    }

    public function uninstall()
    {
        Configuration::deleteByName(self::ENABLED);
        Configuration::deleteByName(self::ON_CHECKOUT);

        return parent::uninstall();
    }

    /** Idempotent defaults (safe to call again after a partial install). */
    public function ensureInstalled(): bool
    {
        $ok = true;
        if (Configuration::get(self::ENABLED) === false) {
            $ok = Configuration::updateValue(self::ENABLED, 'yes') && $ok;
        }
        if (Configuration::get(self::ON_CHECKOUT) === false) {
            $ok = Configuration::updateValue(self::ON_CHECKOUT, 'no') && $ok;
        }
        if ($this->id && !$this->isRegisteredInHook('actionOutputHTMLBefore')) {
            $ok = $this->registerHook('actionOutputHTMLBefore') && $ok;
        }

        return $ok;
    }

    /**
     * Fires once per front-office page with the fully rendered HTML by reference. Replaces it with a
     * Markdown rendering when the request asked for one and the current controller is allow-listed;
     * otherwise leaves the HTML untouched but still marks the response as Accept-dependent.
     */
    public function hookActionOutputHTMLBefore(&$params): void
    {
        if (!headers_sent()) {
            header('Vary: Accept');
        }

        if (!$this->shouldServeMarkdown()) {
            return;
        }

        $html = $params['html'] ?? null;
        if (!is_string($html) || trim($html) === '') {
            return;
        }

        $markdown = $this->convertToMarkdown($html);
        if ($markdown === '') {
            // Conversion produced no usable body (e.g. a malformed or unexpectedly structured page) -
            // better to leave the real HTML in place than to serve an agent an empty document.
            return;
        }

        $params['html'] = $markdown;

        if (!headers_sent()) {
            header('Content-Type: text/markdown; charset=utf-8');
            header('Cache-Control: no-store');
            header_remove('ETag');
            header_remove('Last-Modified');
        }
    }

    private function shouldServeMarkdown(): bool
    {
        if (Configuration::get(self::ENABLED) !== 'yes') {
            return false;
        }

        if (!$this->acceptsMarkdown($_SERVER['HTTP_ACCEPT'] ?? '')) {
            return false;
        }

        $controller = $this->context->controller ?? null;
        if (!$controller instanceof FrontController || !empty($controller->ajax)) {
            return false;
        }

        if ($this->aiInputDisabledByContentSignals()) {
            return false;
        }

        $allowed = self::CONTENT_CONTROLLERS;
        if (Configuration::get(self::ON_CHECKOUT) === 'yes') {
            $allowed = array_merge($allowed, self::CHECKOUT_CONTROLLERS);
        }

        return in_array(get_class($controller), $allowed, true);
    }

    /** Accept-header negotiation: text/markdown must be present with a non-zero (or absent) q-value. */
    private function acceptsMarkdown(string $accept): bool
    {
        foreach (explode(',', $accept) as $part) {
            $segments = explode(';', trim($part));
            $type = strtolower(trim(array_shift($segments)));
            if ($type !== 'text/markdown') {
                continue;
            }
            $q = 1.0;
            foreach ($segments as $param) {
                $param = trim($param);
                if (stripos($param, 'q=') === 0) {
                    $q = (float) substr($param, 2);
                }
            }
            if ($q > 0.0) {
                return true;
            }
        }

        return false;
    }

    /** Defers to kcm_contentsignals's own "ai-input" switch when that module is installed. */
    private function aiInputDisabledByContentSignals(): bool
    {
        if (!Module::isInstalled('kcm_contentsignals') || !Module::isEnabled('kcm_contentsignals')) {
            return false;
        }

        return Configuration::get('KCM_CS_AI_INPUT') === 'no';
    }

    /* ------------------------------------------------------------------ */
    /* HTML -> Markdown conversion                                         */
    /* ------------------------------------------------------------------ */

    public function convertToMarkdown(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = new DOMDocument();
        $prevErrors = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);
        if (!$loaded) {
            return '';
        }

        $this->baseUrl = $this->currentPageUrl();

        $xpath = new DOMXPath($dom);
        $meta = $this->extractMeta($xpath);
        $jsonLd = $this->extractJsonLd($xpath);

        $body = $dom->getElementsByTagName('body')->item(0) ?: $dom->documentElement;
        if (!$body) {
            return '';
        }

        $this->removeNoise($xpath);

        $bodyMarkdown = trim($this->childrenToMarkdown($body));
        if ($bodyMarkdown === '') {
            // No real content to show - fall back to HTML rather than serve a frontmatter-only stub.
            return '';
        }
        $bodyMarkdown = $this->stripArtifactIndentation($bodyMarkdown);
        $bodyMarkdown = preg_replace("/\n{3,}/", "\n\n", $bodyMarkdown);

        $out = $this->buildFrontmatter($meta) . trim($bodyMarkdown) . "\n";
        foreach ($jsonLd as $block) {
            $fence = $this->fence($block);
            $out .= "\n" . $fence . "json\n" . $block . "\n" . $fence . "\n";
        }

        return rtrim($out) . "\n";
    }

    /**
     * Whitespace-only text nodes between block-level siblings (plain template indentation) survive
     * conversion as a single space; once a block boundary turns that into the start of a line, it reads as
     * unintended leading indentation. Strip it line-by-line, but never inside a fenced code block, where
     * leading whitespace is the code's own indentation.
     */
    private function stripArtifactIndentation(string $markdown): string
    {
        $segments = preg_split('/(```.*?\n.*?```)/s', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($segments as $i => $segment) {
            if ($i % 2 === 0) {
                // Exactly one leading space is the artifact; a nested list's own 2+ space indentation
                // must survive this pass, so only ever strip a single leading space, never more.
                $segments[$i] = preg_replace('/^ (?=\S)/m', '', $segment);
                $segments[$i] = preg_replace('/[ \t]+$/m', '', $segments[$i]);
            }
        }

        return implode('', $segments);
    }

    private function currentPageUrl(): string
    {
        $host = Tools::getShopDomainSsl();
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        return 'https://' . $host . $uri;
    }

    /** Removes only the site's own header/footer chrome (by id) plus tags that are always noise. */
    private function removeNoise(DOMXPath $xpath): void
    {
        $nodes = $xpath->query('//script | //style | //noscript | //iframe | //svg | //*[@id="header"] | //*[@id="footer"]');
        foreach ($nodes as $node) {
            if ($node->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    private function extractMeta(DOMXPath $xpath): array
    {
        $meta = [];

        $title = $this->metaContent($xpath, 'title', 'name')
            ?: $this->metaContent($xpath, 'og:title', 'property');
        if (!$title) {
            $titleNode = $xpath->query('//title')->item(0);
            $title = $titleNode ? trim($titleNode->textContent) : null;
        }
        if ($title) {
            $meta['title'] = $title;
        }

        $description = $this->metaContent($xpath, 'description', 'name')
            ?: $this->metaContent($xpath, 'og:description', 'property');
        if ($description) {
            $meta['description'] = $description;
        }

        $image = $this->metaContent($xpath, 'og:image', 'property');
        if ($image && $this->isSafeUrl($image)) {
            $meta['image'] = $this->absoluteUrl($image);
        }

        return $meta;
    }

    private function metaContent(DOMXPath $xpath, string $value, string $attr): ?string
    {
        foreach ($xpath->query(sprintf("//meta[@%s='%s']", $attr, $value)) as $node) {
            if ($node instanceof DOMElement) {
                $content = trim($node->getAttribute('content'));
                if ($content !== '') {
                    return $content;
                }
            }
        }

        return null;
    }

    private function extractJsonLd(DOMXPath $xpath): array
    {
        $blocks = [];
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $node) {
            $json = trim($node->textContent);
            if ($json !== '') {
                $blocks[] = $json;
            }
        }

        return $blocks;
    }

    private function buildFrontmatter(array $meta): string
    {
        if (!$meta) {
            return '';
        }
        $lines = ['---'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ': ' . $this->yamlScalar($value);
        }
        $lines[] = '---';

        return implode("\n", $lines) . "\n\n";
    }

    private function yamlScalar(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        $needsQuoting = $value === ''
            || trim($value) !== $value
            || preg_match('/^[\s!&*?#,\[\]{}>|@`"\'%:-]/', $value) === 1
            || preg_match('/:\s|\s#/', $value) === 1
            || preg_match('/^(true|false|null|yes|no|on|off|~)$/i', $value) === 1
            || preg_match('/^-?\d+(\.\d+)?$/', $value) === 1;

        if (!$needsQuoting) {
            return $value;
        }

        // Escape backslashes before quotes, so an existing backslash doesn't absorb the quote's own escape.
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"' . $escaped . '"';
    }

    private function childrenToMarkdown(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->convertNode($child);
        }

        return $out;
    }

    private function convertNode(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            $text = str_replace(['<', '>'], ['&lt;', '&gt;'], $node->textContent);

            return preg_replace('/\s+/', ' ', $text);
        }
        if (!$node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if (in_array($tag, ['button', 'select', 'input', 'textarea', 'template'], true)) {
            return '';
        }
        // Icon-font glyphs (e.g. <i class="material-icons">home</i>) carry a ligature keyword as their
        // only "text" - that word is never meant to be read, it just selects which glyph the font shows.
        if ($node->hasAttribute('class') && preg_match('/\b(material-icons|icon-|fa-|glyphicon)/', $node->getAttribute('class'))) {
            return '';
        }

        switch ($tag) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $inner = trim($this->childrenToMarkdown($node));
                return $inner === '' ? '' : "\n\n" . str_repeat('#', (int) substr($tag, 1)) . ' ' . $inner . "\n\n";
            case 'p':
                $inner = trim($this->childrenToMarkdown($node));
                return $inner === '' ? '' : "\n\n" . $this->escapeLeadingMarkdown($inner) . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'strong':
            case 'b':
                return $this->wrapInline($node, '**', '**');
            case 'em':
            case 'i':
                return $this->wrapInline($node, '*', '*');
            case 'a':
                return $this->linkToMarkdown($node);
            case 'img':
                return $this->imageToMarkdown($node);
            case 'ul':
                $inner = $this->listToMarkdown($node, false);
                return $inner === '' ? '' : "\n\n" . $inner . "\n\n";
            case 'ol':
                $inner = $this->listToMarkdown($node, true);
                return $inner === '' ? '' : "\n\n" . $inner . "\n\n";
            case 'li':
                // Standalone <li> outside a <ul>/<ol> (malformed markup) - handled the same way as a listed one.
                $text = $this->liContentToMarkdown($node);
                return $text === '' ? '' : "\n" . '- ' . $text . "\n";
            case 'blockquote':
                $inner = trim($this->childrenToMarkdown($node));
                if ($inner === '') {
                    return '';
                }
                $quoted = implode("\n", array_map(static fn ($l) => '> ' . $l, explode("\n", $inner)));
                return "\n\n" . $quoted . "\n\n";
            case 'pre':
                $code = rtrim($node->textContent);
                $fence = $this->fence($code);
                return "\n\n" . $fence . "\n" . $code . "\n" . $fence . "\n\n";
            case 'code':
                $inner = trim($node->textContent);
                return $inner === '' ? '' : '`' . $inner . '`';
            case 'table':
                $inner = $this->tableToMarkdown($node);
                return $inner === '' ? '' : "\n\n" . $inner . "\n\n";
            default:
                if (in_array($tag, ['div', 'section', 'article', 'main', 'figure', 'figcaption'], true)) {
                    $inner = trim($this->childrenToMarkdown($node));
                    return $inner === '' ? '' : "\n\n" . $inner . "\n\n";
                }
                // Inline or unknown element: pass children through verbatim, preserving surrounding
                // whitespace - trimming here is what used to glue adjacent inline siblings together.
                return $this->childrenToMarkdown($node);
        }
    }

    /** strong/em: keeps a single leading/trailing space when the source had one, without trimming it away. */
    private function wrapInline(DOMElement $node, string $open, string $close): string
    {
        $raw = $this->childrenToMarkdown($node);
        $inner = trim($raw);
        if ($inner === '') {
            return $raw;
        }
        $lead = preg_match('/^\s/', $raw) ? ' ' : '';
        $trail = preg_match('/\s$/', $raw) ? ' ' : '';

        return $lead . $open . $inner . $close . $trail;
    }

    /** Escapes a paragraph/line that would otherwise accidentally read as Markdown structure. */
    private function escapeLeadingMarkdown(string $text): string
    {
        if (preg_match('/^(#{1,6}(\s|$)|[-*+](\s|$)|>(\s|$))/', $text) === 1) {
            return '\\' . $text;
        }
        if (preg_match('/^(\d+)\.(\s|$)/', $text) === 1) {
            return preg_replace('/^(\d+)\./', '$1\\.', $text, 1);
        }

        return $text;
    }

    private function linkToMarkdown(DOMElement $node): string
    {
        $href = trim($node->getAttribute('href'));
        if ($href === '#') {
            // A bare "#" is never a real destination - it's always a JS-handled control (modal trigger,
            // "quick view", ...) rather than an actual link, unlike "#some-section" which does navigate.
            $href = '';
        }
        $safe = $href !== '' && $this->isSafeUrl($href);

        if ($this->wrapsBlockContent($node)) {
            // A card-style link (wraps a heading/paragraph/image as one clickable block) can't be expressed
            // as inline [text](url) without corrupting the inner structure - render the content as-is and
            // note the destination separately instead of nesting block markup inside link brackets.
            $inner = trim($this->childrenToMarkdown($node));
            if ($inner === '') {
                return '';
            }
            $suffix = $safe ? "\n\n(" . $this->escapeUrl($this->absoluteUrl($href)) . ')' : '';
            return "\n\n" . $inner . $suffix . "\n\n";
        }

        $text = trim(preg_replace('/\s+/', ' ', $this->childrenToMarkdown($node)));
        if ($text === '') {
            // No visible/readable content at all (e.g. an icon-only carousel control) - nothing worth
            // surfacing as a link; showing the bare href as link text is noise, not information.
            return '';
        }
        if (!$safe) {
            return $text;
        }
        $text = str_replace(['[', ']'], ['\\[', '\\]'], $text);

        return '[' . $text . '](' . $this->escapeUrl($this->absoluteUrl($href)) . ')';
    }

    private function imageToMarkdown(DOMElement $node): string
    {
        $src = trim($node->getAttribute('src'));
        if ($src === '' || !$this->isSafeUrl($src)) {
            return '';
        }
        $alt = str_replace(['[', ']'], ['', ''], trim($node->getAttribute('alt')));

        return '![' . $alt . '](' . $this->escapeUrl($this->absoluteUrl($src)) . ')';
    }

    /** True when an <a> wraps block-level content (heading/paragraph/list/...) rather than plain inline text. */
    private function wrapsBlockContent(DOMElement $node): bool
    {
        foreach ($node->getElementsByTagName('*') as $descendant) {
            if (in_array(strtolower($descendant->tagName), ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'ul', 'ol', 'table', 'section', 'article', 'figure'], true)) {
                return true;
            }
        }

        return false;
    }

    private function listToMarkdown(DOMElement $list, bool $ordered): string
    {
        $out = '';
        $i = 1;
        foreach ($list->childNodes as $child) {
            if (!$child instanceof DOMElement || strtolower($child->tagName) !== 'li') {
                continue;
            }
            $prefix = $ordered ? ($i++ . '. ') : '- ';
            $text = $this->liContentToMarkdown($child);
            if ($text !== '') {
                $out .= $prefix . $text . "\n";
            }
        }

        return rtrim($out, "\n");
    }

    /**
     * A list item's own text is collapsed to one line like any other inline content, but a nested list or
     * paragraph inside it produces real newlines - those are kept and indented under the parent item instead
     * of being flattened into it.
     */
    private function liContentToMarkdown(DOMElement $li): string
    {
        $raw = trim($this->childrenToMarkdown($li));
        if ($raw === '') {
            return '';
        }
        $raw = preg_replace('/[ \t]+/', ' ', $raw);
        $raw = preg_replace("/[ \t]*\n[ \t]*/", "\n", $raw);
        $raw = preg_replace("/\n{2,}/", "\n", $raw);
        $lines = explode("\n", $raw);
        $first = array_shift($lines);
        if (!$lines) {
            return trim($first);
        }
        $indented = implode("\n", array_map(static fn ($l) => '  ' . $l, $lines));

        return trim($first) . "\n" . $indented;
    }

    private function tableToMarkdown(DOMElement $table): string
    {
        $rows = [];
        foreach ($this->directRows($table) as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $text = trim(preg_replace('/\s+/', ' ', $this->childrenToMarkdown($cell)));
                    $cells[] = str_replace('|', '\\|', $text);
                }
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        if (!$rows) {
            return '';
        }

        $width = max(array_map('count', $rows));
        $pad = static function (array $row) use ($width) {
            return array_pad(array_slice($row, 0, $width), $width, '');
        };

        $out = '| ' . implode(' | ', $pad($rows[0])) . " |\n";
        $out .= '| ' . implode(' | ', array_fill(0, $width, '---')) . " |\n";
        foreach (array_slice($rows, 1) as $row) {
            $out .= '| ' . implode(' | ', $pad($row)) . " |\n";
        }

        return rtrim($out, "\n");
    }

    /**
     * Only this table's own rows - direct <tr> children, or <tr> inside a direct <thead>/<tbody>/<tfoot>
     * child. A plain getElementsByTagName('tr') also matches rows of any table nested inside a cell, which
     * would convert a nested table's rows twice: once inline within the cell, once again as if they were
     * rows of the outer table.
     */
    private function directRows(DOMElement $table): array
    {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $grandchild) {
                    if ($grandchild instanceof DOMElement && strtolower($grandchild->tagName) === 'tr') {
                        $rows[] = $grandchild;
                    }
                }
            }
        }

        return $rows;
    }

    /** A fence of backticks long enough that it can't be closed early by backticks already in $code. */
    private function fence(string $code): string
    {
        $longest = 2;
        if (preg_match_all('/`+/', $code, $matches)) {
            foreach ($matches[0] as $run) {
                $longest = max($longest, strlen($run));
            }
        }

        return str_repeat('`', $longest + 1);
    }

    /** Only http(s)/mailto/tel/sms/relative/fragment URLs are surfaced as links or images; the rest is dropped. */
    private function isSafeUrl(string $url): bool
    {
        if ($url === '' || $url[0] === '#' || $url[0] === '/' || $url[0] === '?') {
            return true;
        }
        if (strpos($url, '//') === 0) {
            return true; // protocol-relative (inherits https)
        }
        if (!preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $m)) {
            return true; // no scheme at all - relative path
        }

        return in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel', 'sms'], true);
    }

    /** Wraps a URL containing spaces/parentheses in angle brackets, the Markdown-standard escape for those. */
    private function escapeUrl(string $url): string
    {
        if (preg_match('/[\s()]/', $url) !== 1) {
            return $url;
        }

        return '<' . str_replace(['<', '>'], ['%3C', '%3E'], $url) . '>';
    }

    private function absoluteUrl(string $url): string
    {
        if ($url === '' || $url[0] === '#') {
            return $url;
        }
        if (strpos($url, '//') === 0) {
            return 'https:' . $url;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            return $url; // already has an explicit scheme (http, https, mailto, tel, ...)
        }

        return $this->resolveRelative($this->baseUrl ?? ('https://' . Tools::getShopDomainSsl() . '/'), $url);
    }

    /** Resolves a relative URL (path, ?query, or fragment) against the page it actually appeared on. */
    private function resolveRelative(string $base, string $relative): string
    {
        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '/';

        if ($relative[0] === '?') {
            return $scheme . '://' . $host . $path . $relative;
        }
        if ($relative[0] === '/') {
            return $scheme . '://' . $host . $relative;
        }
        $dir = substr($path, 0, strrpos($path, '/') + 1) ?: '/';

        return $scheme . '://' . $host . $dir . $relative;
    }

    /* ------------------------------------------------------------------ */
    /* Back office                                                          */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('submitKcmMarkdown')) {
            Configuration::updateValue(self::ENABLED, Tools::getValue(self::ENABLED) === 'yes' ? 'yes' : 'no');
            Configuration::updateValue(self::ON_CHECKOUT, Tools::getValue(self::ON_CHECKOUT) === 'yes' ? 'yes' : 'no');
            $out .= $this->displayConfirmation($this->trans('Settings updated', [], 'Admin.Notifications.Success'));
        }

        return $out . $this->renderForm();
    }

    private function renderForm(): string
    {
        $yesNo = [
            ['id' => 'yes', 'value' => 'yes', 'label' => $this->trans('Yes', [], 'Admin.Global')],
            ['id' => 'no', 'value' => 'no', 'label' => $this->trans('No', [], 'Admin.Global')],
        ];
        $fields = [
            'form' => [
                'legend' => ['title' => $this->displayName, 'icon' => 'icon-cogs'],
                'input' => [
                    ['type' => 'switch', 'label' => $this->trans('Serve Markdown to agents', [], 'Modules.Kcmmarkdown.Admin'), 'name' => self::ENABLED,
                        'desc' => $this->trans('When a request\'s Accept header asks for text/markdown, serve a Markdown rendering of the page instead of full HTML.', [], 'Modules.Kcmmarkdown.Admin'),
                        'values' => $yesNo],
                    ['type' => 'switch', 'label' => $this->trans('Also on checkout and account pages', [], 'Modules.Kcmmarkdown.Admin'), 'name' => self::ON_CHECKOUT,
                        'desc' => $this->trans('Off by default: cart, checkout, login, address and account pages are not content and are left as HTML even when Markdown is requested.', [], 'Modules.Kcmmarkdown.Admin'),
                        'values' => $yesNo],
                ],
                'submit' => ['title' => $this->trans('Save', [], 'Admin.Actions')],
            ],
        ];
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->submit_action = 'submitKcmMarkdown';
        $helper->fields_value = [
            self::ENABLED => Configuration::get(self::ENABLED),
            self::ON_CHECKOUT => Configuration::get(self::ON_CHECKOUT),
        ];

        return $helper->generateForm([$fields]);
    }
}
