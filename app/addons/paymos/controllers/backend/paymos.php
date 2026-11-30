<?php

declare(strict_types=1);

defined('BOOTSTRAP') or die('Access denied');

$requestMethod = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
    ? strtoupper($_SERVER['REQUEST_METHOD'])
    : 'GET';
$mode = isset($mode) && is_scalar($mode) ? (string) $mode : '';

if ($requestMethod !== 'POST' && $mode !== 'refunds') {
    return array(CONTROLLER_STATUS_DENIED);
}

require_once dirname(__DIR__, 2) . '/src/Autoloader.php';
\PaymosCsCart\Autoloader::register();

if (in_array($mode, array('refunds', 'refund', 'refund_reconcile'), true)) {
    $orderId = 0;
    try {
        $request = $requestMethod === 'POST' ? $_POST : $_GET;
        $orderId = isset($request['order_id']) && is_scalar($request['order_id']) ? (int) $request['order_id'] : 0;
        $authData = isset($auth) && is_array($auth) ? $auth : array();
        $userId = !empty($authData['user_id']) && is_scalar($authData['user_id']) ? (int) $authData['user_id'] : 0;
        $permission = defined('AREA') && AREA === 'A'
            && $userId > 0
            && function_exists('fn_check_permissions')
            && fn_check_permissions('paymos', $mode, 'admin', $requestMethod, array('order_id' => $orderId))
            && function_exists('fn_check_user_access')
            && fn_check_user_access($userId, 'edit_order');
        $securityHash = function_exists('fn_generate_security_hash') ? (string) fn_generate_security_hash() : '';
        \PaymosCsCart\RefundAdapter::assertAccess($authData, $requestMethod, $request, (bool) $permission, $securityHash);
        if ($requestMethod === 'POST') {
            \PaymosCsCart\RefundAdapter::assertRequest($request);
        }
        if ($orderId < 1) {
            throw new \RuntimeException('refund_order_missing');
        }
        \PaymosCsCart\RefundSchema::ensure();
        $refundStore = new \PaymosCsCart\RefundIntentStore();
        $refundAdapter = new \PaymosCsCart\RefundAdapter($refundStore);
        // Company and payment mapping are checked before either action, including recovery.
        $refundAdapter->assertOrderAccess($orderId);
        if ($mode === 'refund') {
            $refundMode = isset($request['refund_mode']) && is_string($request['refund_mode']) ? $request['refund_mode'] : '';
            $token = isset($request['request_token']) && is_string($request['request_token']) ? $request['request_token'] : '';
            $refundAdapter->submit($orderId, $refundMode, $token);
            return array(CONTROLLER_STATUS_REDIRECT, 'paymos.refunds?order_id=' . $orderId);
        }
        if ($mode === 'refund_reconcile') {
            $operationId = isset($request['operation_id']) && is_string($request['operation_id']) ? trim($request['operation_id']) : '';
            if ($operationId === '' || $refundStore->getIntent($operationId)->paymentKey() !== 'cscart:' . $orderId) {
                throw new \RuntimeException('refund_order_scope_mismatch');
            }
            $refundAdapter->reconcile($operationId);
            return array(CONTROLLER_STATUS_REDIRECT, 'paymos.refunds?order_id=' . $orderId);
        }
        \Tygh\Tygh::$app['view']->assign('paymos_refund_security_hash', $securityHash);
        \Tygh\Tygh::$app['view']->assign('paymos_refund_panel', $refundAdapter->panel($orderId));
        return array(CONTROLLER_STATUS_OK);
    } catch (\Throwable $exception) {
        $errorCode = $exception->getMessage();
        if (function_exists('fn_set_notification')) {
            $refundNotices = array(
                'refunds' => 'paymos.refunds_open_failed',
                'refund' => 'paymos.refund_request_failed',
                'refund_reconcile' => 'paymos.refund_check_failed',
            );
            fn_set_notification(
                'E',
                __('error'),
                $errorCode === 'refund_reconnect_required'
                    ? __('paymos.refund_reconnect_required')
                    : __($refundNotices[$mode])
            );
        }
        error_log('[Paymos CS-Cart] ' . $errorCode);
        if (in_array($errorCode, array('refund_access_denied', 'refund_company_scope_mismatch', 'refund_order_scope_mismatch'), true)) {
            return array(CONTROLLER_STATUS_DENIED);
        }
        if ($mode !== 'refunds' && $orderId >= 1 && $errorCode !== 'refund_order_missing') {
            return array(CONTROLLER_STATUS_REDIRECT, 'paymos.refunds?order_id=' . $orderId);
        }
        return array(CONTROLLER_STATUS_REDIRECT, 'orders.manage');
    }
}

header('Content-Type: application/json');

$authData = isset($auth) && is_array($auth) ? $auth : array();
$userId = !empty($authData['user_id']) && is_scalar($authData['user_id']) ? (int) $authData['user_id'] : 0;
$expectedHash = function_exists('fn_generate_security_hash') ? (string) fn_generate_security_hash() : '';
$providedHash = isset($_POST['security_hash']) && is_string($_POST['security_hash']) ? $_POST['security_hash'] : '';
$companyId = class_exists('Tygh\\Registry') ? (int) \Tygh\Registry::get('runtime.company_id') : -1;

