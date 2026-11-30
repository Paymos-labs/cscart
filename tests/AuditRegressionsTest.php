<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Plugin\RefundIntent;
use Paymos\Plugin\VerifiedRefund;
use Paymos\Webhook\InMemoryEventStore;
use PaymosCsCart\Autoloader;
use PaymosCsCart\CheckoutProcessor;
use PaymosCsCart\InMemoryInvoiceStore;
use PaymosCsCart\RefundAdapter;
use PaymosCsCart\RefundIntentStore;
use PaymosCsCart\ReturnFlow;
use PaymosCsCart\WebhookProcessor;

function cscart_run_php_snippet(string $code): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'paymos_cs_test_');
    if ($tmp === false) {
        throw new RuntimeException('Could not create temporary test script.');
    }
    file_put_contents($tmp, "<?php\ndeclare(strict_types=1);\n" . $code);
    try {
        $output = array();
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1', $output, $exit);
        $joined = implode("\n", $output);
        if ($exit !== 0) {
            throw new RuntimeException("Subprocess failed (exit {$exit}):\n{$joined}");
        }
        return $joined;
    } finally {
        @unlink($tmp);
    }
}

function test_cscart_audit_01_permissions_schemas_restrict_connect_refunds_and_block_vendors()
{
    $schema = array();
    $admin = require PAYMOS_CSCART_ADDON_DIR . 'schemas/permissions/admin.post.php';
    assertSameValue('manage_payments', $admin['paymos']['permissions'] ?? null, 'Default paymos admin permission must be manage_payments.');
    assertSameValue('manage_payments', $admin['paymos']['modes']['connect_start']['permissions'] ?? null, 'connect_start requires manage_payments.');
    assertSameValue('manage_payments', $admin['paymos']['modes']['connect_poll']['permissions'] ?? null, 'connect_poll requires manage_payments.');
    assertSameValue('edit_order', $admin['paymos']['modes']['refunds']['permissions'] ?? null, 'refunds requires edit_order.');
    assertSameValue('edit_order', $admin['paymos']['modes']['refund']['permissions'] ?? null, 'refund requires edit_order.');
    assertSameValue('edit_order', $admin['paymos']['modes']['refund_reconcile']['permissions'] ?? null, 'refund_reconcile requires edit_order.');

    $schema = array();
    $vendor = require PAYMOS_CSCART_ADDON_DIR . 'schemas/permissions/vendor_multivendor.post.php';
    assertSameValue(false, $vendor['controllers']['paymos']['permissions'] ?? null, 'Multi-Vendor vendors must be explicitly blocked from paymos controller.');
}

function test_cscart_audit_02_real_adapter_handles_confirming_to_paid_after_single_use_type_s_and_note_payment()
{
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $output = cscart_run_php_snippet(<<<PHP
require {$bootstrap};

// Realistic CS-Cart single-use ?:order_data.type = 'S' model.
\$GLOBALS['cs_sessions'] = array(42 => true, 100 => true);
\$GLOBALS['cs_orders'] = array(
    42 => cscart_order(array('order_id' => 42, 'status' => 'N', 'payment_id' => 9)),
    100 => cscart_order(array('order_id' => 100, 'status' => 'T', 'is_parent_order' => 'Y', 'payment_id' => 9)),
    101 => cscart_order(array('order_id' => 101, 'status' => 'N', 'parent_order_id' => 100, 'payment_id' => 9)),
    102 => cscart_order(array('order_id' => 102, 'status' => 'N', 'parent_order_id' => 100, 'payment_id' => 9)),
    77 => cscart_order(array('order_id' => 77, 'status' => 'O', 'payment_id' => 10)),
);
\$GLOBALS['cs_calls'] = array();

function db_get_field(\$sql, ...\$args) {
    if (strpos(\$sql, "FROM ?:order_data WHERE order_id = ?i AND type = 'S'") !== false) {
        return !empty(\$GLOBALS['cs_sessions'][(int) \$args[0]]) ? (int) \$args[0] : '';
    }
    return '';
}
function db_get_array(\$sql, ...\$args) {
    if (strpos(\$sql, 'FROM ?:orders WHERE parent_order_id = ?i') !== false) {
        \$pid = (int) \$args[0];
        \$out = array();
        foreach (\$GLOBALS['cs_orders'] as \$o) {
            if ((int) (\$o['parent_order_id'] ?? 0) === \$pid) {
                \$out[] = array('order_id' => \$o['order_id'], 'status' => \$o['status'], 'parent_order_id' => \$pid);
            }
        }
        return \$out;
    }
    return array();
}
function fn_get_order_info(\$orderId) {
    return \$GLOBALS['cs_orders'][(int) \$orderId] ?? array();
}
function fn_get_processor_data(\$paymentId) {
    if ((int) \$paymentId === 9) {
        return array('processor_script' => 'paymos.php', 'addon' => 'paymos', 'processor_params' => array('paid_status' => 'X'));
    }
    return array('processor_script' => 'stripe.php', 'addon' => 'stripe', 'processor_params' => array('paid_status' => 'Z'));
}
function fn_get_notification_rules(\$params, \$disable) {
    return array('C' => true, 'A' => true);
}
function fn_update_order_payment_info(\$orderId, \$ppResponse) {
    \$GLOBALS['cs_calls'][] = array('fn' => 'update_info', 'order_id' => (int) \$orderId, 'response' => \$ppResponse);
}
function fn_change_order_status(\$orderId, \$statusTo, \$statusFrom = '', \$forceNotification = array()) {
    \$GLOBALS['cs_calls'][] = array('fn' => 'change_status', 'order_id' => (int) \$orderId, 'status' => \$statusTo);
    \$GLOBALS['cs_orders'][(int) \$orderId]['status'] = \$statusTo;
}
function fn_finish_payment(\$orderId, \$ppResponse) {
    \$GLOBALS['cs_calls'][] = array('fn' => 'finish_payment', 'order_id' => (int) \$orderId, 'status' => \$ppResponse['order_status'] ?? '');
    // Real CS-Cart fn_finish_payment silently returns if type='S' is absent!
    if (empty(\$GLOBALS['cs_sessions'][(int) \$orderId])) {
        return;
    }
    unset(\$GLOBALS['cs_sessions'][(int) \$orderId]);
    if ((\$GLOBALS['cs_orders'][(int) \$orderId]['is_parent_order'] ?? 'N') === 'Y') {
        foreach (\$GLOBALS['cs_orders'] as &\$o) {
            if ((int) (\$o['parent_order_id'] ?? 0) === (int) \$orderId) {
                \$o['status'] = \$ppResponse['order_status'];
            }
        }
        unset(\$o);
    } else {
        \$GLOBALS['cs_orders'][(int) \$orderId]['status'] = \$ppResponse['order_status'];
    }
}

\$adapter = new PaymosCsCart\\CsCartAdapter();

// 1. First webhook (invoice.confirming -> 'O'): MUST call fn_finish_payment ONLY (no pre-call to update_info).
\$adapter->finishPayment(42, array('order_status' => 'O', 'reason_text' => 'Confirming', 'transaction_id' => '0x1'));
assertSameValue(1, count(\$GLOBALS['cs_calls']), 'First webhook must only call fn_finish_payment.');
assertSameValue('finish_payment', \$GLOBALS['cs_calls'][0]['fn'], 'First webhook uses fn_finish_payment.');
assertSameValue('O', \$GLOBALS['cs_orders'][42]['status'], 'Order moved to confirming O.');
assertFalseValue(isset(\$GLOBALS['cs_sessions'][42]), 'type=S consumed by first webhook.');

// 2. Second webhook (invoice.paid -> 'P'): type='S' is gone, so adapter MUST call update_info + change_status.
\$GLOBALS['cs_calls'] = array();
\$adapter->finishPayment(42, array('order_status' => 'P', 'reason_text' => 'Paid', 'transaction_id' => '0x1'));
assertSameValue(2, count(\$GLOBALS['cs_calls']), 'Second webhook calls update_info and change_status.');
assertSameValue('update_info', \$GLOBALS['cs_calls'][0]['fn'], 'Updates payment info.');
assertSameValue('change_status', \$GLOBALS['cs_calls'][1]['fn'], 'Changes order status directly.');
assertSameValue('P', \$GLOBALS['cs_orders'][42]['status'], 'Order transitions cleanly from O to P.');

// 3. notePayment (paid_late): MUST ONLY call update_info without order_status, never finish_payment/change_status.
\$GLOBALS['cs_calls'] = array();
\$adapter->notePayment(42, array('order_status' => 'F', 'reason_text' => 'Paid late', 'transaction_id' => 'inv_123'));
assertSameValue(1, count(\$GLOBALS['cs_calls']), 'notePayment only calls update_info.');
assertSameValue('update_info', \$GLOBALS['cs_calls'][0]['fn'], 'Only payment info written.');
assertFalseValue(array_key_exists('order_status', \$GLOBALS['cs_calls'][0]['response']), 'order_status stripped from notePayment.');
assertSameValue('P', \$GLOBALS['cs_orders'][42]['status'], 'Order status untouched.');

// 4. Multi-Vendor parent order confirming -> paid after type='S' consumed propagates to both children.
\$adapter->finishPayment(100, array('order_status' => 'O', 'reason_text' => 'Confirming', 'transaction_id' => '0x2'));
assertSameValue('T', \$GLOBALS['cs_orders'][100]['status'], 'Parent order stays T.');
assertSameValue('O', \$GLOBALS['cs_orders'][101]['status'], 'Child 101 confirming.');
assertSameValue('O', \$GLOBALS['cs_orders'][102]['status'], 'Child 102 confirming.');

\$adapter->finishPayment(100, array('order_status' => 'P', 'reason_text' => 'Paid', 'transaction_id' => '0x2'));
assertSameValue('T', \$GLOBALS['cs_orders'][100]['status'], 'Parent order remains T.');
assertSameValue('P', \$GLOBALS['cs_orders'][101]['status'], 'Child 101 transitions to P.');
assertSameValue('P', \$GLOBALS['cs_orders'][102]['status'], 'Child 102 transitions to P.');

// 5. getProcessorParams verifies processor_script === paymos.php && addon === paymos.
assertSameValue(array('paid_status' => 'X'), \$adapter->getProcessorParams(42), 'Paymos order params loaded.');
assertSameValue(array(), \$adapter->getProcessorParams(77), 'Non-Paymos order params ignored.');
echo 'OK_ADAPTER';
PHP);
    assertContainsValue('OK_ADAPTER', $output, 'Real CsCartAdapter tests passed.');
}

