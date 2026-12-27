<?php

declare(strict_types=1);

use PaymosCsCart\CheckoutNotice;

// BUG-181: the checkout notice was hard-coded English ("Paymos payment error: "
// plus the exception message) whatever language the buyer reads.

if (!function_exists('__')) {
    /**
     * CS-Cart's translator, reading the add-on's own catalogues the way the
     * install imports them. A variable the store never imported comes back
     * as a placeholder made of its name.
     *
     * @param string $name
     * @param array<string, string> $params
     */
    function __($name, $params = array(), $lang_code = null)
    {
        $language = $lang_code !== null ? $lang_code : $GLOBALS['paymos_cscart_test_language'];
        $values = paymos_cscart_po_values($language);
        if (!isset($values[$name])) {
            return '_' . $name;
        }

        return strtr($values[$name], is_array($params) ? $params : array());
    }
}

/**
 * @return array<string, string> language variable name => msgstr
 */
function paymos_cscart_po_values($language)
{
    $text = str_replace("\r\n", "\n", (string) file_get_contents(PAYMOS_CSCART_PLUGIN_DIR . 'var/langs/' . $language . '/addons/paymos.po'));
    preg_match_all('/^msgctxt "Languages::([^"]+)"\nmsgid "(?:[^"\\\\]|\\\\.)*"\nmsgstr "((?:[^"\\\\]|\\\\.)*)"/m', $text, $matches, PREG_SET_ORDER);
    $values = array();
    foreach ($matches as $match) {
        $values[$match[1]] = stripcslashes($match[2]);
    }

    return $values;
}

function paymos_cscart_blocked_exception()
{
    return new \Paymos\Plugin\InvoiceReplacementBlockedException(
        \Paymos\Plugin\InvoiceReplacementResult::blocked('inv_old', 'awaiting_payment', \Paymos\Plugin\InvoiceReplacementResult::REASON_OPEN)
    );
}

function test_cscart_checkout_notice_for_a_blocked_replacement_is_the_translated_sdk_message()
{
    $blocked = paymos_cscart_blocked_exception();

    $GLOBALS['paymos_cscart_test_language'] = 'en';
    assertSameValue($blocked->getMessage(), CheckoutNotice::text($blocked), 'English reads the SDK buyer message, with no error prefix.');

    foreach (array('ru', 'de', 'es', 'tr', 'zh') as $language) {
        $GLOBALS['paymos_cscart_test_language'] = $language;
        $values = paymos_cscart_po_values($language);
        assertTrueValue(isset($values['paymos.replacement_blocked']) && $values['paymos.replacement_blocked'] !== '', $language . ': the catalogue carries the message.');
        assertSameValue($values['paymos.replacement_blocked'], CheckoutNotice::text($blocked), $language . ': the notice comes from the catalogue.');
    }
}

function test_cscart_checkout_notice_for_any_other_failure_is_a_translated_generic_line()
{
    // BUG-188: the exception message followed the translated prefix — English
    // whatever the buyer reads, and sometimes internal ("Paymos credentials are
    // incomplete.", a server validation detail). The buyer gets a generic line;
    // the cause goes to the merchant's log.
    $failure = new \RuntimeException('Paymos could not create the invoice: project prj_123 is not active (field: project_id)');

    $GLOBALS['paymos_cscart_test_language'] = 'en';
    assertSameValue('Paymos payment error: unable to create invoice.', CheckoutNotice::text($failure), 'English reads the generic line.');
    $english = paymos_cscart_po_values('en');

    foreach (array('en', 'ru', 'de', 'es', 'tr', 'zh') as $language) {
        $GLOBALS['paymos_cscart_test_language'] = $language;
        $values = paymos_cscart_po_values($language);
        assertTrueValue(isset($values['paymos.checkout_failed']) && $values['paymos.checkout_failed'] !== '', $language . ': the catalogue carries the generic line.');
        assertSameValue($values['paymos.checkout_failed'], CheckoutNotice::text($failure), $language . ': the notice comes from the catalogue.');
        assertFalseValue(strpos(CheckoutNotice::text($failure), 'prj_123') !== false, $language . ': nothing of the exception reaches the buyer.');
        if ($language !== 'en') {
            assertFalseValue($values['paymos.checkout_failed'] === $english['paymos.checkout_failed'], $language . ': the generic line is translated.');
        }
        assertFalseValue(isset($values['paymos.checkout_error']), $language . ': the old prefix with the [error] placeholder is gone.');
    }
}

