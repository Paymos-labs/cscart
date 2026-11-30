<?php

declare(strict_types=1);

defined('BOOTSTRAP') or die('Access denied');

require_once __DIR__ . '/../src/Autoloader.php';
\PaymosCsCart\Autoloader::register();

if (defined('PAYMENT_NOTIFICATION')) {
    // The explicit `mode` from the URL wins over CS-Cart's own $mode. The webhook
    // address this add-on registers with Paymos is
    // `dispatch=payment_notification.notify&payment=paymos&mode=webhook`, and CS-Cart
    // sets $mode from the dispatch — to `notify`. Reading $mode first therefore
    // rejected EVERY delivery with "Invalid callback mode" (400), so Paymos retried
    // forever and no order ever completed.
    $callbackMode = isset($_REQUEST['mode']) && is_scalar($_REQUEST['mode']) && trim((string) $_REQUEST['mode']) !== ''
        ? trim((string) $_REQUEST['mode'])
        : (isset($mode) && is_scalar($mode) ? trim((string) $mode) : '');

    if (in_array($callbackMode, array('return', 'cancel'), true)) {
        $authData = isset($auth) && is_array($auth) ? $auth : array();
        if (class_exists('Tygh\\Tygh') && isset(\Tygh\Tygh::$app['session'])
            && (\Tygh\Tygh::$app['session'] instanceof \ArrayAccess || is_array(\Tygh\Tygh::$app['session']))) {
            $sessionRef = &\Tygh\Tygh::$app['session'];
        } elseif (isset($_SESSION) && is_array($_SESSION)) {
            $sessionRef = &$_SESSION;
        } else {
            $emptySession = array();
            $sessionRef = &$emptySession;
        }
        \PaymosCsCart\ReturnFlow::handle($callbackMode, $_REQUEST, $sessionRef, $authData);
        exit;
    }

    $requestMethod = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
        ? strtoupper($_SERVER['REQUEST_METHOD'])
        : 'GET';
    if ($callbackMode === 'webhook' && $requestMethod !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo 'Method Not Allowed';
        exit;
    }

    $raw = file_get_contents('php://input');
    $rawBody = is_string($raw) ? $raw : '';
    $signature = \PaymosCsCart\WebhookProcessor::resolveSignatureHeader($_SERVER);

    // Never trust $_REQUEST['order_id'] or unverified JSON on the webhook path.
    // Use $processor_data only if CS-Cart already loaded a verified Paymos
    // processor; otherwise WebhookProcessor resolves it AFTER HMAC verification.
    $processorParams = array();
    if (isset($processor_data) && is_array($processor_data)
        && ($processor_data['processor_script'] ?? '') === 'paymos.php'
        && ($processor_data['addon'] ?? '') === 'paymos'
        && isset($processor_data['processor_params'])
        && is_array($processor_data['processor_params'])) {
        $processorParams = $processor_data['processor_params'];
    }

    $result = (new \PaymosCsCart\WebhookProcessor(
        new \PaymosCsCart\CsCartAdapter(),
        new \PaymosCsCart\InvoiceStore(),
        new \PaymosCsCart\EventStore()
    ))->handleMode($callbackMode, $rawBody, $signature, $processorParams);

    http_response_code($result->statusCode());
    echo $result->body();
    exit;
}

try {
    $processorParams = isset($processor_data['processor_params']) && is_array($processor_data['processor_params'])
        ? $processor_data['processor_params']
        : array();

    $orderArray = isset($order_info) && is_array($order_info) ? $order_info : array();
    $result = (new \PaymosCsCart\CheckoutProcessor(new \PaymosCsCart\InvoiceStore()))
        ->start($order_id, $orderArray, $processorParams);

    if (($result['already_paid'] ?? '0') === '1') {
        if (function_exists('fn_order_placement_routines')) {
            fn_order_placement_routines('route', (int) $order_id);
        } elseif (function_exists('fn_redirect')) {
            fn_redirect('checkout.complete?order_id=' . (int) $order_id);
        }
        exit;
    }

    if (class_exists('Tygh\\Tygh') && isset(\Tygh\Tygh::$app['session'])
        && (\Tygh\Tygh::$app['session'] instanceof \ArrayAccess || is_array(\Tygh\Tygh::$app['session']))) {
        $sessionRef = &\Tygh\Tygh::$app['session'];
        \PaymosCsCart\ReturnFlow::rememberOrder($sessionRef, (int) $order_id);
    } elseif (isset($_SESSION) && is_array($_SESSION)) {
        \PaymosCsCart\ReturnFlow::rememberOrder($_SESSION, (int) $order_id);
    }

    $hasExistingTx = isset($orderArray['payment_info']['transaction_id'])
        && is_scalar($orderArray['payment_info']['transaction_id'])
        && trim((string) $orderArray['payment_info']['transaction_id']) !== '';

    if ((($result['reused'] ?? '0') !== '1' || !$hasExistingTx) && function_exists('fn_update_order_payment_info')) {
        $config = \PaymosCsCart\Config::fromProcessorParams($processorParams);
        $pp_response = array(
            'order_status' => $config->status('pending'),
            'reason_text' => 'Awaiting Paymos payment. Invoice: ' . $result['invoice_id'],
            'transaction_id' => $result['invoice_id'],
        );
        fn_update_order_payment_info((int) $order_id, $pp_response);
    }

    fn_redirect($result['payment_url'], true);
} catch (\Paymos\Plugin\InvoiceReplacementBlockedException $e) {
    // The order's previous Paymos invoice may still be paid (BUG-166): no second
    // invoice was cut. Put the reason on the order for the merchant to review;
    // the buyer is asked to contact the store, not to pay again (BUG-181).
    (new \PaymosCsCart\CsCartAdapter())->log('Paymos CS-Cart invoice was not replaced.', array('order_id' => (int) $order_id, 'manual_review' => $e->result()->summary()));
    if (function_exists('fn_update_order_payment_info')) {
        fn_update_order_payment_info((int) $order_id, array(
            'reason_text' => \PaymosCsCart\CheckoutNotice::manualReviewReason($e),
        ));
    }
    if (function_exists('fn_set_notification')) {
        fn_set_notification('E', __('error'), \PaymosCsCart\CheckoutNotice::text($e));
    }
    if (function_exists('fn_redirect')) {
        fn_redirect('checkout.checkout');
    }
} catch (\Throwable $e) {
    // The buyer reads a generic line; the cause is for the merchant (BUG-188).
    (new \PaymosCsCart\CsCartAdapter())->log('Paymos CS-Cart checkout failed.', array('order_id' => (int) $order_id, 'error' => $e->getMessage()));
    if (function_exists('fn_set_notification')) {
        fn_set_notification('E', __('error'), \PaymosCsCart\CheckoutNotice::text($e));
    }
    if (function_exists('fn_redirect')) {
        fn_redirect('checkout.checkout');
    }
}

exit;
