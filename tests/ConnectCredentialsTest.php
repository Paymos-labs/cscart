<?php

declare(strict_types=1);

// Separate processes isolate the controller's exit and platform function doubles.
if (!isset($argv[1])) {
    $cases = array(
        'enabled', 'missing_capability', 'missing_contract', 'disabled', 'legacy', 'strict_flags',
        'stale_connected', 'stale_denied', 'uppercase_source_url', 'connect_start_array_return_url',
        'unauthenticated', 'vendor_blocked', 'missing_manage_payments', 'missing_permission_schema',
        'bad_csrf', 'wrong_area', 'non_root_company', 'internal_error_sanitized',
    );
    foreach ($cases as $case) {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case);
        passthru($command, $status);
        if ($status !== 0) {
            exit($status);
        }
    }
    echo 'OK ' . count($cases) . " Connect tests\n";
    exit;
}

$case = $argv[1];
if ($case === 'wrong_area') {
    define('AREA', 'C');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/RefundAdapterTest.php';

final class CsCartConnectRegistry
{
    public static $companyId = 0;

    public static function get($key)
    {
        if ($key === 'config.crypt_key') {
            return 'cscart-connect-test-key';
        }
        if ($key === 'runtime.company_id') {
            return self::$companyId;
        }
        throw new RuntimeException('Unexpected registry key: ' . $key);
    }
}

class_alias('CsCartConnectRegistry', 'Tygh\\Registry');

$GLOBALS['cscart_connect_config'] = array();
$GLOBALS['cscart_connect_fail_db'] = false;

function db_query($sql, ...$args)
{
    if (!empty($GLOBALS['cscart_connect_fail_db'])) {
        throw new RuntimeException("SQLSTATE[HY000] [1045] Access denied for user 'root'@'10.0.0.5' (using password: YES)");
    }
    if ($sql === 'REPLACE INTO ?:paymos_config ?e') {
        $row = $args[0];
        $GLOBALS['cscart_connect_config'][$row['name']] = $row['value'];
        return true;
    }
    if ($sql === 'DELETE FROM ?:paymos_config WHERE name = ?s') {
        unset($GLOBALS['cscart_connect_config'][$args[0]]);
        return true;
    }
    throw new RuntimeException('Unexpected config write: ' . $sql);
}

function db_get_field($sql, ...$args)
{
    if (!empty($GLOBALS['cscart_connect_fail_db'])) {
        throw new RuntimeException("SQLSTATE[HY000] [1045] Access denied for user 'root'@'10.0.0.5' (using password: YES)");
    }
    if ($sql === 'SELECT DATABASE()') {
        return 'cscart_connect_test';
    }
    if ($sql === 'SELECT GET_LOCK(?s, 10)' || $sql === 'SELECT RELEASE_LOCK(?s)') {
        $GLOBALS['cscart_connect_locks'][] = $sql;
        return '1';
    }
    assertSameValue('SELECT value FROM ?:paymos_config WHERE name = ?s', $sql, 'Read the native config table.');
    return $GLOBALS['cscart_connect_config'][$args[0]] ?? '';
}

function fn_url($url, $area, $protocol)
{
    return 'https://cscart.example.test/';
}

function fn_generate_security_hash()
{
    return 'valid-connect-csrf-hash';
}

function fn_check_user_access($userId, $permission)
{
    assertSameValue('manage_payments', $permission, 'Connect must verify manage_payments capability.');
    return $GLOBALS['cscart_connect_case'] !== 'missing_manage_payments';
}

function fn_check_permissions($controller, $mode, $area, $requestMethod = '', $requestParams = array())
{
    assertSameValue('paymos', $controller, 'Connect checks paymos controller schema.');
    assertSameValue('admin', $area, 'Connect checks admin permission area.');
    assertSameValue('POST', $requestMethod, 'Connect checks POST method.');
    return $GLOBALS['cscart_connect_case'] !== 'missing_permission_schema';
}

function fn_get_order_info($orderId)
{
    assertSameValue(42, $orderId, 'Load the mapped native order.');
    return $GLOBALS['cscart_connect_native']['order'];
}

function fn_get_processor_data($paymentId)
{
    assertSameValue(9, $paymentId, 'Load the original payment method.');
    return $GLOBALS['cscart_connect_native']['processor']
        + array('processor_params' => $GLOBALS['cscart_connect_native']['params']);
}

final class CsCartConnectNativeDb extends \PaymosCsCart\RefundDatabase
{
    public function query(string $sql, ...$args)
    {
        $native = $GLOBALS['cscart_connect_native'];
        if ($sql === 'SELECT * FROM ?:orders WHERE order_id = ?i FOR UPDATE' && ($args[0] ?? null) === 42) {
            $rows = array($native['order']);
        } elseif ($sql === 'SELECT decimals FROM ?:currencies WHERE currency_code = ?s' && ($args[0] ?? null) === 'USD') {
            $rows = array(array('decimals' => '2'));
        } elseif ($sql === 'SELECT * FROM ?:paymos_invoices WHERE cscart_order_id = ?i ORDER BY id DESC LIMIT 2' && ($args[0] ?? null) === 42) {
            $rows = array($native['snapshot']);
        } elseif (strpos($sql, 'SELECT TABLE_NAME FROM information_schema.TABLES ') === 0) {
            $rows = array();
        } else {
            throw new RuntimeException('Unexpected native read: ' . $sql . ' args=' . json_encode($args));
        }
        return (object) array('rows' => $rows, 'row' => $rows ? $rows[0] : array());
    }

    public function escape(string $value): string { return addslashes($value); }
    public function table(string $name): string { return 'cscart_' . $name; }
}

final class CsCartConnectTransport implements \Paymos\Http\TransportInterface
{
    public static $calls = 0;
    public static $credentials;

    public function request($method, $url, array $headers, $body, $timeoutSeconds)
    {
        self::$calls++;
        assertSameValue('POST', $method, 'Connect calls use POST.');
        if ($GLOBALS['cscart_connect_case'] === 'connect_start_array_return_url') {
            assertSameValue('https://app.paymos.io/connect/cms/device', $url, 'connect_start hits device endpoint.');
            return new \Paymos\Http\HttpResponse(200, json_encode(array(
                'device_code' => 'dev-start-1',
                'user_code' => 'ABCD-1234',
                'verification_uri_complete' => 'https://app.paymos.io/connect/cms/verify?user_code=ABCD-1234',
                'expires_in' => 600,
                'interval' => 5,
            )), array());
        }
        assertSameValue('https://app.paymos.io/connect/token', $url, 'Only the Connect token endpoint is called.');
        parse_str($body, $fields);
        assertSameValue('device-code-fixture', $fields['device_code'], 'Poll uses the persisted device code.');
        if (in_array($GLOBALS['cscart_connect_case'], array('stale_connected', 'stale_denied'), true)) {
            // 48-02: another administrator starts attempt B while this poll of A
            // is waiting for its HTTP answer.
            \PaymosCsCart\CredentialStore::startAttempt(array('device_code' => 'device-code-newer', 'expires_in' => 600));
        }
        if ($GLOBALS['cscart_connect_case'] === 'stale_denied') {
            return new \Paymos\Http\HttpResponse(400, json_encode(array('error' => 'access_denied')), array());
        }
        $sourceUrl = $GLOBALS['cscart_connect_case'] === 'uppercase_source_url'
            ? 'HTTPS://CSCART.EXAMPLE.TEST/'
            : 'https://cscart.example.test';
        return new \Paymos\Http\HttpResponse(200, json_encode(array('paymos_config' => array(
            'plugin' => 'cscart', 'source_url' => $sourceUrl,
            'environments' => self::$credentials,
        ))), array());
    }
}

// The real DeviceConnectClient uses this transport without making network calls.
class_alias('CsCartConnectTransport', 'Paymos\\Http\\CurlTransport');

final class CsCartConnectRefundTransport implements \Paymos\Http\TransportInterface
{
    public $calls = 0;
    private $inner;

    public function __construct(CsCartRefundTestTransport $inner) { $this->inner = $inner; }

    public function request($method, $url, array $headers, $body, $timeoutSeconds)
    {
        $this->calls++;
        return $this->inner->request($method, $url, $headers, $body, $timeoutSeconds);
    }
}

$credentials = array();
foreach (array('sandbox' => 'test', 'live' => 'live') as $environment => $prefix) {
    $credentials[$environment] = array(
        'base_url' => 'https://api.paymos.io',
        'api_key' => 'pk_' . $prefix . '_connect',
        'api_secret' => 'sk_' . $prefix . '_connect',
        'project_id' => $environment === 'sandbox' ? 'prj_123' : 'prj_live_connect',
        'webhook_secret' => 'whsec_' . $environment . '_connect',
        'capabilities' => $environment === 'sandbox' ? array('invoice_refunds_v1', 'other_capability') : array(),
        'refund_contract_version' => 1,
        'refunds_enabled' => $environment === 'sandbox',
    );
}
$reason = null;
$auth = array('user_id' => 1, 'user_type' => 'A');
$_POST = array('security_hash' => 'valid-connect-csrf-hash');
CsCartConnectRegistry::$companyId = 0;
$mode = 'connect_poll';

$deniedCases = array(
    'unauthenticated', 'vendor_blocked', 'missing_manage_payments',
    'missing_permission_schema', 'bad_csrf', 'wrong_area', 'non_root_company',
);

switch ($case) {
    case 'enabled':
    case 'uppercase_source_url':
        break;
    case 'missing_capability':
        $credentials['sandbox']['capabilities'] = array('other_capability');
        $reason = 'refund_reconnect_required';
        break;
    case 'missing_contract':
        unset($credentials['sandbox']['refund_contract_version']);
        $reason = 'refund_reconnect_required';
        break;
    case 'disabled':
        $credentials['sandbox']['refunds_enabled'] = false;
        // Stale Connect refunds_enabled=false must not block valid v1 capability.
        $reason = null;
        break;
    case 'legacy':
        unset($credentials['sandbox']['capabilities'], $credentials['sandbox']['refund_contract_version'],
            $credentials['sandbox']['refunds_enabled']);
        $reason = 'refund_reconnect_required';
        break;
    case 'strict_flags':
        $credentials['sandbox']['refunds_enabled'] = 'true';
        // Strict storage normalizes non-boolean to false, which still allows valid v1 capability.
        $reason = null;
        break;
    case 'stale_connected':
    case 'stale_denied':
        break;
    case 'connect_start_array_return_url':
        $mode = 'connect_start';
        $_POST['paymos_return_url'] = array('https://evil.example/a');
        break;
    case 'unauthenticated':
        $auth = array();
        break;
    case 'vendor_blocked':
        $auth = array('user_id' => 9, 'user_type' => 'V');
        break;
    case 'missing_manage_payments':
    case 'missing_permission_schema':
    case 'wrong_area':
        break;
    case 'bad_csrf':
        $_POST['security_hash'] = 'wrong-hash';
        break;
    case 'non_root_company':
        CsCartConnectRegistry::$companyId = 3;
        break;
    case 'internal_error_sanitized':
        $GLOBALS['cscart_connect_fail_db'] = true;
        break;
    default:
        throw new RuntimeException('Unknown Connect test case.');
}
CsCartConnectTransport::$credentials = $credentials;
$GLOBALS['cscart_connect_case'] = $case;
$GLOBALS['cscart_connect_locks'] = array();
if (!in_array($case, array('connect_start_array_return_url', 'internal_error_sanitized'), true)) {
    \PaymosCsCart\CredentialStore::saveState(array('device_code' => 'device-code-fixture', 'expires_in' => 600));
}
\PaymosCsCart\Config::useConfigForTests(array('environments' => array()));
if (!defined('PRODUCT_VERSION')) {
    define('PRODUCT_VERSION', '4.20.1');
}
if (!defined('CART_PRIMARY_CURRENCY')) {
    define('CART_PRIMARY_CURRENCY', 'USD');
}
$_SERVER['REQUEST_METHOD'] = 'POST';
ob_start();

register_shutdown_function(static function () use ($case, $credentials, $reason, $deniedCases) {
    $response = ob_get_clean();
    try {
        if (in_array($case, $deniedCases, true)) {
            assertSameValue(403, http_response_code(), $case . ': unauthorized Connect call must return HTTP 403.');
            assertSameValue(array('error' => 'Access denied.'), json_decode($response, true), $case . ': JSON 403 error.');
            assertSameValue(0, CsCartConnectTransport::$calls, $case . ': unauthorized caller must not reach Paymos Connect.');
            echo 'PASS Connect ' . $case . "\n";
            return;
        }
        if ($case === 'internal_error_sanitized') {
            assertSameValue(500, http_response_code(), $case . ': internal error returns HTTP 500.');
            $decoded = json_decode($response, true);
            assertSameValue('Paymos connection failed. Check the PHP error log for details.', $decoded['error'] ?? null,
                $case . ': raw SQL error must be sanitized.');
            assertFalseValue(strpos($response, 'SQLSTATE') !== false || strpos($response, '10.0.0.5') !== false,
                $case . ': response must not leak database details.');
            echo 'PASS Connect ' . $case . "\n";
            return;
        }
        if ($case === 'connect_start_array_return_url') {
            $decoded = json_decode($response, true);
            assertSameValue('ABCD-1234', $decoded['user_code'] ?? null, $case . ': non-scalar return_url safely ignored.');
            assertTrueValue(isset($decoded['verification_url']) && strpos($decoded['verification_url'], 'return_url=') === false,
                $case . ': array return_url does not inject into verification_url.');
            echo 'PASS Connect ' . $case . "\n";
            return;
        }
        if (in_array($case, array('stale_connected', 'stale_denied'), true)) {
            $decoded = json_decode($response, true);
            assertSameValue('This Paymos connection request was replaced by a newer one.', $decoded['error'] ?? null,
                $case . ': a poll of a replaced attempt applies nothing.');
            assertFalseValue(isset($GLOBALS['cscart_connect_config']['credentials_v1']),
                $case . ': the older approval does not write credentials.');
            assertSameValue('device-code-newer', \PaymosCsCart\CredentialStore::loadState()['device_code'] ?? null,
                $case . ': the newer attempt survives the stale poll.');
            assertSameValue(1, CsCartConnectTransport::$calls, $case . ': one poll.');
            assertTrueValue(count($GLOBALS['cscart_connect_locks']) >= 4, $case . ': start and completion both run under the Connect lock.');
            echo 'PASS Connect ' . $case . "\n";
            return;
        }

        assertSameValue(array('status' => 'connected'), json_decode($response, true), 'The real Connect controller completes.');
        assertSameValue(1, CsCartConnectTransport::$calls, 'Connect polls exactly once.');
        assertFalseValue(isset($GLOBALS['cscart_connect_config']['connect_state_v1']), 'Successful Connect clears its state.');
        $encoded = $GLOBALS['cscart_connect_config']['credentials_v1'];
        $payload = \Paymos\Plugin\AesGcmEnvelope::open($encoded, 'cscart-connect-test-key', 'paymos-cscart-credentials-v1');
        assertSameValue(1, $payload['schema'], 'Credential storage keeps its schema.');
        $loaded = \PaymosCsCart\CredentialStore::loadCredentials();
        foreach ($credentials as $environment => $values) {
            $expected = array_replace($values, array(
                'capabilities' => $values['capabilities'] ?? array(),
                'refund_contract_version' => $values['refund_contract_version'] ?? null,
                'refunds_enabled' => ($values['refunds_enabled'] ?? null) === true,
            ));
            foreach ($expected as $field => $value) {
                assertSameValue($value, $payload['environments'][$environment][$field], 'Encrypted payload preserves ' . $environment . '.' . $field);
                assertSameValue($value, $loaded[$environment][$field], 'Reload preserves ' . $environment . '.' . $field);
            }
            foreach (array('api_secret', 'webhook_secret') as $field) {
                assertSameValue(false, strpos($encoded, $values[$field]), 'Secrets stay encrypted.');
            }
        }
        $config = \PaymosCsCart\Config::fromProcessorParams(cscart_processor_params());
        assertSameValue('pk_test_connect', $config->clientConfig()->apiKey(), 'Connect resets cached credentials.');
        assertSameValue('sk_test_connect', $config->clientConfig()->apiSecret(), 'The original API secret reaches the client.');
        assertSameValue(array('sandbox' => 'whsec_sandbox_connect', 'live' => 'whsec_live_connect'),
            $config->webhookSecrets(), 'Both webhook secrets stay available.');

        // Refund fixture runs scoped to company_id = 3.
        CsCartConnectRegistry::$companyId = 3;
        list($db, $store, $unusedAdapter, $http, $native) = cscart_refund_fixture();
        $GLOBALS['cscart_connect_native'] = $native->context;
        $nativeDb = new CsCartConnectNativeDb();
        $context = \PaymosCsCart\RefundNative::load(42, $nativeDb);
        assertSameValue($loaded, $context['connection'], 'RefundNative passes the stored connection to the adapter.');
        $transport = new CsCartConnectRefundTransport($http);
        $adapter = new \PaymosCsCart\RefundAdapter($store,
            static function ($orderId) use ($nativeDb) { return \PaymosCsCart\RefundNative::load($orderId, $nativeDb); },
            static function ($environment, array $params) use ($transport) {
                $config = \PaymosCsCart\Config::fromProcessorParams($params)->clientConfigForEnvironment($environment);
                return new \Paymos\Client($config, $transport);
            });
        if ($reason === null) {
            $intent = $adapter->submit(42, 'full', 'connect-refund-token-01');
            assertSameValue('created', $intent->cashState(), 'Stored capability permits the refund.');
            assertSameValue(1, count($http->posts), 'Exactly one refund is submitted.');
        } else {
            try {
                $adapter->submit(42, 'full', 'connect-refund-token-01');
                throw new RuntimeException('Expected refund refusal.');
            } catch (RuntimeException $error) {
                assertSameValue($reason, $error->getMessage(), 'Stored metadata determines the refusal.');
            }
            assertSameValue(0, $transport->calls, 'Refusal precedes every refund and invoice HTTP request.');
            assertSameValue(array(), $db->intents, 'Refusal does not create a refund intent.');
        }
        echo 'PASS Connect ' . $case . "\n";
    } catch (Throwable $error) {
        fwrite(STDERR, 'FAIL Connect ' . $case . ': ' . $error->getMessage() . "\n");
        exit(1);
    }
});

require PAYMOS_CSCART_ADDON_DIR . 'controllers/backend/paymos.php';
