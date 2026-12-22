<?php
/**
 * Adds a Content-Signal line to robots.txt (see https://contentsignals.org/), declaring whether automated
 * systems may train on this site's content (ai-train), index it for search (search), or use it live to
 * answer a user's question (ai-input).
 *
 * This is not part of the robots.txt standard or honoured by every crawler - treat it the same way as the
 * standard says to treat Disallow: a signal of intent, not an access control. PrestaShop regenerates
 * robots.txt on various back-office actions, so the line is written through the core's own extension point
 * (`actionAdminMetaAfterWriteRobotsFile`, which hands modules the open file handle right before the Sitemap
 * section is closed) rather than by editing the generated file directly - a direct edit would simply be
 * overwritten on the next regeneration.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Kcm_Contentsignals extends Module
{
    const AI_TRAIN = 'KCM_CS_AI_TRAIN';
    const SEARCH = 'KCM_CS_SEARCH';
    const AI_INPUT = 'KCM_CS_AI_INPUT';

    public function __construct()
    {
        $this->name = 'kcm_contentsignals';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'StefanPostma';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.2.1'];
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->trans('Content Signals (robots.txt)', [], 'Modules.Kcmcontentsignals.Admin');
        $this->description = $this->trans('Adds a Content-Signal line to robots.txt declaring your preferences for AI training, search indexing and AI-assisted answers.', [], 'Modules.Kcmcontentsignals.Admin');
    }

    public function install()
    {
        return parent::install() && $this->ensureInstalled() && $this->regenerateRobotsFile();
    }

    public function uninstall()
    {
        Configuration::deleteByName(self::AI_TRAIN);
        Configuration::deleteByName(self::SEARCH);
        Configuration::deleteByName(self::AI_INPUT);

        return parent::uninstall() && $this->regenerateRobotsFile();
    }

    /** Idempotent defaults (safe to call again after a partial install). */
    public function ensureInstalled(): bool
    {
        $ok = true;
        if (Configuration::get(self::AI_TRAIN) === false) {
            $ok = Configuration::updateValue(self::AI_TRAIN, 'no') && $ok;
        }
        if (Configuration::get(self::SEARCH) === false) {
            $ok = Configuration::updateValue(self::SEARCH, 'yes') && $ok;
        }
        if (Configuration::get(self::AI_INPUT) === false) {
            $ok = Configuration::updateValue(self::AI_INPUT, 'yes') && $ok;
        }
        if ($this->id && !$this->isRegisteredInHook('actionAdminMetaAfterWriteRobotsFile')) {
            $ok = $this->registerHook('actionAdminMetaAfterWriteRobotsFile') && $ok;
        }

        return $ok;
    }

    /**
     * Fires right before PrestaShop closes robots.txt, after the Sitemap line - appending here (rather than
     * editing the generated file afterwards) survives every future regeneration. The Content-Signal line
     * applies to the file's only `User-agent: *` block (at the very top) under the normal robots.txt rule
     * that a directive belongs to the nearest preceding User-agent line, wherever in the file it appears.
     */
    public function hookActionAdminMetaAfterWriteRobotsFile($params): void
    {
        $handle = $params['write_fd'] ?? null;
        if (!is_resource($handle)) {
            return;
        }
        $line = sprintf(
            'Content-Signal: ai-train=%s, search=%s, ai-input=%s',
            $this->flag(self::AI_TRAIN),
            $this->flag(self::SEARCH),
            $this->flag(self::AI_INPUT)
        );
        fwrite($handle, "\n# Content Signals (https://contentsignals.org/)\n" . $line . "\n");
    }

    private function flag(string $configKey): string
    {
        return Configuration::get($configKey) === 'yes' ? 'yes' : 'no';
    }

    /** robots.txt only reflects a settings change once regenerated. */
    private function regenerateRobotsFile(): bool
    {
        return (bool) Tools::generateRobotsFile(true);
    }

    /* ------------------------------------------------------------------ */
    /* Back office                                                          */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('submitKcmContentSignals')) {
            Configuration::updateValue(self::AI_TRAIN, Tools::getValue(self::AI_TRAIN) === 'yes' ? 'yes' : 'no');
            Configuration::updateValue(self::SEARCH, Tools::getValue(self::SEARCH) === 'yes' ? 'yes' : 'no');
            Configuration::updateValue(self::AI_INPUT, Tools::getValue(self::AI_INPUT) === 'yes' ? 'yes' : 'no');
            $this->regenerateRobotsFile();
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
                    ['type' => 'switch', 'label' => $this->trans('Allow AI training (ai-train)', [], 'Modules.Kcmcontentsignals.Admin'), 'name' => self::AI_TRAIN,
                        'desc' => $this->trans('Whether AI companies may use this content to train their models.', [], 'Modules.Kcmcontentsignals.Admin'),
                        'values' => $yesNo],
                    ['type' => 'switch', 'label' => $this->trans('Allow search indexing (search)', [], 'Modules.Kcmcontentsignals.Admin'), 'name' => self::SEARCH,
                        'desc' => $this->trans('Whether search engines may index this content. Almost always "Yes".', [], 'Modules.Kcmcontentsignals.Admin'),
                        'values' => $yesNo],
                    ['type' => 'switch', 'label' => $this->trans('Allow AI-assisted answers (ai-input)', [], 'Modules.Kcmcontentsignals.Admin'), 'name' => self::AI_INPUT,
                        'desc' => $this->trans('Whether AI assistants (ChatGPT, Claude, shopping agents, ...) may use this content live to answer a user\'s question.', [], 'Modules.Kcmcontentsignals.Admin'),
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
        $helper->submit_action = 'submitKcmContentSignals';
        $helper->fields_value = [
            self::AI_TRAIN => Configuration::get(self::AI_TRAIN),
            self::SEARCH => Configuration::get(self::SEARCH),
            self::AI_INPUT => Configuration::get(self::AI_INPUT),
        ];

        return $helper->generateForm([$fields]);
    }
}
