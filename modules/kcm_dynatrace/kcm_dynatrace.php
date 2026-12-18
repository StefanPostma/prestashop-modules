<?php
/**
 * Injects a Dynatrace RUM (Real User Monitoring) JavaScript tag as early as possible in <head>, via the
 * displayAfterTitleTag hook - which fires right after <title>, before meta/canonical/hreflang/JSON-LD/Open
 * Graph tags, favicon links, stylesheets and head JS. That is earlier than the usual displayHeader hook
 * (which only fires after stylesheets and head JS), so page-load timing stays as accurate as when the tag
 * was hand-placed directly in the theme.
 *
 * Keeping this in a module instead of the theme means it survives a theme update/replacement, and the
 * script URL becomes a normal back-office setting instead of something only found by reading theme source.
 *
 * Setup: in Dynatrace, go to Experience Vitals > Overview > Web > (your web application) > Settings tab >
 * Manual insertion > JavaScript tag section, and paste the whole <script> tag shown there into this
 * module's settings (or just its src URL - either is accepted).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Kcm_Dynatrace extends Module
{
    const SCRIPT_URL = 'KCM_DYNATRACE_SCRIPT_URL';

    public function __construct()
    {
        $this->name = 'kcm_dynatrace';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'StefanPostma';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => '9.2.1'];
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->trans('Dynatrace RUM', [], 'Modules.Kcmdynatrace.Admin');
        $this->description = $this->trans('Injects the Dynatrace Real User Monitoring tag as early as possible in the page head.', [], 'Modules.Kcmdynatrace.Admin');
    }

    public function install()
    {
        $ok = parent::install();
        $ok = $this->ensureInstalled() && $ok;

        return $ok;
    }

    /** Idempotent defaults (safe to call again after a partial install). */
    public function ensureInstalled(): bool
    {
        $ok = true;
        if (Configuration::get(self::SCRIPT_URL) === false) {
            $ok = Configuration::updateValue(self::SCRIPT_URL, '') && $ok;
        }
        if ($this->id && !$this->isRegisteredInHook('displayAfterTitleTag')) {
            $ok = $this->registerHook('displayAfterTitleTag') && $ok;
        }

        return $ok;
    }

    public function uninstall()
    {
        Configuration::deleteByName(self::SCRIPT_URL);

        return parent::uninstall();
    }

    public function hookDisplayAfterTitleTag($params)
    {
        $url = (string) Configuration::get(self::SCRIPT_URL);
        if (!preg_match('#^https://\S+$#', $url)) {
            return '';
        }

        return '<script type="text/javascript" src="' . htmlspecialchars($url, ENT_QUOTES) . '" crossorigin="anonymous"></script>';
    }

    /* ------------------------------------------------------------------ */
    /* Back office                                                          */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('submitKcmDynatrace')) {
            $url = $this->extractScriptUrl((string) Tools::getValue(self::SCRIPT_URL));
            if ($url !== '' && !preg_match('#^https://\S+$#', $url)) {
                $out .= $this->displayError($this->trans('Could not find a valid https:// URL in what you pasted.', [], 'Modules.Kcmdynatrace.Admin'));
            } else {
                Configuration::updateValue(self::SCRIPT_URL, $url);
                $out .= $this->displayConfirmation($this->trans('Settings updated', [], 'Admin.Notifications.Success'));
            }
        }

        return $out . $this->renderForm();
    }

    /** Accepts either a bare URL or the whole <script src="..."> tag Dynatrace shows; returns the URL alone. */
    private function extractScriptUrl(string $value): string
    {
        $value = trim($value);
        if (preg_match('#<script[^>]*\ssrc=["\']([^"\']+)["\']#i', $value, $m)) {
            return trim($m[1]);
        }

        return $value;
    }

    private function renderForm(): string
    {
        $fields = [
            'form' => [
                'legend' => ['title' => $this->displayName, 'icon' => 'icon-cogs'],
                'input' => [
                    ['type' => 'textarea', 'label' => $this->trans('RUM script tag', [], 'Modules.Kcmdynatrace.Admin'), 'name' => self::SCRIPT_URL, 'cols' => 80, 'rows' => 2,
                        'desc' => $this->trans('In Dynatrace: Experience Vitals > Overview > Web > (your web application) > Settings tab > Manual insertion > JavaScript tag section. Paste the whole script snippet shown there (or just its web address) - leave empty to disable.', [], 'Modules.Kcmdynatrace.Admin')],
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
        $helper->submit_action = 'submitKcmDynatrace';
        $helper->fields_value = [self::SCRIPT_URL => Configuration::get(self::SCRIPT_URL)];

        return $helper->generateForm([$fields]);
    }
}