function test_cscart_audit_03_webhook_currency_mismatch_without_currency_key_and_missing_total_fail_closed()
{
    cscart_checkout_config_for_renewal();

    // Case 1: Real CS-Cart order has NO 'currency' key; CART_PRIMARY_CURRENCY is USD,
    // snapshot & event are EUR (even with secondary_currency => 'EUR'). Must FAIL CLOSED (400)!
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'EUR',
        'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
    ));
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42] = cscart_order(array('secondary_currency' => 'EUR'));
    assertFalseValue(array_key_exists('currency', $adapter->orders[42]), 'Test double must omit currency key like real CS-Cart.');
    $event = cscart_invoice_event('evt_curr_mismatch', 'invoice.paid', 'paid', array(
        'data' => array('order' => array('currency' => 'EUR')),
    ));
    $processor = new WebhookProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        return cscart_reverse_verification_client('paid', array('order' => array('currency' => 'EUR')));
    });
    $body = json_encode($event);
    $res = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
    assertSameValue(400, $res->statusCode(), 'Currency mismatch against CART_PRIMARY_CURRENCY must fail closed with 400.');
    assertSameValue(0, count($adapter->finished), 'Mismatched currency must not finish payment.');

    // Case 2: Missing/empty 'total' on order must fail closed (400), never falling back to $row['amount'].
    $store2 = new InMemoryInvoiceStore();
    $store2->save(array(
        'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
    ));
    $adapter2 = new FakeCsCartAdapter();
    unset($adapter2->orders[42]['total']);
    $processor2 = new WebhookProcessor($adapter2, $store2, new InMemoryEventStore(), static function () {
        return cscart_reverse_verification_client('paid');
    });
    $body2 = json_encode(cscart_invoice_event('evt_missing_total', 'invoice.paid', 'paid'));
    $res2 = $processor2->handle($body2, cscart_signed_header('whsec_sandbox', $body2, 1709000000), cscart_processor_params(), 1709000000);
    assertSameValue(400, $res2->statusCode(), 'Missing order total must fail closed with 400.');
    assertSameValue(0, count($adapter2->finished), 'Missing total must not finish payment.');
}

