<?php
/**
 * Publishes a .well-known/acp.json discovery document for AI shopping agents.
 *
 * There is no official discovery-document format in the real Agentic Commerce Protocol (ACP, developed by
 * OpenAI and Stripe, see https://agenticcommerce.dev) - its own spec explicitly rules out a discovery
 * mechanism (capabilities are only exchanged per checkout session). The schema served here instead matches
 * what third-party "agent readiness" scanners (e.g. isitagentready.com) check for under the ACP name.
 *
 * To avoid publishing a document that overclaims, `capabilities.services` only ever lists services this
 * module actually implements - currently just `product_search`, a real read-only endpoint. It never lists
 * `checkout`: this shop has no real ACP checkout-session API, and advertising one would mislead any agent
 * that tried to use it.
 *
 * The JSON is written as a plain static file directly under the web root (not served through a module
 * front controller), since /.well-known/... is outside PrestaShop's own routing and a static file is the
 * simplest way to guarantee the exact path serves with a plain 200 and no PHP/router involved.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Kcm_Acp extends Module
{
    const WELL_KNOWN_PATH = '/.well-known/acp.json';
    const DOCUMENT_VERSION = '2026-12-21'; // bump this (YYYY-MM-DD) whenever the discovery document's own content changes

    public function __construct()
    {
        $this->name = 'kcm_acp';
        $this->tab = 'market_place';
        $this->version = '1.0.0';
        $this->author = 'StefanPostma';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.2.1'];
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->trans('Agentic Commerce discovery', [], 'Modules.Kcmacp.Admin');
        $this->description = $this->trans('Publishes a .well-known/acp.json discovery document and a read-only product search endpoint for AI shopping agents.', [], 'Modules.Kcmacp.Admin');
    }

    public function install()
    {
        return parent::install() && $this->writeDiscoveryDocument();
    }

    public function uninstall()
    {
        @unlink(_PS_ROOT_DIR_ . self::WELL_KNOWN_PATH);

        return parent::uninstall();
    }

    /** Regenerates the static discovery file. Safe to call again any time (e.g. after a domain change). */
    public function writeDiscoveryDocument(): bool
    {
        $domain = 'https://' . Tools::getShopDomainSsl();
        $document = [
            'protocol' => [
                'name' => 'acp',
                // Scanners that check this file expect a YYYY-MM-DD date string here (matching the real
                // ACP spec's own dated versioning, e.g. 2026-01-30) rather than a semantic version number.
                // This is the date this discovery document's own content was last revised, not "today".
                'version' => self::DOCUMENT_VERSION,
            ],
            'api_base_url' => $domain . '/module/kcm_acp',
            'transports' => ['https'],
            'capabilities' => [
                // Only services this module genuinely implements - see the file header for why "checkout"
                // is deliberately left out.
                'services' => ['product_search'],
            ],
        ];
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $dir = _PS_ROOT_DIR_ . '/.well-known';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        return @file_put_contents(_PS_ROOT_DIR_ . self::WELL_KNOWN_PATH, $json) !== false;
    }
}
