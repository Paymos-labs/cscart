<?php

declare(strict_types=1);

namespace PaymosCsCart;

final class NativeRefundGuard
{
    public static function blocksCreditMemo(int $orderId, array $order, string $status): bool
    {
        $params = fn_get_status_params($status);
        if (($params['appearance_type'] ?? '') !== 'C') {
            return false;
        }

        $processor = fn_get_processor_data((int) ($order['payment_id'] ?? 0));
        if (is_array($processor)
            && ($processor['processor_script'] ?? '') === 'paymos.php'
            && ($processor['addon'] ?? '') === 'paymos') {
            return true;
        }

        // Changing the payment method must not erase the original Paymos binding.
        // For Multi-Vendor split child orders, the Paymos invoice lives on parent_order_id.
        $parentOrderId = isset($order['parent_order_id']) && is_scalar($order['parent_order_id'])
            ? (int) $order['parent_order_id']
            : 0;
        if ($parentOrderId > 0 && $parentOrderId !== $orderId) {
            return (bool) db_get_field(
                'SELECT id FROM ?:paymos_invoices WHERE cscart_order_id = ?i OR cscart_order_id = ?i LIMIT 1',
                $orderId,
                $parentOrderId
            );
        }

        return (bool) db_get_field('SELECT id FROM ?:paymos_invoices WHERE cscart_order_id = ?i LIMIT 1', $orderId);
    }
}
