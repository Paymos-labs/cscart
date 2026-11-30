<?php

declare(strict_types=1);

namespace PaymosCsCart;

use Tygh\Registry;

/** Fresh native data, without order-status or payment completion hooks. */
final class RefundNative
{
    public static function load(int $orderId, RefundDatabase $db): array
    {
        if (!function_exists('fn_get_order_info') || !function_exists('fn_get_processor_data')) {
            throw new \RuntimeException('refund_native_unavailable');
        }
        $raw = $db->query('SELECT * FROM ?:orders WHERE order_id = ?i FOR UPDATE', $orderId)->row;
        $info = fn_get_order_info($orderId);
        if (!is_array($info) || !$raw) {
            throw new \RuntimeException('refund_order_missing');
        }
        // DECIMAL from the native row avoids float conversion in order presentation.
        $order = array_replace($info, $raw);
        $processor = fn_get_processor_data((int) ($order['payment_id'] ?? 0));
        if (!is_array($processor)) {
            $processor = array();
        }
        $params = isset($processor['processor_params']) && is_array($processor['processor_params'])
            ? $processor['processor_params']
            : array();
        $currency = defined('CART_PRIMARY_CURRENCY') ? (string) CART_PRIMARY_CURRENCY : '';
        $currencyRow = $db->query('SELECT decimals FROM ?:currencies WHERE currency_code = ?s', $currency)->row;
        $rows = $db->query('SELECT * FROM ?:paymos_invoices WHERE cscart_order_id = ?i ORDER BY id DESC LIMIT 2', $orderId)->rows;
        $manual = self::hasManualPaymentInfo($info);

        $rma = $db->query(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?s',
            $db->table('rma_returns')
        )->row;
        if ($rma && $db->query('SELECT return_id FROM ?:rma_returns WHERE order_id = ?i LIMIT 1', $orderId)->row) {
            $manual = true;
        }

        // Multi-Vendor parent orders (is_parent_order='Y', status='T') hold child sub-orders
        // whose statuses, payment_info, and RMAs must all be checked before refunding.
        $childOrders = array();
        if (($order['is_parent_order'] ?? 'N') === 'Y') {
            $childOrders = $db->query(
                'SELECT order_id, status FROM ?:orders WHERE parent_order_id = ?i ORDER BY order_id ASC',
                $orderId
            )->rows;
            foreach ($childOrders as $child) {
                $childId = isset($child['order_id']) ? (int) $child['order_id'] : 0;
                if ($childId < 1) {
                    continue;
                }
                $childInfo = fn_get_order_info($childId);
                if (is_array($childInfo) && self::hasManualPaymentInfo($childInfo)) {
                    $manual = true;
                }
                if ($rma && $db->query('SELECT return_id FROM ?:rma_returns WHERE order_id = ?i LIMIT 1', $childId)->row) {
                    $manual = true;
                }
            }
        }

        return array(
            'order' => $order,
            'child_orders' => $childOrders,
            'processor' => $processor,
            'params' => $params,
            'snapshot' => count($rows) ? $rows[0] : null,
            'currency' => $currency,
            'decimals' => isset($currencyRow['decimals']) ? (int) $currencyRow['decimals'] : null,
            'manual_refund' => $manual,
            'version' => defined('PRODUCT_VERSION') ? (string) PRODUCT_VERSION : '',
            'connection' => CredentialStore::loadCredentials(),
            'company_id' => (int) Registry::get('runtime.company_id'),
        );
    }

    /**
     * @param array<string, mixed> $info
     */
    private static function hasManualPaymentInfo(array $info): bool
    {
        if (!isset($info['payment_info']) || !is_array($info['payment_info'])) {
            return false;
        }
        foreach (array('refunded_amount', 'refund_amount') as $field) {
            if (isset($info['payment_info'][$field]) && is_scalar($info['payment_info'][$field])) {
                $val = trim((string) $info['payment_info'][$field]);
                if ($val !== '' && $val !== '0' && $val !== '0.00') {
                    return true;
                }
            }
        }
        return false;
    }
}