function test_cscart_audit_04_refund_database_parameterized_preserves_table_prefix_tokens_in_values()
{
    list($db, $store) = cscart_refund_fixture();

    // Prove the test double genuinely mirrors CS-Cart Connection::process() corruption on unparameterized literals.
    $corrupted = $db->processSql("SELECT * FROM ?:paymos_refund_intent WHERE payload = '{\"note\":\"keep ?:literal\"}'", array());
    assertContainsValue('keep cscart_literal', $corrupted, 'Unparameterized ?: in SQL template must be corrupted by test double.');

    // Prove parameterized ?s preserves ?: and ?s verbatim.
    $safe = $db->processSql('SELECT * FROM ?:paymos_refund_intent WHERE payload = ?s', array('{"note":"keep ?:literal and ?s"}'));
    assertContainsValue('keep ?:literal and ?s', $safe, 'Parameterized ?s must preserve ?: and ?s verbatim.');

    // Full store round-trip with ?: inside stored refund observation payload.
    $wire = array(
        'withdrawal_id' => 'wd_prefix_test',
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'external_order_id' => 'ext?:colon?s',
        'mode' => 'overpayment',
        'status' => 'completed',
        'is_test' => true,
        'amount' => '20',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => 'TAddr?:Keep?i',
        'destination_address' => 'TAddr?:Keep?i',
    );
    $verified = VerifiedRefund::fromApi(
        $wire,
        array('invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'is_test' => true),
        new DateTimeImmutable('@' . $db->clock)
    );
    $store->withPaymentLock('cscart:42', static function () use ($store, $verified): void {
        $store->observeUnbound(42, $verified);
    });
    $savedRows = $store->unboundForPayment('cscart:42');
    assertSameValue(1, count($savedRows), 'Unbound row persisted.');
    $decoded = json_decode($savedRows[0]['payload'], true, 512, JSON_THROW_ON_ERROR);
    assertSameValue('ext?:colon?s', $decoded['external_order_id'], '?: and ?s survive JSON round-trip in external_order_id.');
    assertSameValue('TAddr?:Keep?i', $decoded['first_sender'], '?: and ?i survive JSON round-trip in first_sender.');
}

function test_cscart_audit_05_refund_adapter_supports_cscart_4191_through_422_and_rejects_out_of_range()
{
    foreach (array('4.19.1', '4.20.1', '4.21.0', '4.22.1', '4.22.1.SP1') as $allowedVersion) {
        list($db, $store, $adapter, $http, $native) = cscart_refund_fixture();
        $native->context['version'] = $allowedVersion;
        $intent = $adapter->submit(42, 'full', 'ver-allow-' . str_replace('.', '-', $allowedVersion) . '-001');
        assertSameValue('created', $intent->cashState(), 'CS-Cart ' . $allowedVersion . ' must support refunds.');
    }

    foreach (array('4.18.1', '4.19.0', '5.0.0', '5.0.0-alpha1', '') as $blockedVersion) {
        list($db, $store, $adapter, $http, $native) = cscart_refund_fixture();
        $native->context['version'] = $blockedVersion;
        cscart_refund_expect_error(static function () use ($adapter) {
            $adapter->submit(42, 'full', 'ver-block-token-0001');
        }, 'refund_native_version_unsupported');
    }
}

function test_cscart_audit_06_webhook_entrypoint_headers_method_guard_ignores_request_order_id_and_loads_params_post_hmac()
{
    // 1. Signature header resolution fallbacks.
    assertSameValue('sig_primary', WebhookProcessor::resolveSignatureHeader(
        array('HTTP_X_WEBHOOK_SIGNATURE' => 'sig_primary', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => 'sig_redir'),
        array('x-webhook-signature' => 'sig_hdr')
    ), 'HTTP_X_WEBHOOK_SIGNATURE takes precedence.');
    assertSameValue('sig_redir', WebhookProcessor::resolveSignatureHeader(
        array('REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => 'sig_redir'),
        array('x-webhook-signature' => 'sig_hdr')
    ), 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE fallback works.');
    assertSameValue('sig_hdr', WebhookProcessor::resolveSignatureHeader(
        array(),
        array('x-webhook-signature' => 'sig_hdr')
    ), 'Case-insensitive header map fallback works.');

    // 2. Post-HMAC processor_params resolution inside WebhookProcessor when $processorParams = array().
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
    ));
    $adapter = new FakeCsCartAdapter();
    $adapter->processorParamsByOrder[42] = cscart_processor_params(array('paid_status' => 'X'));
    $processor = new WebhookProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        return cscart_reverse_verification_client('paid');
    });
    $body = json_encode(cscart_invoice_event('evt_post_hmac_params', 'invoice.paid', 'paid'));
    $res = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), array(), 1709000000);
    assertSameValue(200, $res->statusCode(), 'Webhook succeeds with empty initial processorParams.');
    assertSameValue('X', $adapter->finished[0]['response']['order_status'], 'Custom paid_status loaded post-HMAC via getProcessorParams().');

    // 3. Real payments/paymos.php: GET on mode=webhook -> 405; POST with bad sig ignores $_REQUEST['order_id'].
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $paymentScript = var_export(PAYMOS_CSCART_ADDON_DIR . 'payments/paymos.php', true);

    $out405 = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
define('PAYMENT_NOTIFICATION', 'notify');
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_REQUEST = array('mode' => 'webhook');
ob_start();
register_shutdown_function(static function () {
    \$body = ob_get_clean();
    assertSameValue(405, http_response_code(), 'GET webhook must return 405.');
    assertSameValue('Method Not Allowed', \$body, '405 body matches.');
    echo 'OK_405';
});
require {$paymentScript};
PHP);
    assertContainsValue('OK_405', $out405, 'GET mode=webhook returns 405.');

    $out401 = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
define('PAYMENT_NOTIFICATION', 'notify');
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['REDIRECT_HTTP_X_WEBHOOK_SIGNATURE'] = 't=1709000000,v1=deadbeef';
\$_REQUEST = array('mode' => 'webhook', 'order_id' => '999');
\$GLOBALS['order_lookups'] = 0;
function fn_get_order_info(\$id) { \$GLOBALS['order_lookups']++; return array(); }
function fn_get_processor_data(\$id) { \$GLOBALS['order_lookups']++; return array(); }
paymos_cscart_write_generated_config("array('environments' => array('sandbox' => array('webhook_secret' => 'whsec_sandbox')))");
ob_start();
register_shutdown_function(static function () {
    \$body = ob_get_clean();
    assertSameValue(401, http_response_code(), 'Bad signature returns 401.');
    assertSameValue(0, \$GLOBALS['order_lookups'], 'Invalid signature must NEVER query orders using \$_REQUEST[order_id].');
    echo 'OK_401_NO_LOOKUP';
});
require {$paymentScript};
PHP);
    assertContainsValue('OK_401_NO_LOOKUP', $out401, 'Webhook path never trusts $_REQUEST[order_id].');
}

function test_cscart_audit_07_return_and_cancel_modes_are_readonly_and_verify_ownership()
{
    $secret = 'test-return-crypt-key';
    $token = ReturnFlow::signToken(42, $secret);
    assertTrueValue(ReturnFlow::verifyToken(42, $token, $secret), 'Signed return token verifies.');
    assertFalseValue(ReturnFlow::verifyToken(43, $token, $secret), 'Return token is bound to order_id.');

    // Session ownership resolves without order_id param (static project success_url).
    $session = array();
    ReturnFlow::rememberOrder($session, 42);
    assertSameValue(42, ReturnFlow::resolveVerifiedOrderId(array(), $session, array(), null, $secret), 'Session order resolves static return.');

    // Spoofed foreign order_id=999 rejected.
    assertSameValue(0, ReturnFlow::resolveVerifiedOrderId(
        array('order_id' => '999', 'token' => 'bad'),
        $session,
        array('user_id' => 77),
        static function ($id) { return array('order_id' => $id, 'user_id' => 88); },
        $secret
    ), 'Foreign order_id must be rejected.');

    // Valid signed HMAC token authorizes order_id=42 even on a fresh browser session.
    $emptySession = array();
    assertSameValue(42, ReturnFlow::resolveVerifiedOrderId(
        array('order_id' => '42', 'token' => $token),
        $emptySession,
        array(),
        null,
        $secret
    ), 'Valid signed return token authorizes order_id.');

    // Subprocess against real payments/paymos.php for both return and cancel modes.
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $paymentScript = var_export(PAYMOS_CSCART_ADDON_DIR . 'payments/paymos.php', true);
    $out = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
define('PAYMENT_NOTIFICATION', 'return');
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_REQUEST = array('mode' => 'return');
\$_SESSION = array('paymos_pending_order_id' => 42);
\$GLOBALS['routines'] = array();
\$GLOBALS['mutated'] = 0;
function fn_get_order_info(\$id) { return (int) \$id === 42 ? cscart_order(array('order_id' => 42)) : array(); }
function fn_order_placement_routines(\$action, \$orderId = 0) { \$GLOBALS['routines'][] = array(\$action, (int) \$orderId); }
function fn_finish_payment(\$id, \$r) { \$GLOBALS['mutated']++; }
function fn_change_order_status(\$id, \$s) { \$GLOBALS['mutated']++; }
register_shutdown_function(static function () {
    assertSameValue(array(array('route', 42)), \$GLOBALS['routines'], 'return routes verified order.');
    assertSameValue(0, \$GLOBALS['mutated'], 'return is strictly read-only.');
    assertFalseValue(isset(\$_SESSION['paymos_pending_order_id']), 'session pending order cleared.');
    echo 'OK_RETURN';
});
require {$paymentScript};
PHP);
    assertContainsValue('OK_RETURN', $out, 'payments/paymos.php return mode works read-only.');

    $outCancel = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
