<?php
/**
 * Links a shopping cart to its Dynatrace RUM session, so the back office cart view can jump straight
 * into the matching session (replay, errors, performance) instead of a blank "no customer information"
 * block for guest/abandoned carts.
 *
 * The RUM session id is read client-side from the OneAgent-injected "dtSN_*" cookie (format
 * "..._sn_{16 hex}_sq_{n}_...", which is exactly PrestaShop's dt.rum.session.id "{16 hex}-{n}") on the
 * cart, one-page checkout and order-confirmation pages only, and posted to this module's own front
 * controller, which resolves the current cart from the request itself (never trusts a client-submitted
 * cart id). The admin Cart view page has no hook, so the extra block is added via the documented
 * module-level Twig override (views/PrestaShop/...), not by editing any core file; the override only
 * does plain Twig property access (cartView.cartId) and a small inline script that fetches the link
 * from this module's own front controller - no Symfony service registration, which in PS9 risks
 * breaking the whole admin container if a module class is not yet loaded when it compiles.
 *
 * Needs a Dynatrace RUM agent already active on the storefront, with cookie persistence enabled in its
 * app configuration (the agent otherwise keeps the session id in localStorage, which this module does
 * not read). Set your own Dynatrace environment URL under Modules once installed - nothing else to
 * configure.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Kcm_Dtrum extends Module
{
    const ENV_URL = 'KCM_DTRUM_ENV_URL';
    const TABLE = 'kcm_dtrum_cart';
    const SESSION_ID_PATTERN = '/^[0-9a-f]{16}-\d{1,6}$/';

    public function __construct()
    {
        $this->name = 'kcm_dtrum';
        $this->tab = 'administration';
        $this->version = '1.1.0';
        $this->author = 'StefanPostma';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => '9.2.1'];
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->trans('Dynatrace cart link', [], 'Modules.Kcmdtrum.Admin');
        $this->description = $this->trans('Links a shopping cart to its Dynatrace RUM session, shown on the cart back office page.', [], 'Modules.Kcmdtrum.Admin');
    }

    public function install()
    {
        $ok = parent::install();
        $ok = $this->ensureInstalled() && $ok;

        return $ok;
    }

    /** Idempotent defaults (safe to call again after a partial install): table, setting, hook. */
    public function ensureInstalled(): bool
    {
        $ok = $this->createTable();
        if (Configuration::get(self::ENV_URL) === false) {
            $ok = Configuration::updateValue(self::ENV_URL, '') && $ok; // each shop has its own Dynatrace tenant: set on the settings page
        }
        if ($this->id && !$this->isRegisteredInHook('displayBeforeBodyClosingTag')) {
            $ok = $this->registerHook('displayBeforeBodyClosingTag') && $ok;
        }

        return $ok;
    }

    private function createTable(): bool
    {
        return Db::getInstance()->execute('
            CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
                `id_cart` INT UNSIGNED NOT NULL,
                `rum_session_id` VARCHAR(32) NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_cart`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    public function uninstall()
    {
        Configuration::deleteByName(self::ENV_URL);
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE . '`');

        return parent::uninstall();
    }

    /** Stores (or refreshes) the RUM session id for a cart; called by the front controller only. */
    public function storeSession(int $idCart, string $sessionId): bool
    {
        if ($idCart <= 0 || !preg_match(self::SESSION_ID_PATTERN, $sessionId)) {
            return false;
        }

        return Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . self::TABLE . '` (id_cart, rum_session_id, date_upd) VALUES ('
            . (int) $idCart . ', \'' . pSQL($sessionId) . '\', NOW())'
            . ' ON DUPLICATE KEY UPDATE rum_session_id = VALUES(rum_session_id), date_upd = VALUES(date_upd)'
        );
    }

    /** Dynatrace session URL for a cart, or null when no session was ever captured for it. */
    public function getDynatraceLink(int $idCart): ?string
    {
        if ($idCart <= 0) {
            return null;
        }
        $sessionId = Db::getInstance()->getValue(
            'SELECT rum_session_id FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_cart = ' . (int) $idCart
        );
        if (!$sessionId || !preg_match(self::SESSION_ID_PATTERN, $sessionId)) {
            return null;
        }
        $env = rtrim((string) Configuration::get(self::ENV_URL), '/');
        if (!preg_match('#^https://[a-z0-9.-]+$#i', $env)) {
            return null; // misconfigured setting: never build a relative or javascript: link
        }
        $payload = json_encode(['dt.rum.session.id' => $sessionId], JSON_UNESCAPED_SLASHES);

        return $env . '/ui/intent/dynatrace.users.sessions/session-details-from-event#' . rawurlencode($payload);
    }

    /** Only on the pages relevant to an abandoned-cart investigation: cart, one-page checkout, confirmation. */
    public function hookDisplayBeforeBodyClosingTag($params)
    {
        $controller = $this->context->controller;
        if (!($controller instanceof CartController || $controller instanceof OrderController || $controller instanceof OrderConfirmationController)) {
            return '';
        }
        $this->context->smarty->assign([
            'kcm_dtrum_track_url' => json_encode($this->context->link->getModuleLink($this->name, 'track', [], true), JSON_UNESCAPED_SLASHES),
        ]);

        return $this->fetch('module:' . $this->name . '/views/templates/hook/track.tpl');
    }

    /* ------------------------------------------------------------------ */
    /* Back office                                                          */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('submitKcmDtrum')) {
            $env = rtrim(trim((string) Tools::getValue(self::ENV_URL)), '/');
            if ($env !== '' && !preg_match('#^https://[a-z0-9.-]+$#i', $env)) {
                $out .= $this->displayError($this->trans('Environment URL must look like https://abc12345.apps.dynatrace.com (no path, no trailing slash).', [], 'Modules.Kcmdtrum.Admin'));
            } else {
                Configuration::updateValue(self::ENV_URL, $env);
                $out .= $this->displayConfirmation($this->trans('Settings updated', [], 'Admin.Notifications.Success'));
            }
        }

        return $out . $this->renderForm();
    }

    private function renderForm(): string
    {
        $fields = [
            'form' => [
                'legend' => ['title' => $this->displayName, 'icon' => 'icon-cogs'],
                'input' => [
                    ['type' => 'text', 'label' => $this->trans('Dynatrace environment URL', [], 'Modules.Kcmdtrum.Admin'), 'name' => self::ENV_URL, 'class' => 'fixed-width-xxl',
                        'desc' => $this->trans('The base URL of your Dynatrace environment, e.g. https://abc12345.apps.dynatrace.com (the same one you use to log in). Needs a Dynatrace RUM agent already active on this shop, with cookie persistence enabled in its app configuration.', [], 'Modules.Kcmdtrum.Admin')],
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
        $helper->submit_action = 'submitKcmDtrum';
        $helper->fields_value = [self::ENV_URL => Configuration::get(self::ENV_URL)];

        return $helper->generateForm([$fields]);
    }
}
