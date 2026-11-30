<?php

declare(strict_types=1);

namespace PaymosCsCart;

final class CsCartAdapter implements CsCartAdapterInterface
{
    public function getOrder($orderId)
    {
        if (!function_exists('fn_get_order_info')) {
            return array();
        }

        $order = fn_get_order_info((int) $orderId);
        return is_array($order) ? $order : array();
    }

    public function getProcessorParams($orderId)
    {
        $order = $this->getOrder($orderId);
        if (count($order) === 0 || !isset($order['payment_id']) || !function_exists('fn_get_processor_data')) {
            return array();
        }

        $processor = fn_get_processor_data((int) $order['payment_id']);
        if (!is_array($processor)
            || ($processor['processor_script'] ?? '') !== 'paymos.php'
            || ($processor['addon'] ?? '') !== 'paymos'
            || !isset($processor['processor_params'])
            || !is_array($processor['processor_params'])) {
            return array();
        }

        return $processor['processor_params'];
    }

    public function getChildOrders($parentOrderId)
    {
        if (!function_exists('db_get_array')) {
            return array();
        }

        $rows = db_get_array(
            'SELECT order_id, status, parent_order_id FROM ?:orders WHERE parent_order_id = ?i ORDER BY order_id ASC',
            (int) $parentOrderId
        );

        return is_array($rows) ? $rows : array();
    }

    public function finishPayment($orderId, array $ppResponse)
    {
        $orderId = (int) $orderId;
        $hasPendingSession = function_exists('db_get_field')
            ? (bool) db_get_field("SELECT order_id FROM ?:order_data WHERE order_id = ?i AND type = 'S'", $orderId)
            : function_exists('fn_finish_payment');

        if ($hasPendingSession && function_exists('fn_finish_payment')) {
            // CS-Cart's fn_finish_payment() writes payment info, transitions order
            // status (including Multi-Vendor child orders), fires notifications, and
            // deletes the single-use type='S' row. Never double-call
            // fn_update_order_payment_info() beforehand.
            fn_finish_payment($orderId, $ppResponse);
            return;
        }

        // Subsequent transitions (e.g. invoice.confirming -> invoice.paid) arrive
        // after CS-Cart already deleted ?:order_data.type = 'S', where
        // fn_finish_payment() would silently no-op.
        if (function_exists('fn_update_order_payment_info')) {
            fn_update_order_payment_info($orderId, $ppResponse);
        }

        $targetStatus = isset($ppResponse['order_status']) && is_scalar($ppResponse['order_status'])
            ? trim((string) $ppResponse['order_status'])
            : '';
        if ($targetStatus === '' || !function_exists('fn_change_order_status')) {
            return;
        }

        $notifications = function_exists('fn_get_notification_rules')
            ? fn_get_notification_rules(array(), true)
            : array();

        $order = $this->getOrder($orderId);
        if (($order['is_parent_order'] ?? 'N') === 'Y') {
            $children = $this->getChildOrders($orderId);
            if (count($children) > 0) {
                foreach ($children as $child) {
                    $childId = isset($child['order_id']) ? (int) $child['order_id'] : 0;
                    if ($childId > 0) {
                        if (function_exists('fn_update_order_payment_info')) {
                            fn_update_order_payment_info($childId, $ppResponse);
                        }
                        fn_change_order_status($childId, $targetStatus, '', $notifications);
                    }
                }
                return;
            }
        }

        fn_change_order_status($orderId, $targetStatus, '', $notifications);
    }

    public function notePayment($orderId, array $ppResponse)
    {
        $orderId = (int) $orderId;
        $notePayload = $ppResponse;
        unset($notePayload['order_status']);

        if (function_exists('fn_update_order_payment_info')) {
            fn_update_order_payment_info($orderId, $notePayload);
        }

        $order = $this->getOrder($orderId);
        if (($order['is_parent_order'] ?? 'N') === 'Y' && function_exists('fn_update_order_payment_info')) {
            foreach ($this->getChildOrders($orderId) as $child) {
                $childId = isset($child['order_id']) ? (int) $child['order_id'] : 0;
                if ($childId > 0) {
                    fn_update_order_payment_info($childId, $notePayload);
                }
            }
        }
    }

    public function log($message, array $context = array())
    {
        $line = '[Paymos CS-Cart] ' . (string) $message;
        if (count($context) > 0) {
            $line .= ' ' . json_encode($context);
        }

        error_log($line);
    }
}