define('PAYMENT_NOTIFICATION', 'cancel');
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_REQUEST = array('mode' => 'cancel', 'order_id' => '42');
\$_SESSION = array('paymos_pending_order_id' => 42);
\$GLOBALS['routines'] = array();
\$GLOBALS['mutated'] = 0;
function fn_order_placement_routines(\$action, \$orderId = 0) { \$GLOBALS['routines'][] = array(\$action, (int) \$orderId); }
function fn_finish_payment(\$id, \$r) { \$GLOBALS['mutated']++; }
function fn_change_order_status(\$id, \$s) { \$GLOBALS['mutated']++; }
register_shutdown_function(static function () {
    assertSameValue(array(array('checkout_redirect', 0)), \$GLOBALS['routines'], 'cancel redirects to checkout.');
    assertSameValue(0, \$GLOBALS['mutated'], 'cancel is strictly read-only.');
    echo 'OK_CANCEL';
});
require {$paymentScript};
PHP);
    assertContainsValue('OK_CANCEL', $outCancel, 'payments/paymos.php cancel mode works read-only.');
}

function test_cscart_audit_08_multivendor_split_orders_webhook_rollback_and_refund_eligibility()
{
    // 1. Webhook rollback guard protects Multi-Vendor parent order (status='T') whose child orders are paid.
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 100, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_100_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'confirming', 'renew_count' => 0,
    ));
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[100] = cscart_order(array('order_id' => 100, 'status' => 'T', 'is_parent_order' => 'Y'));
    $adapter->childOrdersByParent[100] = array(
        array('order_id' => 101, 'status' => 'P', 'parent_order_id' => 100),
        array('order_id' => 102, 'status' => 'C', 'parent_order_id' => 100),
    );
    $processor = new WebhookProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        return cscart_reverse_verification_client('cancelled', array('order' => array('external_id' => 'cscart_100_0')));
    });
    $body = json_encode(cscart_invoice_event('evt_mv_late_cancel', 'invoice.cancelled', 'cancelled', array(
        'data' => array('order' => array('external_id' => 'cscart_100_0')),
    )));
    $res = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
    assertSameValue(200, $res->statusCode(), 'Late cancel on paid MV parent acks 200.');
    assertSameValue(0, count($adapter->finished), 'Paid MV child orders must NOT be rolled back.');

    // 2. RefundAdapter on Multi-Vendor parent order with all children paid/complete succeeds.
    list($db, $rStore, $rAdapter, $http, $native) = cscart_refund_fixture();
    $native->context['order']['status'] = 'T';
    $native->context['order']['is_parent_order'] = 'Y';
    $native->context['child_orders'] = array(
        array('order_id' => 101, 'status' => 'P'),
        array('order_id' => 102, 'status' => 'C'),
    );
    $intent = $rAdapter->submit(42, 'full', 'mv-parent-refund-ok-01');
    assertSameValue('created', $intent->cashState(), 'MV parent order with all paid/complete children is refundable.');

    // 3. MV parent with one unpaid child fails closed.
    list($db2, $rStore2, $rAdapter2, $http2, $native2) = cscart_refund_fixture();
    $native2->context['order']['status'] = 'T';
    $native2->context['order']['is_parent_order'] = 'Y';
    $native2->context['child_orders'] = array(
        array('order_id' => 101, 'status' => 'P'),
        array('order_id' => 102, 'status' => 'O'),
    );
    cscart_refund_expect_error(static function () use ($rAdapter2) {
        $rAdapter2->submit(42, 'full', 'mv-parent-unpaid-child1');
    }, 'refund_native_payment_changed');

    // 4. MV child order rejected with explicit reason.
    list($db3, $rStore3, $rAdapter3, $http3, $native3) = cscart_refund_fixture();
    $native3->context['order']['parent_order_id'] = 100;
    cscart_refund_expect_error(static function () use ($rAdapter3) {
        $rAdapter3->submit(42, 'full', 'mv-child-order-block-01');
    }, 'refund_multivendor_child_order_unsupported');
}

function test_cscart_audit_10_cron_refunds_defines_account_type_and_drains_multiple_pages()
{
    $cronSource = (string) file_get_contents(PAYMOS_CSCART_ADDON_DIR . 'cron/refunds.php');
    assertContainsValue("define('ACCOUNT_TYPE', 'admin')", $cronSource, 'cron/refunds.php must define ACCOUNT_TYPE before init.php.');
    assertTrueValue(
        strpos($cronSource, "define('ACCOUNT_TYPE', 'admin')") < strpos($cronSource, "init.php"),
        'ACCOUNT_TYPE must be defined BEFORE requiring init.php.'
    );
    assertContainsValue('reconcileDueAll', $cronSource, 'cron/refunds.php must drain all pages when no explicit cursor is given.');

    // Seed 60 due intents (more than one 50-item page) and verify reconcileDueAll drains all 60 across 2 pages.
    list($db, $store, $adapter) = cscart_refund_fixture();
    for ($i = 1; $i <= 60; $i++) {
        $intent = new RefundIntent(array(
            'operation_id' => RefundIntentStore::uuid(),
            'request_token' => 'cron-page-token-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'installation_id' => $store->installationId(),
            'platform' => 'cscart',
            'native_payment_key' => 'cscart:42',
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'environment' => 'sandbox',
            'mode' => 'overpayment',
            'native_identity' => array('order_id' => 42, 'payment_id' => 9, 'company_id' => 3, 'storefront_id' => 2),
        ));
        $store->withPaymentLock('cscart:42', static function () use ($store, $intent): void {
            $store->createIntent($intent);
            // Move into terminal failed so assertNewActionAllowed lets the next fixture intent be created.
            $store->recordState($intent->operationId(), 'failed', 'none', null);
        });
    }

    $summary = $adapter->reconcileDueAll(new DateTimeImmutable('@' . $db->clock), 10);
    assertSameValue(60, count($summary['operations']), 'reconcileDueAll must process all 60 due intents beyond 50.');
    assertSameValue(2, $summary['pages'], '60 intents drain in 2 pages of 50 + 10.');
    assertSameValue(null, $summary['next_cursor'], 'Cursor is null after draining all due items.');
}

