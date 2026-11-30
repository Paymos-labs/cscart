<?php

declare(strict_types=1);

defined('BOOTSTRAP') or die('Access denied');

require_once __DIR__ . '/src/NativeRefundGuard.php';

function fn_paymos_install()
{
    if (!function_exists('db_get_field') || !function_exists('db_query')) {
        return;
    }

    $processorData = array(
        'processor' => 'Paymos',
        'processor_script' => 'paymos.php',
        'processor_template' => 'views/orders/components/payments/cc_outside.tpl',
        'admin_template' => 'paymos.tpl',
        'callback' => 'Y',
        'type' => 'P',
        'addon' => 'paymos',
    );

    $processorId = (int) db_get_field(
        'SELECT processor_id FROM ?:payment_processors WHERE processor_script = ?s AND addon = ?s ORDER BY processor_id ASC LIMIT 1',
        'paymos.php',
        'paymos'
    );

    if ($processorId > 0) {
        db_query('UPDATE ?:payment_processors SET ?u WHERE processor_id = ?i', $processorData, $processorId);
    } else {
        $processorId = (int) db_query('INSERT INTO ?:payment_processors ?e', $processorData);
    }

    if ($processorId > 0) {
        $storedIds = db_get_field('SELECT value FROM ?:paymos_config WHERE name = ?s', 'disabled_payment_ids');
        if (is_string($storedIds) && $storedIds !== '') {
            $decoded = json_decode($storedIds, true);
            if (is_array($decoded)) {
                foreach ($decoded as $rawId) {
                    $paymentId = is_scalar($rawId) ? (int) $rawId : 0;
                    if ($paymentId > 0) {
                        db_query(
                            'UPDATE ?:payments SET processor_id = ?i WHERE payment_id = ?i AND (processor_id = 0 OR processor_id = ?i)',
                            $processorId,
                            $paymentId,
                            $processorId
                        );
                    }
                }
            }
            db_query('DELETE FROM ?:paymos_config WHERE name = ?s', 'disabled_payment_ids');
        }
    }

    require_once __DIR__ . '/src/Migrations.php';
    db_query('REPLACE INTO ?:paymos_config ?e', array(
        'name' => \PaymosCsCart\Migrations::SCHEMA_VERSION_KEY,
        'value' => \PaymosCsCart\Migrations::SCHEMA_VERSION,
    ));
}

function fn_paymos_uninstall()
{
    if (!function_exists('db_get_field') || !function_exists('db_query')) {
        return;
    }

    $processorId = (int) db_get_field(
        'SELECT processor_id FROM ?:payment_processors WHERE processor_script = ?s AND addon = ?s ORDER BY processor_id ASC LIMIT 1',
        'paymos.php',
        'paymos'
    );

    if ($processorId > 0) {
        if (function_exists('db_get_fields')) {
            $paymentIds = db_get_fields('SELECT payment_id FROM ?:payments WHERE processor_id = ?i', $processorId);
            if (is_array($paymentIds) && count($paymentIds) > 0) {
                db_query('REPLACE INTO ?:paymos_config ?e', array(
                    'name' => 'disabled_payment_ids',
                    'value' => json_encode(array_values(array_map('intval', $paymentIds))),
                ));
            }
        }
        // Disable Paymos payment methods without deleting ?:payment_processors or
        // orphaning historical ?:payments.processor_id references needed for refunds.
        db_query('UPDATE ?:payments SET status = ?s WHERE processor_id = ?i', 'D', $processorId);
    }
}

function fn_paymos_change_order_status_pre(
    $order_id,
    $status_to,
    $status_from,
    $force_notification,
    $place_order,
    $order_info,
    &$allow_status_update
) {
    if (!\PaymosCsCart\NativeRefundGuard::blocksCreditMemo((int) $order_id, (array) $order_info, (string) $status_to)) {
        return;
    }

    $allow_status_update = false;
    error_log('[Paymos CS-Cart] refund_access_denied order_id=' . (int) $order_id);
    if (function_exists('fn_set_notification')) {
        $fallback = 'The refund request did not complete; the reason is in the PHP error log. Check the refunds on this order before you try again.';
        $title = function_exists('__') ? (string) __('error') : 'Error';
        $message = function_exists('__') ? (string) __('paymos.refund_request_failed') : $fallback;
        if ($message === '' || $message === 'paymos.refund_request_failed' || $message === '_paymos.refund_request_failed') {
            $message = $fallback;
        }
        fn_set_notification('E', $title, $message);
    }
}
