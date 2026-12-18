<?php
/**
 * Endpoint: /index.php?fc=module&module=kcm_dtrum&controller=track
 * Stores the RUM session id for the CURRENT cart, resolved server-side from the request's own cart
 * context (never from a client-submitted cart id). Best-effort: always answers 204, never blocks the page.
 */
class Kcm_DtrumTrackModuleFrontController extends ModuleFrontController
{
    /** @var Kcm_Dtrum */
    public $module;

    public function init()
    {
        parent::init();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $idCart = (int) (isset($this->context->cart) ? $this->context->cart->id : 0);
            $sessionId = (string) Tools::getValue('session_id');
            if ($idCart > 0 && $sessionId !== '') {
                try {
                    $this->module->storeSession($idCart, $sessionId);
                } catch (\Throwable $e) {
                    // best effort: a DB hiccup here must never surface to the customer
                }
            }
        }
        header('HTTP/1.1 204 No Content');
        exit;
    }
}
