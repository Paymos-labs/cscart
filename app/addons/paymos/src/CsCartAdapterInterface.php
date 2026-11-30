<?php

declare(strict_types=1);

namespace PaymosCsCart;

interface CsCartAdapterInterface
{
    public function getOrder($orderId);

    /**
     * Load verified Paymos processor_params for an order after HMAC verification.
     *
     * @param int $orderId
     * @return array<string, mixed>
     */
    public function getProcessorParams($orderId);

    /**
     * Load Multi-Vendor child orders for a parent order (is_parent_order = 'Y').
     *
     * @param int $parentOrderId
     * @return array<int, array<string, mixed>>
     */
    public function getChildOrders($parentOrderId);

    public function finishPayment($orderId, array $ppResponse);

    /**
     * Record payment info only (no fn_finish_payment or status transition).
     *
     * @param int $orderId
     * @param array<string, mixed> $ppResponse
     */
    public function notePayment($orderId, array $ppResponse);

    public function log($message, array $context = array());
}