function test_cscart_audit_11_17_refund_controller_acl_edit_order_and_operational_redirects()
{
    $controllerSource = (string) file_get_contents(PAYMOS_CSCART_ADDON_DIR . 'controllers/backend/paymos.php');
    assertFalseValue(strpos($controllerSource, "fn_check_permissions('orders', 'update'") !== false, 'Non-existent orders.update route must be removed.');
    assertContainsValue("fn_check_permissions('paymos', \$mode, 'admin'", $controllerSource, 'Refund controller checks paymos permission schema.');
    assertContainsValue("fn_check_user_access(\$userId, 'edit_order')", $controllerSource, 'Refund controller enforces edit_order capability.');

    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $controllerPath = var_export(PAYMOS_CSCART_ADDON_DIR . 'controllers/backend/paymos.php', true);

    // Case 1: Missing edit_order returns CONTROLLER_STATUS_DENIED.
    $deniedOut = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
\$_SERVER['REQUEST_METHOD'] = 'GET';
\$_GET = array('order_id' => '42');
\$mode = 'refunds';
\$auth = array('user_id' => 5, 'user_type' => 'A');
function fn_check_permissions(\$c, \$m, \$a, \$rm = '', \$p = array()) { return true; }
function fn_check_user_access(\$uid, \$perm) { assertSameValue('edit_order', \$perm, 'Checks edit_order'); return false; }
function fn_generate_security_hash() { return 'hash1'; }
function fn_set_notification(\$t, \$title, \$msg) {}
function __(\$k) { return \$k; }
\$res = require {$controllerPath};
assertSameValue(array(CONTROLLER_STATUS_DENIED), \$res, 'Missing edit_order must deny.');
echo 'OK_DENIED';
PHP);
    assertContainsValue('OK_DENIED', $deniedOut, 'Missing edit_order returns CONTROLLER_STATUS_DENIED.');

    // Case 2: Operational error (e.g. refund_payment_busy / DB unavailable) on POST mode=refund
    // redirects back to paymos.refunds?order_id=42 instead of returning CONTROLLER_STATUS_DENIED.
    $redirectOut = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_POST = array('order_id' => '42', 'refund_mode' => 'full', 'request_token' => 'oper-error-token-001', 'security_hash' => 'hash1');
\$mode = 'refund';
\$auth = array('user_id' => 5, 'user_type' => 'A');
\$GLOBALS['notices'] = array();
function fn_check_permissions(\$c, \$m, \$a, \$rm = '', \$p = array()) { return true; }
function fn_check_user_access(\$uid, \$perm) { return true; }
function fn_generate_security_hash() { return 'hash1'; }
function fn_set_notification(\$t, \$title, \$msg) { \$GLOBALS['notices'][] = array(\$t, \$msg); }
function __(\$k) { return \$k; }
// db_query is absent -> RefundSchema::ensure() throws refund_database_unavailable (operational error).
\$res = require {$controllerPath};
assertSameValue(array(CONTROLLER_STATUS_REDIRECT, 'paymos.refunds?order_id=42'), \$res, 'Operational refund error redirects back to refund panel.');
assertSameValue(1, count(\$GLOBALS['notices']), 'Error notification is displayed.');
echo 'OK_OP_REDIRECT';
PHP);
    assertContainsValue('OK_OP_REDIRECT', $redirectOut, 'Operational refund error redirects instead of 403 Denied.');
}

function test_cscart_audit_12_13_28_addon_xml_migrations_caching_and_idempotent_install_uninstall()
{
    $xmlText = (string) file_get_contents(PAYMOS_CSCART_ADDON_DIR . 'addon.xml');
    $xml = simplexml_load_file(PAYMOS_CSCART_ADDON_DIR . 'addon.xml');
    assertContainsValue('paid_late_noted', $xmlText, 'addon.xml paymos_invoices includes paid_late_noted.');
    assertContainsValue('owner_token', $xmlText, 'addon.xml paymos_events includes owner_token.');
    assertFalseValue(strpos($xmlText, 'DELETE FROM `?:payment_processors`') !== false, 'addon.xml uninstall must not delete payment_processors.');

    $installFn = '';
    $uninstallFn = '';
    foreach ($xml->functions->item as $fn) {
        if ((string) $fn['for'] === 'install') { $installFn = trim((string) $fn); }
        if ((string) $fn['for'] === 'uninstall') { $uninstallFn = trim((string) $fn); }
    }
    assertSameValue('fn_paymos_install', $installFn, 'addon.xml declares fn_paymos_install.');
    assertSameValue('fn_paymos_uninstall', $uninstallFn, 'addon.xml declares fn_paymos_uninstall.');

    foreach (array('curl', 'openssl', 'json', 'hash') as $ext) {
        assertSameValue('true', trim((string) ($xml->compatibility->php_extensions->{$ext}->supported ?? '')), 'addon.xml declares required PHP extension ' . $ext);
    }

    // Subprocess verifying fn_paymos_install -> Migrations::ensure() (0 DDL!) -> fn_paymos_uninstall -> reinstall idempotency.
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $funcPath = var_export(PAYMOS_CSCART_ADDON_DIR . 'func.php', true);
    $out = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
\$GLOBALS['processors'] = array();
\$GLOBALS['payments'] = array(9 => array('payment_id' => 9, 'processor_id' => 0, 'status' => 'A'));
\$GLOBALS['config'] = array();
\$GLOBALS['ddl_count'] = 0;

function db_get_field(\$sql, ...\$args) {
    if (strpos(\$sql, 'FROM ?:payment_processors') !== false) {
        foreach (\$GLOBALS['processors'] as \$id => \$row) {
            if (\$row['processor_script'] === \$args[0] && \$row['addon'] === \$args[1]) {
                return \$id;
            }
        }
        return 0;
    }
    if (strpos(\$sql, 'FROM ?:paymos_config WHERE name = ?s') !== false) {
        return \$GLOBALS['config'][\$args[0]] ?? '';
    }
    return '';
}
function db_get_fields(\$sql, ...\$args) {
    if (strpos(\$sql, 'SELECT payment_id FROM ?:payments WHERE processor_id = ?i') !== false) {
        \$out = array();
        foreach (\$GLOBALS['payments'] as \$pid => \$p) {
            if ((int) \$p['processor_id'] === (int) \$args[0]) { \$out[] = \$pid; }
        }
        return \$out;
    }
    return array();
}
function db_query(\$sql, ...\$args) {
    if (preg_match('/^\s*(CREATE|ALTER)\b/i', \$sql)) {
        \$GLOBALS['ddl_count']++;
        return true;
    }
    if (strpos(\$sql, 'INSERT INTO ?:payment_processors ?e') === 0) {
        \$id = count(\$GLOBALS['processors']) + 10;
        \$GLOBALS['processors'][\$id] = \$args[0];
        return \$id;
    }
    if (strpos(\$sql, 'UPDATE ?:payment_processors SET ?u WHERE processor_id = ?i') === 0) {
        \$GLOBALS['processors'][(int) \$args[1]] = array_replace(\$GLOBALS['processors'][(int) \$args[1]], \$args[0]);
        return true;
    }
    if (strpos(\$sql, 'REPLACE INTO ?:paymos_config ?e') === 0) {
        \$GLOBALS['config'][\$args[0]['name']] = \$args[0]['value'];
        return true;
    }
    if (strpos(\$sql, 'DELETE FROM ?:paymos_config WHERE name = ?s') === 0) {
        unset(\$GLOBALS['config'][\$args[0]]);
        return true;
    }
    if (strpos(\$sql, 'UPDATE ?:payments SET status = ?s WHERE processor_id = ?i') === 0) {
        foreach (\$GLOBALS['payments'] as &\$p) {
            if ((int) \$p['processor_id'] === (int) \$args[1]) { \$p['status'] = \$args[0]; }
        }
        unset(\$p);
        return true;
    }
    if (strpos(\$sql, 'UPDATE ?:payments SET processor_id = ?i WHERE payment_id = ?i') === 0) {
        \$pid = (int) \$args[1];
        if (isset(\$GLOBALS['payments'][\$pid])) { \$GLOBALS['payments'][\$pid]['processor_id'] = (int) \$args[0]; }
        return true;
    }
    return true;
}

require {$funcPath};

// 1. Fresh install creates processor with callback='Y' and writes schema_version.
fn_paymos_install();
assertSameValue(1, count(\$GLOBALS['processors']), 'One processor row created.');
\$procId = array_key_first(\$GLOBALS['processors']);
assertSameValue('Y', \$GLOBALS['processors'][\$procId]['callback'], 'callback must be Y.');
assertSameValue(\\PaymosCsCart\\Migrations::SCHEMA_VERSION, \$GLOBALS['config']['schema_version'] ?? null, 'Schema version recorded on install.');

// 2. Subsequent webhook Migrations::ensure() executes ZERO DDL queries.
\\PaymosCsCart\\Migrations::resetForTests();
\\PaymosCsCart\\Migrations::ensure();
assertSameValue(0, \$GLOBALS['ddl_count'], 'Migrations::ensure() runs 0 DDL once schema_version matches.');

// 3. Link a payment method, then uninstall -> disables payment method WITHOUT deleting processor or zeroing processor_id.
\$GLOBALS['payments'][9]['processor_id'] = \$procId;
fn_paymos_uninstall();
assertSameValue(1, count(\$GLOBALS['processors']), 'Processor row preserved on uninstall.');
assertSameValue('D', \$GLOBALS['payments'][9]['status'], 'Payment method disabled on uninstall.');
assertSameValue(\$procId, \$GLOBALS['payments'][9]['processor_id'], 'Historical processor_id preserved on uninstall.');

// 4. Reinstall is idempotent (reuses existing processor row, no duplicates).
fn_paymos_install();
assertSameValue(1, count(\$GLOBALS['processors']), 'Reinstall reuses existing processor row.');
assertSameValue('Y', \$GLOBALS['processors'][\$procId]['callback'], 'callback remains Y.');
echo 'OK_INSTALL_MIGRATIONS';
PHP);
    assertContainsValue('OK_INSTALL_MIGRATIONS', $out, 'Install/uninstall idempotency and Migrations 0-DDL caching verified.');
}