$connectAuthorized = defined('AREA') && AREA === 'A'
    && $requestMethod === 'POST'
    && $userId > 0
    && (($authData['user_type'] ?? '') === 'A')
    && function_exists('fn_check_user_access')
    && fn_check_user_access($userId, 'manage_payments')
    && function_exists('fn_check_permissions')
    && fn_check_permissions('paymos', $mode, 'admin', 'POST')
    && $expectedHash !== ''
    && $providedHash !== ''
    && hash_equals($expectedHash, $providedHash)
    && $companyId === 0;

if (!$connectAuthorized) {
    http_response_code(403);
    echo json_encode(array('error' => 'Access denied.'));
    exit;
}

$normalizeOriginUrl = static function (string $url): string {
    $url = rtrim(trim($url), '/');
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return $url;
    }
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower((string) $parts['host']);
    $normalized = $scheme . '://' . $host;
    if (isset($parts['port'])) {
        $port = (int) $parts['port'];
        if (!($scheme === 'https' && $port === 443) && !($scheme === 'http' && $port === 80)) {
            $normalized .= ':' . $port;
        }
    }
    if (isset($parts['path'])) {
        $normalized .= rtrim((string) $parts['path'], '/');
    }
    return $normalized;
};

try {
    $sourceUrl = rtrim((string) fn_url('', 'C', 'https'), '/');
    if ($sourceUrl === '' || stripos($sourceUrl, 'https://') !== 0) {
        throw new \RuntimeException('CS-Cart storefront URL must use HTTPS.');
    }
    $client = new \Paymos\Connect\DeviceConnectClient('https://app.paymos.io');
    if ($mode === 'connect_start') {
        // The admin page posts its own URL so approval can return the merchant to it.
        // Paymos drops it unless it shares an origin with the storefront URL above.
        $returnUrl = isset($_POST['paymos_return_url']) && is_scalar($_POST['paymos_return_url'])
            ? trim((string) $_POST['paymos_return_url'])
            : '';
        $state = $client->start('cscart', $sourceUrl, $returnUrl);
        \PaymosCsCart\CredentialStore::startAttempt($state);
        echo json_encode(array(
            'verification_url' => $state['verification_url'],
            'user_code' => $state['user_code'],
            'interval' => $state['interval'],
        ));
        exit;
    }
    if ($mode !== 'connect_poll') {
        throw new \RuntimeException('Invalid Paymos connection action.');
    }
    $state = \PaymosCsCart\CredentialStore::loadState();
    if (!isset($state['device_code'])) {
        throw new \RuntimeException('No active Paymos connection request.');
    }
    $deviceCode = (string) $state['device_code'];
    $result = $client->poll($deviceCode);
    if ($result['status'] === 'connected') {
        if (($result['plugin'] ?? '') !== 'cscart'
            || $normalizeOriginUrl((string) ($result['source_url'] ?? '')) !== $normalizeOriginUrl($sourceUrl)) {
            throw new \RuntimeException('Paymos connection response does not match this CS-Cart storefront.');
        }
        // Applied only if no newer attempt replaced this one during the poll.
        \PaymosCsCart\CredentialStore::whileCurrentAttempt($deviceCode, static function () use ($result) {
            \PaymosCsCart\CredentialStore::saveCredentials($result['credentials']);
            \PaymosCsCart\CredentialStore::clearState();
        });
        \PaymosCsCart\Config::resetForTests();
        echo json_encode(array('status' => 'connected'));
        exit;
    }
    if (in_array($result['status'], array('authorization_pending', 'slow_down'), true)) {
        echo json_encode(array('status' => $result['status']));
        exit;
    }
    \PaymosCsCart\CredentialStore::whileCurrentAttempt($deviceCode, static function () {
        \PaymosCsCart\CredentialStore::clearState();
    });
    throw new \RuntimeException('Paymos connection was denied or expired.');
} catch (\Throwable $exception) {
    $rawMessage = $exception->getMessage();
    error_log('[Paymos CS-Cart] Connect error (' . $mode . '): ' . $rawMessage);
    $safeMessages = array(
        'CS-Cart storefront URL must use HTTPS.',
        'Invalid Paymos connection action.',
        'No active Paymos connection request.',
        'Paymos connection response does not match this CS-Cart storefront.',
        'Paymos connection was denied or expired.',
        'This Paymos connection request was replaced by a newer one.',
        'Another Paymos connection change is in progress. Try again.',
        'Paymos connection could not be started.',
        'Paymos connection failed.',
    );
    if (in_array($rawMessage, $safeMessages, true)) {
        http_response_code(400);
        echo json_encode(array('error' => $rawMessage));
    } else {
        http_response_code(500);
        echo json_encode(array('error' => 'Paymos connection failed. Check the PHP error log for details.'));
    }
    exit;
}
