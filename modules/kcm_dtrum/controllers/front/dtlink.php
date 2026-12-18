<?php
/**
 * Endpoint: /index.php?fc=module&module=kcm_dtrum&controller=dtlink&id_cart=…
 * Looks up the Dynatrace session URL for one cart id. Read from the admin Cart view page's own
 * JavaScript; not customer data (no name, email or order contents), just an opaque diagnostics link,
 * so it is not gated behind an admin token.
 */
class Kcm_DtrumDtlinkModuleFrontController extends ModuleFrontController
{
    /** @var Kcm_Dtrum */
    public $module;

    public function init()
    {
        parent::init();
        $idCart = (int) Tools::getValue('id_cart');
        $url = null;
        try {
            $url = $this->module->getDynatraceLink($idCart);
        } catch (\Throwable $e) {
            // best effort: the card just stays hidden on the admin page
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['url' => $url]);
        exit;
    }
}
