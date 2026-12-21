<?php
/**
 * Read-only product search endpoint: /module/kcm_acp/products?q=...
 * This is the one capability actually listed in .well-known/acp.json ("product_search") - it only ever
 * returns active, publicly visible products, the same ones a normal visitor can already find through the
 * shop's own search box.
 */
class Kcm_AcpProductsModuleFrontController extends ModuleFrontController
{
    public function init()
    {
        parent::init();

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Access-Control-Allow-Origin: *');

        $query = trim((string) Tools::getValue('q'));
        if ($query === '') {
            http_response_code(400);
            echo json_encode(['error' => 'missing required query parameter "q"']);
            exit;
        }

        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $idShop = (int) $this->context->shop->id;
        $currency = Currency::getDefaultCurrency();

        $found = Search::find($idLang, $query, 1, 20, 'position', 'desc', false, true, $this->context);
        $rows = is_array($found) ? ($found['result'] ?? []) : [];

        $items = [];
        foreach ($rows as $row) {
            $idProduct = (int) ($row['id_product'] ?? 0);
            if (!$idProduct) {
                continue;
            }
            $product = new Product($idProduct, false, $idLang, $idShop);
            if (!Validate::isLoadedObject($product) || !$product->active) {
                continue;
            }
            $price = Product::getPriceStatic($idProduct, true, null, 2);
            $qty = StockAvailable::getQuantityAvailableByProduct($idProduct, null, $idShop);
            $items[] = [
                'id' => $idProduct,
                'name' => is_array($product->name) ? (string) reset($product->name) : (string) $product->name,
                'price' => $price,
                'currency' => $currency->iso_code,
                'url' => $this->context->link->getProductLink($product, null, null, null, $idLang, $idShop),
                'availability' => $qty > 0 ? 'in_stock' : (Product::isAvailableWhenOutOfStock((int) $product->out_of_stock) ? 'backorder' : 'out_of_stock'),
            ];
        }

        echo json_encode(['query' => $query, 'results' => $items], JSON_UNESCAPED_SLASHES);
        exit;
    }
}