function test_cscart_manual_review_reason_is_translatable()
{
    $blocked = paymos_cscart_blocked_exception();
    $summary = $blocked->result()->summary();

    $expected = array(
        'en' => 'Paymos payment needs manual review.',
        'ru' => 'Оплату Paymos нужно проверить вручную.',
        'de' => 'Die Paymos-Zahlung muss manuell geprüft werden.',
        'es' => 'El pago de Paymos requiere revisión manual.',
        'tr' => 'Paymos ödemesi manuel inceleme gerektiriyor.',
        'zh' => 'Paymos 付款需要人工审核。',
    );

    foreach ($expected as $language => $prefix) {
        $GLOBALS['paymos_cscart_test_language'] = $language;
        $values = paymos_cscart_po_values($language);
        assertSameValue($prefix, isset($values['paymos.manual_review']) ? $values['paymos.manual_review'] : null, $language . ': the catalogue carries the manual-review line.');
        if ($language !== 'en') {
            assertFalseValue($prefix === $expected['en'], $language . ': manual_review must be translated, not left in English.');
        }
        assertSameValue($prefix . ' ' . $summary, CheckoutNotice::manualReviewReason($blocked), $language . ': the order\'s reason is the line plus the replacement summary.');
    }

    assertSameValue('Paymos payment needs manual review. ' . $summary, CheckoutNotice::manualReviewReason($blocked, static function ($name) {
        return '_' . $name;
    }), 'a store that has not imported the variable reads English, never the variable name.');
}

function test_cscart_checkout_notice_falls_back_to_english_when_the_store_has_not_imported_the_variables()
{
    // A store that copied the files over without reinstalling or upgrading the
    // add-on has no row for the new variables.
    $GLOBALS['paymos_cscart_test_language'] = 'en';
    $blocked = paymos_cscart_blocked_exception();

    assertSameValue($blocked->getMessage(), CheckoutNotice::text($blocked, static function ($name) {
        return '_' . $name;
    }), 'a missing variable never reaches the buyer as its name.');
    assertSameValue('Paymos payment error: unable to create invoice.', CheckoutNotice::text(new \RuntimeException('boom'), static function ($name) {
        return $name;
    }), 'a bare name counts as missing too.');
}

/**
 * Runs the real payments/paymos.php for order 42, whose stored invoice inv_123 was cut for another
 * amount, in a Russian store. Only cURL is replaced: every Paymos call gets the given answer.
 *
 * @return array{notices: array, payment_info: array, redirects: array, log: string}
 */
