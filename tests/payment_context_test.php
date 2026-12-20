<?php
/**
 * Ticket #34 : une requête vers un contrôleur de module qui n'est pas un paiement
 * (mini-panier ps_shoppingcart/ajax) ne doit ni annuler la remise dans le total,
 * ni la retirer du panier.
 *
 * CLI uniquement. Charge la classe du module de CE checkout avant PrestaShop, crée un
 * panier temporaire (produit > 500 EUR), vérifie, puis supprime le panier.
 *
 * Usage : php modules/sj4web_paymentdiscount/tests/payment_context_test.php [racine PrestaShop configurée]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = rtrim($argv[1] ?? 'C:/laragon/www/grandeourse_presta', '/');
$moduleDir = dirname(__DIR__);

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'local.compagniedelagrandeourse.com';
$_SERVER['REQUEST_URI'] = '/';
define('_PS_ADMIN_DIR_', $root . '/adminback');
require $root . '/config/config.inc.php';

if (class_exists('Sj4web_PaymentDiscount', false)) {
    fwrite(STDERR, "Module déjà chargé : impossible de tester le code de ce checkout\n");
    exit(2);
}
require $moduleDir . '/sj4web_paymentdiscount.php';
// Module::coreLoadModule() inclut le fichier sans vérifier la classe : on place l'instance
// de ce checkout dans le cache des modules pour que PrestaShop (hooks compris) la réutilise.
$instances = new ReflectionProperty('Module', '_INSTANCE');
$instances->setAccessible(true);
$cache = $instances->getValue();
$cache['sj4web_paymentdiscount'] = new Sj4web_PaymentDiscount();
$instances->setValue(null, $cache);
require_once $root . '/modules/ps_shoppingcart/controllers/front/ajax.php';
require_once $moduleDir . '/controllers/front/toggle.php';

const PAY5_ID = 30;
const PRODUCT_ID = 3390979;
const COMBINATION_ID = 3393506;

$failures = 0;
function check($label, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($detail !== '' ? " ($detail)" : '') . "\n";
    if (!$ok) {
        ++$failures;
    }
}

function controller($class)
{
    return (new ReflectionClass($class))->newInstanceWithoutConstructor();
}

function setRequest(array $get)
{
    $_GET = $get;
    $_POST = [];
}

function call($module, $method)
{
    $m = new ReflectionMethod($module, $method);
    $m->setAccessible(true);

    return $m->invoke($module);
}

function cartRuleIds(Cart $cart)
{
    Cache::clean('Cart::getCartRules_' . (int) $cart->id . '-*');

    return array_map('intval', array_column(Db::getInstance()->executeS(
        'SELECT id_cart_rule FROM `' . _DB_PREFIX_ . 'cart_cart_rule` WHERE id_cart = ' . (int) $cart->id
    ), 'id_cart_rule'));
}

$ctx = Context::getContext();
$ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
$ctx->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
$ctx->shop = new Shop((int) Configuration::get('PS_SHOP_DEFAULT'));
$ctx->customer = new Customer();
$ctx->cookie = new Cookie('sj4web-test-' . getmypid(), '', time() + 60);
$ctx->controller = controller('CartController');

$module = Module::getInstanceByName('sj4web_paymentdiscount');
check('Classe du module chargée depuis ce checkout', $module instanceof Sj4web_PaymentDiscount && $module->version === '1.4.1', $module ? $module->version : 'absent');

$idCart = null;
try {
    $cart = new Cart();
    $cart->id_currency = (int) $ctx->currency->id;
    $cart->id_lang = (int) $ctx->language->id;
    $cart->id_shop = (int) $ctx->shop->id;
    $cart->id_shop_group = (int) $ctx->shop->id_shop_group;
    $cart->add();
    $idCart = (int) $cart->id;
    $ctx->cart = $cart;
    setRequest(['controller' => 'cart']);
    $cart->updateQty(1, PRODUCT_ID, COMBINATION_ID);
    call($module, 'syncVoucher');
    $full = (float) $cart->getOrderTotal(true, Cart::ONLY_PRODUCTS);
    $discounted = round($full - (float) $cart->getOrderTotal(true, Cart::ONLY_DISCOUNTS), 2);
    echo "Panier de test $idCart, produits TTC $full\n";
    check('Page panier : PAY5 ajouté', in_array(PAY5_ID, cartRuleIds($cart), true), implode(',', cartRuleIds($cart)));

    // --- Mini-panier : /module/ps_shoppingcart/ajax ---
    $ctx->controller = controller('Ps_ShoppingcartAjaxModuleFrontController');
    setRequest(['fc' => 'module', 'module' => 'ps_shoppingcart', 'controller' => 'ajax', 'action' => 'add-to-cart']);
    check('Mini-panier : pas un contexte de paiement', call($module, 'isInPaymentContext') === false);
    check('Mini-panier : aucun module de paiement détecté', call($module, 'getCurrentPaymentModule') === null, var_export(call($module, 'getCurrentPaymentModule'), true));
    $both = round((float) $cart->getOrderTotal(true, Cart::BOTH_WITHOUT_SHIPPING), 2);
    check('Mini-panier : total = produits - remise', abs($both - $discounted) < 0.01, "$both / attendu $discounted");
    $cart->update();
    check('Mini-panier : PAY5 toujours là après Cart::update()', in_array(PAY5_ID, cartRuleIds($cart), true), implode(',', cartRuleIds($cart)));

    // --- Autre contrôleur de module quelconque (fc=module seul) ---
    $ctx->controller = controller('CartController');
    setRequest(['fc' => 'module', 'module' => 'sj4web_paymentdiscount', 'controller' => 'x']);
    check('module=sj4web_paymentdiscount (pas un paiement) ignoré', call($module, 'getCurrentPaymentModule') === null);

    // --- Attaques sur le paramètre module ---
    foreach (['../../config/settings.inc', 'ps_wirepayment\' OR 1=1', str_repeat('a', 5000), 'Cart', 'PaymentModule'] as $evil) {
        setRequest(['module' => $evil]);
        check('module=' . substr($evil, 0, 30) . ' refusé', call($module, 'getCurrentPaymentModule') === null && call($module, 'isInPaymentContext') === false);
    }

    // --- Vrai module de paiement autorisé : toujours détecté ---
    setRequest(['fc' => 'module', 'module' => 'ps_wirepayment', 'controller' => 'validation']);
    check('module=ps_wirepayment détecté comme paiement', call($module, 'getCurrentPaymentModule') === 'ps_wirepayment' && call($module, 'isInPaymentContext') === true);
    check('ps_wirepayment autorisé', call($module, 'getCurrentPaymentModule') && (new ReflectionMethod($module, 'isPaymentAllowed'))->invoke($module, 'ps_wirepayment') === true);

    // --- Cookie de choix de paiement lié au panier ---
    $ctx->controller = controller('OrderController');
    setRequest(['controller' => 'order']);
    $ctx->cookie->payment_module = 'payplug:oney_x3_without_fees';
    $ctx->cookie->payment_module_cart = $idCart + 1; // choix fait sur un autre panier
    check('Cookie d\'un autre panier ignoré', call($module, 'getCurrentPaymentModule') === null);
    unset($ctx->cookie->payment_module_cart); // ancien cookie sans panier (avant 1.4.1)
    check('Cookie sans panier ignoré', call($module, 'getCurrentPaymentModule') === null);
    $ctx->cookie->payment_module_cart = $idCart;
    check('Cookie du panier courant pris en compte', call($module, 'getCurrentPaymentModule') === 'payplug:oney_x3_without_fees');

    // --- Contrôleur toggle : contexte de paiement, lit le cookie ---
    $ctx->controller = controller('Sj4web_PaymentDiscountToggleModuleFrontController');
    setRequest(['fc' => 'module', 'module' => 'sj4web_paymentdiscount', 'controller' => 'toggle']);
    check('Toggle : contexte de paiement', call($module, 'isInPaymentContext') === true);
    check('Toggle : lit le cookie', call($module, 'getCurrentPaymentModule') === 'payplug:oney_x3_without_fees');
    call($module, 'syncVoucher');
    check('Toggle + Oney (non autorisé) : PAY5 retiré', !in_array(PAY5_ID, cartRuleIds($cart), true), implode(',', cartRuleIds($cart)));
    $ctx->cookie->payment_module = 'payplug:standard';
    call($module, 'syncVoucher');
    check('Toggle + carte (payplug:standard) : PAY5 remis', in_array(PAY5_ID, cartRuleIds($cart), true), implode(',', cartRuleIds($cart)));
    $ctx->cookie->payment_module = 'ps_wirepayment';
    call($module, 'syncVoucher');
    check('Toggle + virement : PAY5 gardé', in_array(PAY5_ID, cartRuleIds($cart), true));

    // --- Panier sous le seuil : pas de PAY5 ---
    $ctx->controller = controller('CartController');
    setRequest(['controller' => 'cart']);
    $cart->updateQty(1, PRODUCT_ID, COMBINATION_ID, false, 'down');
    $small = 'panier vidé';
    call($module, 'syncVoucher');
    if ((float) $cart->getOrderTotal(true, Cart::ONLY_PRODUCTS) < 500) {
        check('Panier < 500 EUR : PAY5 absent', !in_array(PAY5_ID, cartRuleIds($cart), true), $small);
    } else {
        echo "  SKIP Panier < 500 EUR : panier encore au-dessus du seuil ($small)\n";
    }
} catch (Throwable $e) {
    check('Exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($idCart) {
        Db::getInstance()->delete('cart_cart_rule', 'id_cart = ' . $idCart);
        (new Cart($idCart))->delete();
        echo "Nettoyage : panier $idCart supprimé\n";
    }
}

echo $failures === 0 ? "TOUS LES TESTS PASSENT\n" : "$failures ÉCHEC(S)\n";
exit($failures === 0 ? 0 : 1);