function test_cscart_audit_15_paid_order_checkout_reentry_preserves_payment_info_and_routes_complete()
{
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('paid');
    $invoices = new SequencedPaymosInvoices(array());
    $processor = new CheckoutProcessor($store, static function () use ($invoices) { return $invoices; });

    $result = $processor->start(42, cscart_order(array('status' => 'P')), cscart_processor_params());
    assertSameValue('1', $result['already_paid'], 'Paid order returns already_paid=1.');
    assertSameValue(array(), $invoices->calls, 'Paid order checkout re-entry makes zero Paymos API calls.');

    // Subprocess running real payments/paymos.php on an already-paid order.
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $paymentScript = var_export(PAYMOS_CSCART_ADDON_DIR . 'payments/paymos.php', true);
    $out = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
\$order_id = 42;
\$order_info = cscart_order(array(
    'order_id' => 42,
    'status' => 'P',
    'payment_info' => array('transaction_id' => '0xconfirmed_tx', 'reason_text' => 'Paymos payment completed.'),
));
\$processor_data = array('processor_params' => cscart_processor_params());
paymos_cscart_write_generated_config("array('environments' => array('sandbox' => array('api_key' => 'pk_test_1', 'api_secret' => 'sk_test_1', 'project_id' => 'prj_123', 'webhook_secret' => 'whsec_s')))");
\$GLOBALS['payment_info_writes'] = 0;
\$GLOBALS['redirects'] = array();
\$GLOBALS['routines'] = array();

function db_get_field(\$sql, ...\$args) {
    if (strpos(\$sql, 'SELECT value FROM ?:paymos_config') === 0) { return \\PaymosCsCart\\Migrations::SCHEMA_VERSION; }
    if (strpos(\$sql, 'SELECT DATABASE()') === 0) { return 'testdb'; }
    if (strpos(\$sql, 'SELECT GET_LOCK') === 0 || strpos(\$sql, 'SELECT IS_USED_LOCK') === 0 || strpos(\$sql, 'SELECT RELEASE_LOCK') === 0) { return '1'; }
    return '';
}
function db_get_row(\$sql, ...\$args) {
    return array('cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0', 'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100', 'currency' => 'USD', 'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'paid', 'renew_count' => 0);
}
function db_query(\$sql, ...\$args) { return true; }
function fn_get_order_info(\$id) { global \$order_info; return \$order_info; }
function fn_update_order_payment_info(\$id, \$info) { \$GLOBALS['payment_info_writes']++; }
function fn_redirect(\$url, \$ext = false) { \$GLOBALS['redirects'][] = \$url; }
function fn_order_placement_routines(\$action, \$id = 0) { \$GLOBALS['routines'][] = array(\$action, (int) \$id); }

register_shutdown_function(static function () {
    assertSameValue(0, \$GLOBALS['payment_info_writes'], 'Confirmed payment_info must NOT be overwritten on paid order re-entry.');
    assertSameValue(array(), \$GLOBALS['redirects'], 'Paid order must NOT redirect back to Paymos.');
    assertSameValue(array(array('route', 42)), \$GLOBALS['routines'], 'Paid order routes to confirmation.');
    echo 'OK_PAID_REENTRY';
});
require {$paymentScript};
PHP);
    assertContainsValue('OK_PAID_REENTRY', $out, 'Paid order checkout re-entry preserves payment_info.');
}