function paymos_cscart_failed_checkout($storedInvoice, $httpStatus, array $answer)
{
    $bootstrap = var_export(__DIR__ . '/bootstrap.php', true);
    $translator = var_export(__FILE__, true);
    $orders = var_export(__DIR__ . '/CheckoutProcessorTest.php', true);
    $script = var_export(PAYMOS_CSCART_ADDON_DIR . 'payments/paymos.php', true);
    $row = var_export($storedInvoice, true);
    $http = var_export("HTTP/1.1 {$httpStatus} X\r\nContent-Type: application/json\r\n\r\n", true);
    $json = var_export(json_encode($answer), true);

    $output = cscart_run_php_snippet(<<<PHP
namespace Paymos\\Http {
    function curl_exec(\$curl) { return {$http} . {$json}; }
    function curl_getinfo(\$curl, \$option) { return \$option === CURLINFO_HTTP_CODE ? {$httpStatus} : strlen({$http}); }
}
namespace {
    require {$bootstrap};
    require_once {$orders};
    require_once {$translator};
    \$GLOBALS['paymos_cscart_test_language'] = 'ru';
    \$GLOBALS['result'] = array('notices' => array(), 'payment_info' => array(), 'redirects' => array());
    paymos_cscart_write_generated_config("array('environments' => array('sandbox' => array('api_key' => 'pk_test_1', 'api_secret' => 'sk_test_1', 'project_id' => 'prj_123', 'webhook_secret' => 'whsec_s')))");

    function db_get_field(\$sql, ...\$args) {
        if (strpos(\$sql, 'SELECT value FROM ?:paymos_config') === 0) { return \\PaymosCsCart\\Migrations::SCHEMA_VERSION; }
        if (strpos(\$sql, 'SELECT DATABASE()') === 0) { return 'testdb'; }
        if (strpos(\$sql, '_LOCK') !== false) { return '1'; }
        return '';
    }
    function db_get_row(\$sql, ...\$args) { return {$row}; }
    function db_query(\$sql, ...\$args) { return true; }
    function fn_get_order_info(\$id) { return cscart_order(array('order_id' => 42)); }
    function fn_update_order_payment_info(\$id, \$info) { \$GLOBALS['result']['payment_info'][] = \$info; }
    function fn_redirect(\$url, \$external = false) { \$GLOBALS['result']['redirects'][] = \$url; }
    function fn_set_notification(\$type, \$title, \$text) { \$GLOBALS['result']['notices'][] = array(\$type, \$text); }

    \$order_id = 42;
    \$order_info = fn_get_order_info(42);
    \$processor_data = array('processor_params' => cscart_processor_params());
    register_shutdown_function(static function () { echo PHP_EOL . 'RESULT:' . json_encode(\$GLOBALS['result']); });
    require {$script};
}
PHP);

    $parts = explode('RESULT:', $output, 2);
    $result = json_decode(isset($parts[1]) ? $parts[1] : '', true);
    assertTrueValue(is_array($result), 'the payment script did not finish: ' . $output);

    return $result + array('log' => $parts[0]);
}

function test_cscart_checkout_refused_by_paymos_tells_the_buyer_and_logs_the_cause()
{
    $result = paymos_cscart_failed_checkout(array(), 400, array('code' => 'validation_failed', 'message' => 'Project prj_123 is not active.'));

    $russian = paymos_cscart_po_values('ru');
    assertSameValue(array(array('E', $russian['paymos.checkout_failed'])), $result['notices'], 'the buyer reads the generic line in the store language, without the cause.');
    assertSameValue(array('checkout.checkout'), $result['redirects'], 'the buyer returns to the checkout.');
    assertSameValue(array(), $result['payment_info'], 'an order without an invoice keeps its payment information.');
    assertContainsValue('Project prj_123 is not active.', $result['log'], 'the merchant finds the cause in the log.');
    assertContainsValue('"order_id":42', $result['log'], 'the log names the order.');
}

function test_cscart_checkout_with_a_still_payable_old_invoice_goes_to_manual_review()
{
    $result = paymos_cscart_failed_checkout(array(
        'cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123', 'external_order_id' => 'cscart_42_0', 'environment' => 'sandbox',
        'project_id' => 'prj_123', 'amount' => '55.00', 'currency' => 'USD', 'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client', 'renew_count' => 0,
    ), 200, array('invoice_id' => 'inv_123', 'status' => 'awaiting_payment'));

    $russian = paymos_cscart_po_values('ru');
    assertSameValue(array(array('E', $russian['paymos.replacement_blocked'])), $result['notices'], 'the buyer is asked to contact the store, not to pay again.');
    assertSameValue(array('checkout.checkout'), $result['redirects'], 'the buyer is not sent to the old invoice.');
    assertSameValue(1, count($result['payment_info']), 'the order gets one note.');
    assertSameValue(array('reason_text'), array_keys($result['payment_info'][0]), 'neither the status nor the invoice of the order changes.');
    assertContainsValue($russian['paymos.manual_review'], $result['payment_info'][0]['reason_text'], 'the merchant reads why in the store language.');
    assertContainsValue('inv_123', $result['payment_info'][0]['reason_text'], 'the note names the old invoice.');
    assertContainsValue('inv_123', $result['log'], 'the log names the old invoice.');
}
