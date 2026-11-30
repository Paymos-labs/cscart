<?php

declare(strict_types=1);

namespace PaymosCsCart;

use Tygh\Registry;

/**
 * Read-only buyer return/cancel handler for CS-Cart payment_notification
 * redirects. Never mutates order status — signed webhooks are the sole payment
 * authority.
 */
final class ReturnFlow
{
    public const SESSION_ORDER_KEY = 'paymos_pending_order_id';

    public static function signToken(int $orderId, ?string $secret = null): string
    {
        if ($orderId < 1) {
            return '';
        }
        $key = $secret !== null ? trim($secret) : self::cryptKey();
        if ($key === '') {
            return '';
        }
        return hash_hmac('sha256', 'paymos_cscart_return:' . $orderId, $key);
    }

    public static function verifyToken(int $orderId, string $token, ?string $secret = null): bool
    {
        if ($orderId < 1 || $token === '') {
            return false;
        }
        $expected = self::signToken($orderId, $secret);
        return $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * Remember the order placed by this buyer session before redirecting to Paymos.
     *
     * @param mixed $session
     */
    public static function rememberOrder(&$session, int $orderId): void
    {
        if ($orderId < 1) {
            return;
        }
        if (is_array($session) || $session instanceof \ArrayAccess) {
            $session[self::SESSION_ORDER_KEY] = $orderId;
        }
    }

    /**
     * @param mixed $session
     */
    public static function clearRememberedOrder(&$session): void
    {
        if (is_array($session) || $session instanceof \ArrayAccess) {
            unset($session[self::SESSION_ORDER_KEY]);
        }
    }

    /**
     * Resolve and authorize the order id for a browser return redirect without
     * trusting arbitrary query parameters.
     *
     * @param array<string, mixed> $request
     * @param mixed                $session
     * @param array<string, mixed> $auth
     * @param callable|null        $orderLoader
     * @param string|null          $secret
     */
    public static function resolveVerifiedOrderId(
        array $request,
        $session,
        array $auth = array(),
        ?callable $orderLoader = null,
        ?string $secret = null
    ): int {
        $sessionOrderId = 0;
        if ((is_array($session) || $session instanceof \ArrayAccess) && isset($session[self::SESSION_ORDER_KEY]) && is_scalar($session[self::SESSION_ORDER_KEY])) {
            $sessionOrderId = (int) $session[self::SESSION_ORDER_KEY];
        }

        $requestedOrderId = isset($request['order_id']) && is_scalar($request['order_id'])
            ? (int) $request['order_id']
            : 0;

        if ($requestedOrderId < 1) {
            return $sessionOrderId > 0 ? $sessionOrderId : 0;
        }

        // 1. Matches the order placed by this buyer session.
        if ($sessionOrderId > 0 && $sessionOrderId === $requestedOrderId) {
            return $requestedOrderId;
        }

        // 2. Present in CS-Cart's placed_orders / cart processed_order_id session lists.
        if (is_array($session) || $session instanceof \ArrayAccess) {
            $placed = isset($session['placed_orders']) && is_array($session['placed_orders'])
                ? $session['placed_orders']
                : array();
            foreach ($placed as $placedId) {
                if (is_scalar($placedId) && (int) $placedId === $requestedOrderId) {
                    return $requestedOrderId;
                }
            }
            $processed = isset($session['cart']['processed_order_id']) && is_array($session['cart']['processed_order_id'])
                ? $session['cart']['processed_order_id']
                : array();
            foreach ($processed as $processedId) {
                if (is_scalar($processedId) && (int) $processedId === $requestedOrderId) {
                    return $requestedOrderId;
                }
            }
        }

        // 3. Valid signed HMAC return token.
        $token = isset($request['token']) && is_scalar($request['token']) ? trim((string) $request['token']) : '';
        if ($token !== '' && self::verifyToken($requestedOrderId, $token, $secret)) {
            return $requestedOrderId;
        }

        // 4. Logged-in buyer matches the order's user_id.
        $authUserId = isset($auth['user_id']) && is_scalar($auth['user_id']) ? (int) $auth['user_id'] : 0;
        if ($authUserId > 0) {
            $order = null;
            if ($orderLoader !== null) {
                $order = call_user_func($orderLoader, $requestedOrderId);
            } elseif (function_exists('fn_get_order_info')) {
                $order = fn_get_order_info($requestedOrderId);
            }
            if (is_array($order) && isset($order['user_id']) && (int) $order['user_id'] === $authUserId) {
                return $requestedOrderId;
            }
        }

        return 0;
    }

    /**
     * Dispatch a verified read-only return or cancel redirect via CS-Cart's
     * order placement routines. Never calls fn_finish_payment or changes status.
     *
     * @param string               $mode
     * @param array<string, mixed> $request
     * @param mixed                $session
     * @param array<string, mixed> $auth
     * @param callable|null        $orderLoader
     * @param string|null          $secret
     * @return array{action: string, order_id: int}
     */
    public static function handle(
        string $mode,
        array $request,
        &$session,
        array $auth = array(),
        ?callable $orderLoader = null,
        ?string $secret = null
    ): array {
        if ($mode === 'cancel') {
            self::clearRememberedOrder($session);
            if (function_exists('fn_order_placement_routines')) {
                fn_order_placement_routines('checkout_redirect');
            } elseif (function_exists('fn_redirect')) {
                fn_redirect('checkout.checkout');
            }
            return array('action' => 'checkout_redirect', 'order_id' => 0);
        }

        $orderId = self::resolveVerifiedOrderId($request, $session, $auth, $orderLoader, $secret);
        self::clearRememberedOrder($session);

        if ($orderId > 0) {
            $order = $orderLoader !== null
                ? call_user_func($orderLoader, $orderId)
                : (function_exists('fn_get_order_info') ? fn_get_order_info($orderId) : array('order_id' => $orderId));
            if (is_array($order) && count($order) > 0) {
                if (function_exists('fn_order_placement_routines')) {
                    fn_order_placement_routines('route', $orderId);
                } elseif (function_exists('fn_redirect')) {
                    fn_redirect('checkout.complete?order_id=' . $orderId);
                }
                return array('action' => 'route', 'order_id' => $orderId);
            }
        }

        if (function_exists('fn_order_placement_routines')) {
            fn_order_placement_routines('checkout_redirect');
        } elseif (function_exists('fn_redirect')) {
            fn_redirect('checkout.checkout');
        }
        return array('action' => 'checkout_redirect', 'order_id' => 0);
    }

    private static function cryptKey(): string
    {
        if (!class_exists('Tygh\\Registry')) {
            return '';
        }
        $key = Registry::get('config.crypt_key');
        return is_scalar($key) ? trim((string) $key) : '';
    }
}