function test_cscart_audit_16_19_24_templates_scoped_ids_js_hardening_smarty_safety_and_po_completeness()
{
    $paymosTpl = (string) file_get_contents(PAYMOS_CSCART_PLUGIN_DIR . 'design/backend/templates/addons/paymos/views/payments/components/cc_processors/paymos.tpl');
    $refundsTpl = (string) file_get_contents(PAYMOS_CSCART_PLUGIN_DIR . 'design/backend/templates/addons/paymos/views/paymos/refunds.tpl');

    // Bug #16: Scoped IDs and JS resilience.
    assertContainsValue('paymos_uid', $paymosTpl, 'paymos.tpl defines scoped paymos_uid.');
    assertFalseValue(preg_match('/id="(?:paymos-refund-order|paymos-refund-open|paymos_mode|paymos-connect-button|paymos-connect-status|paymos_pending_status|paymos_paid_status|paymos_confirming_status|paymos_failed_status|paymos_cancelled_status|paymos_debug_logging)"/', $paymosTpl) === 1,
        'All DOM IDs in paymos.tpl must be scoped with _{$paymos_uid}.');
    assertContainsValue("baseUrl.indexOf('?') === -1 ? '?' : '&'", $paymosTpl, 'Refund button handles ? vs & URLs.');
    assertContainsValue('application/json', $paymosTpl, 'Connect JS validates Content-Type before response.json().');
    assertContainsValue('!response.ok', $paymosTpl, 'Connect JS checks response.ok.');
    assertContainsValue('interval += 5000', $paymosTpl, 'Connect JS persists RFC 8628 slow_down increment.');
    assertContainsValue('document.body.contains(button)', $paymosTpl, 'Connect JS stops polling when detached from DOM.');
    assertContainsValue('Date.now() > deadline', $paymosTpl, 'Connect JS caps total polling duration.');

    // Bug #19: PHP 8+ Smarty safety — no unguarded nested accesses.
    assertFalseValue(strpos($refundsTpl, '$paymos_refund_panel.summary.refund_asset.currency|escape}') !== false, 'refunds.tpl guards summary.refund_asset.');
    assertFalseValue(strpos($refundsTpl, '$operation.observation.amount|default:') !== false, 'refunds.tpl guards operation.observation.');
    assertFalseValue(strpos($paymosTpl, '$processor_params.mode ==') !== false, 'paymos.tpl guards $processor_params.mode with !empty().');
    assertFalseValue(strpos($paymosTpl, '$processor_params.debug_logging ==') !== false, 'paymos.tpl guards $processor_params.debug_logging with !empty().');

    // Bug #24: No hardcoded English strings in paymos.tpl and complete .po catalogues across all 6 languages.
    foreach (array('Refund an order', 'Starting secure connection', 'Waiting for approval', 'Your browser blocked the approval tab', 'Open the approval page') as $hardcoded) {
        assertFalseValue(strpos($paymosTpl, $hardcoded) !== false, 'Hardcoded English string must be localized in paymos.tpl: ' . $hardcoded);
    }

    $enValues = paymos_cscart_po_values('en');
    $enKeys = array_keys($enValues);
    sort($enKeys);
    assertTrueValue(count($enKeys) >= 35, 'English .po catalogue carries all expected keys.');

    foreach (array('ru', 'de', 'es', 'tr', 'zh') as $lang) {
        $vals = paymos_cscart_po_values($lang);
        $keys = array_keys($vals);
        sort($keys);
        assertSameValue($enKeys, $keys, $lang . ': .po key set must exactly match en.');
        foreach ($vals as $k => $v) {
            assertTrueValue(trim($v) !== '', $lang . ': empty translation for ' . $k);
        }
        assertFalseValue($vals['paymos.manual_review'] === $enValues['paymos.manual_review'], $lang . ': paymos.manual_review must be translated.');
        assertFalseValue($vals['paymos.connect_starting'] === $enValues['paymos.connect_starting'], $lang . ': paymos.connect_starting must be translated.');
        assertFalseValue($vals['paymos.refund_an_order'] === $enValues['paymos.refund_an_order'], $lang . ': paymos.refund_an_order must be translated.');
    }

    // Verify EVERY __('paymos.*') / __("paymos.*") key referenced in PHP & Smarty templates exists in en .po.
    $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PAYMOS_CSCART_PLUGIN_DIR, FilesystemIterator::SKIP_DOTS));
    $referencedKeys = array();
    foreach ($iter as $f) {
        if (!$f->isFile() || !in_array($f->getExtension(), array('php', 'tpl'), true)) {
            continue;
        }
        $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen(PAYMOS_CSCART_PLUGIN_DIR)));
        if (preg_match('!(^|/)(tests?|vendor)(/|$)!', $rel)) {
            continue;
        }
        $content = (string) file_get_contents($f->getPathname());
        if (preg_match_all('/__\([\'"](paymos\.[a-z0-9_]+)[\'"]\)/i', $content, $m)) {
            foreach ($m[1] as $k) {
                $referencedKeys[$k] = true;
            }
        }
    }
    assertTrueValue(count($referencedKeys) > 0, 'Found localized keys in plugin code.');
    foreach (array_keys($referencedKeys) as $key) {
        assertTrueValue(isset($enValues[$key]), 'Referenced i18n key missing from en/addons/paymos.po: ' . $key);
    }
}

function test_cscart_audit_18_refund_native_handles_non_array_processor_params_and_mv_children()
{
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $out = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
final class MockReg {
    public static function get(\$k) { return \$k === 'runtime.company_id' ? 0 : 'test-key'; }
}
class_alias('MockReg', 'Tygh\\\\Registry');
define('PRODUCT_VERSION', '4.22.1');
function db_get_field(\$sql, ...\$args) { return ''; }
function fn_get_order_info(\$id) {
    if ((int) \$id === 100) {
        return array('order_id' => 100, 'payment_id' => 9, 'status' => 'T', 'is_parent_order' => 'Y', 'total' => '100.00', 'payment_info' => array());
    }
    if ((int) \$id === 101) {
        return array('order_id' => 101, 'payment_id' => 9, 'status' => 'P', 'parent_order_id' => 100, 'payment_info' => array('refund_amount' => '10.00'));
    }
    return array();
}
function fn_get_processor_data(\$id) {
    return array('processor_script' => 'paymos.php', 'addon' => 'paymos', 'processor_params' => 'not-an-array-serialized');
}
final class StubNativeDb extends \\PaymosCsCart\\RefundDatabase {
    public function query(string \$sql, ...\$args) {
        if (strpos(\$sql, 'FROM ?:orders WHERE order_id = ?i') !== false) {
            \$rows = array(array('order_id' => 100, 'payment_id' => 9, 'status' => 'T', 'is_parent_order' => 'Y', 'total' => '100.00'));
        } elseif (strpos(\$sql, 'FROM ?:orders WHERE parent_order_id = ?i') !== false) {
            \$rows = array(array('order_id' => 101, 'status' => 'P'));
        } elseif (strpos(\$sql, 'FROM ?:currencies') !== false) {
            \$rows = array(array('decimals' => 2));
        } elseif (strpos(\$sql, 'FROM ?:paymos_invoices') !== false) {
            \$rows = array(array('cscart_order_id' => 100, 'paymos_invoice_id' => 'inv_100', 'status' => 'paid'));
        } else {
            \$rows = array();
        }
        return (object) array('rows' => \$rows, 'row' => \$rows ? \$rows[0] : array());
    }
    public function table(string \$name): string { return 'cscart_' . \$name; }
}
\$loaded = \\PaymosCsCart\\RefundNative::load(100, new StubNativeDb());
assertSameValue(array(), \$loaded['params'], 'Non-array processor_params safely normalized to empty array.');
assertSameValue(1, count(\$loaded['child_orders']), 'Multi-Vendor child orders loaded.');
assertSameValue(true, \$loaded['manual_refund'], 'Child order manual refund detected on parent load.');
echo 'OK_NATIVE_LOAD';
PHP);
    assertContainsValue('OK_NATIVE_LOAD', $out, 'RefundNative handles non-array processor_params and MV child orders.');
}

function test_cscart_audit_20_webhook_strict_is_test_empty_ids_reverse_verify_and_status_codes()
{
    // 1. Non-boolean / missing is_test -> 400.
    foreach (array('missing' => null, 'string_true' => 'true', 'int_one' => 1, 'null_val' => null) as $label => $badIsTest) {
        cscart_checkout_config_for_renewal();
        $store = new InMemoryInvoiceStore();
        $store->save(array(
            'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
            'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
            'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
        ));
        $event = cscart_invoice_event('evt_istest_' . $label, 'invoice.paid', 'paid');
        if ($label === 'missing') {
            unset($event['data']['is_test']);
        } else {
            $event['data']['is_test'] = $badIsTest;
        }
        $body = json_encode($event);
        $adapter = new FakeCsCartAdapter();
        $res = (new WebhookProcessor($adapter, $store, new InMemoryEventStore(), static function () {
            return cscart_reverse_verification_client('paid');
        }))->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
        assertSameValue(400, $res->statusCode(), 'Strict boolean is_test must reject ' . $label);
        assertSameValue(0, count($adapter->finished), 'No order completion for invalid is_test: ' . $label);
    }

    // 2. Empty invoice_id or project_id -> 400.
    foreach (array('invoice_id', 'project_id') as $emptyField) {
        cscart_checkout_config_for_renewal();
        $store = new InMemoryInvoiceStore();
        $store->save(array(
            'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
            'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
            'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
        ));
        $event = cscart_invoice_event('evt_empty_' . $emptyField, 'invoice.confirming', 'confirming');
        $event['data'][$emptyField] = '';
        $body = json_encode($event);
        $adapter = new FakeCsCartAdapter();
        $res = (new WebhookProcessor($adapter, $store, new InMemoryEventStore()))->handle(
            $body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000
        );
        assertSameValue(400, $res->statusCode(), 'Empty ' . $emptyField . ' must be rejected with 400.');
    }

    // 3. Reverse-verify checks environment & invoice_id mismatch -> 400.
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
    ));
    $body = json_encode(cscart_invoice_event('evt_rev_env', 'invoice.paid', 'paid'));
    $res = (new WebhookProcessor(new FakeCsCartAdapter(), $store, new InMemoryEventStore(), static function () {
        return cscart_reverse_verification_client('paid', array('is_test' => false));
    }))->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
    assertSameValue(400, $res->statusCode(), 'Reverse-verify environment mismatch must fail closed with 400.');

    // 4. Reverse-verify transient upstream 503/429 -> 503 (never 400), event released for retry.
    foreach (array(503, 429) as $upstreamStatus) {
        cscart_checkout_config_for_renewal();
        $store2 = new InMemoryInvoiceStore();
        $store2->save(array(
            'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0',
            'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
            'payment_url' => 'https://paymos.test/pay/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0,
        ));
        $events = new CommitAwareTestEventStore();
        $body2 = json_encode(cscart_invoice_event('evt_up_' . $upstreamStatus, 'invoice.paid', 'paid'));
        $res2 = (new WebhookProcessor(new FakeCsCartAdapter(), $store2, $events, static function () use ($upstreamStatus) {
            return new Client(
                new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test', 30),
                new MockTransport(array(
                    new HttpResponse($upstreamStatus, '{"detail":"busy"}', array()),
                    new HttpResponse($upstreamStatus, '{"detail":"busy"}', array()),
                    new HttpResponse($upstreamStatus, '{"detail":"busy"}', array()),
                ))
            );
        }))->handle($body2, cscart_signed_header('whsec_sandbox', $body2, 1709000000), cscart_processor_params(), 1709000000);
        assertSameValue(503, $res2->statusCode(), 'Transient upstream ' . $upstreamStatus . ' must answer 503.');
        assertFalseValue(isset($events->events['evt_up_' . $upstreamStatus]), 'Transient 503 must release event reservation.');
    }

    // 5. Refund webhook scope mismatch -> 400; refund_payment_busy -> 409.
    list($rDb, $rStore, $rAdapter, $rHttp) = cscart_refund_fixture();
    $intent = $rAdapter->submit(42, 'overpayment', 'wh-refund-status-001');
    PaymosCsCart\Config::useConfigForTests(array('environments' => array('sandbox' => array('webhook_secret' => 'whsec_sandbox'))));

    $badRefundEvent = array(
        'event_id' => 'evt_ref_scope_bad', 'event_type' => 'withdrawal.completed', 'version' => 1, 'occurred_at' => 1709000000,
        'data' => array_replace($rHttp->refunds[$intent->externalOrderId()], array('invoice_id' => 'inv_wrong')),
    );
    $badBody = json_encode($badRefundEvent);
    $wp = new WebhookProcessor(new FakeCsCartAdapter(), new InMemoryInvoiceStore(), new InMemoryEventStore(), null, $rAdapter);
    $scopeRes = $wp->handle($badBody, cscart_signed_header('whsec_sandbox', $badBody, 1709000000), array(), 1709000000);
    assertSameValue(400, $scopeRes->statusCode(), 'Refund callback scope mismatch must answer 400.');

    $rDb->locked = true;
    $busyRefundEvent = array(
        'event_id' => 'evt_ref_busy', 'event_type' => 'withdrawal.completed', 'version' => 1, 'occurred_at' => 1709000000,
        'data' => $rHttp->refunds[$intent->externalOrderId()],
    );
    $busyBody = json_encode($busyRefundEvent);
    $busyRes = $wp->handle($busyBody, cscart_signed_header('whsec_sandbox', $busyBody, 1709000000), array(), 1709000000);
    assertSameValue(409, $busyRes->statusCode(), 'Refund callback hitting refund_payment_busy must answer 409.');
}

function test_cscart_audit_21_config_recovers_after_transient_load_failure()
{
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $out = cscart_run_php_snippet(<<<PHP
require {$bootstrap};
final class TransientReg {
    public static function get(\$k) { return 'transient-test-crypt-key'; }
}
class_alias('TransientReg', 'Tygh\\\\Registry');
\$GLOBALS['attempt'] = 0;
\$GLOBALS['sealed'] = \\Paymos\\Plugin\\AesGcmEnvelope::seal(array(
    'schema' => 1,
    'environments' => array(
        'sandbox' => array(
            'base_url' => 'https://api.paymos.io',
            'api_key' => 'pk_test_recovered',
            'api_secret' => 'sk_test_recovered',
            'project_id' => 'prj_recovered',
            'webhook_secret' => 'whsec_recovered',
        ),
    ),
), 'transient-test-crypt-key', 'paymos-cscart-credentials-v1');
function db_get_field(\$sql, ...\$args) {
    \$GLOBALS['attempt']++;
    if (\$GLOBALS['attempt'] === 1) {
        throw new RuntimeException('Transient MySQL gone away');
    }
    return \$GLOBALS['sealed'];
}
\\PaymosCsCart\\Config::resetForTests();
\$threwFirst = false;
try {
    \\PaymosCsCart\\Config::fromProcessorParams(array())->webhookSecrets();
} catch (InvalidArgumentException \$e) {
    \$threwFirst = true;
}
assertTrueValue(\$threwFirst, 'First call fails during transient DB error.');
// Second call MUST recover automatically without needing resetForTests().
\$secrets = \\PaymosCsCart\\Config::fromProcessorParams(array())->webhookSecrets();
assertSameValue(array('sandbox' => 'whsec_recovered'), \$secrets, 'Config recovers after transient DB failure without poisoning cache.');
echo 'OK_CONFIG_RECOVERY';
PHP);
    assertContainsValue('OK_CONFIG_RECOVERY', $out, 'Config recovers after transient failure.');
}

function test_cscart_audit_22_autoloader_register_is_idempotent()
{
    Autoloader::register();
    $afterFirst = count(spl_autoload_functions());
    Autoloader::register();
    Autoloader::register();
    $afterThird = count(spl_autoload_functions());
    assertSameValue($afterFirst, $afterThird, 'Autoloader::register() must not duplicate SPL autoloaders.');
}

function test_cscart_audit_25_checkout_product_title_reads_extra_product_options_value()
{
    cscart_checkout_config_for_renewal();
    $invoices = new FakePaymosInvoices();
    $processor = new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($invoices) {
        return new FakePaymosClient($invoices);
    });
    $order = cscart_order(array(
        'total' => '50.00',
        'products' => array(
            '1001' => array(
                'product' => 'Hoodie',
                // Real CS-Cart fn_get_order_info stores scalar option_id => variant_id in product_options
                // and full option labels in extra.product_options_value!
                'product_options' => array(12 => 34),
                'extra' => array(
                    'product_options_value' => array(
                        array('option_name' => 'Size', 'variant_name' => 'XL'),
                        array('option_name' => 'Color', 'value' => 'Midnight'),
                    ),
                ),
                'amount' => 1,
                'price' => '50.00',
            ),
        ),
    ));
    $processor->start(42, $order, cscart_processor_params());
    assertSameValue('Hoodie (Size: XL, Color: Midnight)', $invoices->payloads[0]['products'][0]['title'],
        'CheckoutProcessor::productTitle() must read CS-Cart extra.product_options_value.');
}
