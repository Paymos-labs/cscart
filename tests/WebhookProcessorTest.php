<?php

declare(strict_types=1);

use Paymos\Webhook\InMemoryEventStore;
use PaymosCsCart\InMemoryInvoiceStore;
use PaymosCsCart\WebhookProcessor;

function test_cscart_webhook_evidence_mismatches_are_400_and_leave_delivery_retryable()
{
    foreach (array('project', 'invoice', 'snapshot_environment', 'payload_environment') as $case) {
        cscart_checkout_config_for_renewal();
        $store = new InMemoryInvoiceStore();
        $row = array('cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123',
            'external_order_id' => 'cscart_42_0', 'environment' => 'sandbox', 'project_id' => 'prj_123',
            'amount' => '100.00', 'currency' => 'USD', 'payment_url' => 'https://paymos.test/pay/inv_123',
            'status' => 'awaiting_client', 'renew_count' => 0);
        if ($case === 'snapshot_environment') { $row['environment'] = 'live'; }
        $store->save($row);
        $event = cscart_invoice_event('evt_bad_evidence_' . $case, 'invoice.paid', 'paid');
        if ($case === 'project') { $event['data']['project_id'] = 'prj_other'; }
        if ($case === 'invoice') { $event['data']['invoice_id'] = 'inv_other'; }
        if ($case === 'payload_environment') { $event['data']['is_test'] = false; }
        $adapter = new FakeCsCartAdapter();
        $events = new CommitAwareTestEventStore();
        $processor = new WebhookProcessor($adapter, $store, $events,
            static function () { return cscart_reverse_verification_client(); });
        $body = json_encode($event);
        $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
        assertSameValue(400, $result->statusCode(), 'Explicit invoice evidence mismatch must be a 400: ' . $case);
        assertSameValue(0, count($adapter->finished), 'Mismatched evidence cannot alter the native payment.');
        assertSameValue(false, isset($events->events[$event['event_id']]), 'Rejected evidence must not consume its event ID.');
        $row['environment'] = 'sandbox';
        $store->save($row);
        $corrected = json_encode(cscart_invoice_event($event['event_id'], 'invoice.paid', 'paid'));
        $result = $processor->handle($corrected, cscart_signed_header('whsec_sandbox', $corrected, 1709000000), cscart_processor_params(), 1709000000);
        assertSameValue(200, $result->statusCode(), 'Corrected evidence can retry the same event.');
        assertSameValue(1, count($adapter->finished), 'Recovery completes payment once.');
    }
}

function test_cscart_webhook_database_failure_remains_500()
{
    cscart_checkout_config_for_renewal();
    $events = new class implements \Paymos\Webhook\EventStoreInterface {
        public function remember($eventId, $ttlSeconds) { throw new RuntimeException('Storage unavailable.'); }
    };
    $body = json_encode(cscart_invoice_event('evt_storage_failed', 'invoice.paid', 'paid'));
    $adapter = new FakeCsCartAdapter();
    $result = (new WebhookProcessor($adapter, new InMemoryInvoiceStore(), $events))->handle(
        $body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
    assertSameValue(500, $result->statusCode(), 'Storage failures retain server-error classification.');
    assertSameValue(0, count($adapter->finished), 'Unavailable storage cannot finish a native payment.');
}

function test_cscart_webhook_finishes_paid_order_after_verified_webhook_and_reverse_lookup()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'mode' => 'sandbox',
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $processor = new WebhookProcessor(
        $adapter,
        $store,
        new InMemoryEventStore(),
        static function () {
            return cscart_reverse_verification_client();
        }
    );

    $body = json_encode(cscart_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'CS-Cart paid webhook must be accepted.');
    assertSameValue(42, $adapter->finished[0]['order_id'], 'CS-Cart paid webhook must finish the matching order.');
    assertSameValue('P', $adapter->finished[0]['response']['order_status'], 'CS-Cart paid webhook must use paid status.');
    assertSameValue('inv_123', $adapter->finished[0]['response']['transaction_id'], 'CS-Cart paid webhook must use invoice id as transaction id.');
}

function test_cscart_webhook_preserves_three_decimal_amount_in_native_guard()
{
    cscart_checkout_config_for_renewal();
    foreach (array('10.001', '10.002') as $nativeAmount) {
        $store = new InMemoryInvoiceStore();
        $store->save(array('cscart_order_id' => 42, 'paymos_invoice_id' => 'inv_123',
            'external_order_id' => 'cscart_42_0', 'environment' => 'sandbox', 'project_id' => 'prj_123',
            'amount' => '10.001', 'currency' => 'BHD', 'payment_url' => 'https://paymos.test/pay/inv_123',
            'status' => 'awaiting_client', 'renew_count' => 0));
        $adapter = new FakeCsCartAdapter();
        $adapter->orders[42]['total'] = $nativeAmount;
        $adapter->orders[42]['currency'] = 'BHD';
        $event = cscart_invoice_event('evt_precision', 'invoice.paid', 'paid', array(
            'data' => array('order' => array('amount' => '10.001', 'currency' => 'BHD'))));
        $processor = new WebhookProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($event) {
            return new Paymos\Client(new Paymos\ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test', 30),
                new Paymos\Http\MockTransport(array(new Paymos\Http\HttpResponse(200, json_encode($event['data']), array()))));
        });
        $body = json_encode($event);
        $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
        if ($nativeAmount === '10.001') {
            assertSameValue(200, $result->statusCode(), 'Exact BHD amount must be accepted.');
            assertSameValue(1, count($adapter->finished), 'Matching amount completes once.');
        } else {
            assertSameValue(400, $result->statusCode(), 'Third decimal drift must be rejected.');
            assertSameValue(0, count($adapter->finished), 'Changed amount must never complete payment.');
            assertSameValue('awaiting_client', $store->findByExternalOrderId('cscart_42_0')['status'], 'Rejected payment remains retryable.');
        }
    }
}

function test_cscart_webhook_uses_confirmed_transfer_hash_as_transaction_id()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'mode' => 'sandbox',
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $processor = new WebhookProcessor(
        $adapter,
        $store,
        new InMemoryEventStore(),
        static function () {
            return cscart_reverse_verification_client();
        }
    );

    $body = json_encode(cscart_invoice_event('evt_paid_tx', 'invoice.paid', 'paid', array(
        'data' => array(
            'payment' => array(
                'transfers' => array(
                    array('tx_hash' => '0xconfirming', 'status' => 'confirming'),
                    array('tx_hash' => '0xconfirmed', 'status' => 'confirmed'),
                ),
            ),
        ),
    )));
    $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'CS-Cart paid webhook with transfers must be accepted.');
    assertSameValue('0xconfirmed', $adapter->finished[0]['response']['transaction_id'], 'Transaction id must be the latest confirmed on-chain tx hash, not the invoice id.');
}

function test_cscart_webhook_rejects_missing_webhook_mode()
{
    $processor = new WebhookProcessor(
        new FakeCsCartAdapter(),
        new InMemoryInvoiceStore(),
        new InMemoryEventStore(),
        static function () {
            return new FakePaymosClient();
        }
    );

    $result = $processor->handleMode('', '{}', '', cscart_processor_params(), 1709000000);

    assertSameValue(400, $result->statusCode(), 'CS-Cart callback must require mode=webhook.');
}

function test_cscart_webhook_is_idempotent_for_duplicate_events()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'mode' => 'sandbox',
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $processor = new WebhookProcessor(
        $adapter,
        $store,
        new InMemoryEventStore(),
        static function () {
            return cscart_reverse_verification_client();
        }
    );

    $body = json_encode(cscart_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = cscart_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $signature, cscart_processor_params(), 1709000000);
    $second = $processor->handle($body, $signature, cscart_processor_params(), 1709000000);

    assertSameValue(200, $first->statusCode(), 'First CS-Cart webhook must be accepted.');
    assertSameValue(200, $second->statusCode(), 'Duplicate CS-Cart webhook must be accepted.');
    assertSameValue(1, count($adapter->finished), 'Duplicate CS-Cart webhook must not finish the order twice.');
}

function test_cscart_webhook_does_not_roll_back_paid_order_on_late_cancel()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'paid',
        'renew_count' => 0,
    ));

    // The order is already in the paid status 'P'.
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42]['status'] = 'P';

    $processor = new WebhookProcessor(
        $adapter,
        $store,
        new InMemoryEventStore(),
        static function () {
            return new Paymos\Client(
                new Paymos\ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test', 30),
                new Paymos\Http\MockTransport(array(
                    new Paymos\Http\HttpResponse(200, json_encode(array(
                        'invoice_id' => 'inv_123',
                        'project_id' => 'prj_123',
                        'status' => 'cancelled',
                        'is_test' => true,
                        'order' => array(
                            'external_id' => 'cscart_42_0',
                            'amount' => '100',
                            'currency' => 'USD',
                        ),
                    )), array()),
                )),
                static function () {
                    return 1709000000;
                }
            );
        }
    );

    $body = json_encode(cscart_invoice_event('evt_late_cancel', 'invoice.cancelled', 'cancelled'));
    $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'Late cancel after paid must still ack with 200.');
    assertSameValue(0, count($adapter->finished), 'Late cancel must NOT downgrade an already-paid order.');
}

final class FakeCsCartAdapter implements PaymosCsCart\CsCartAdapterInterface
{
    public $failBeforePayment = false;
    public $failAfterPayment = false;
    /** @var array<int, array<string, mixed>> */
    public $orders = array();

    /** @var array<int, array<string, mixed>> */
    public $processorParamsByOrder = array();

    /** @var array<int, array<int, array<string, mixed>>> */
    public $childOrdersByParent = array();

    /**
     * Simulates CS-Cart's single-use ?:order_data.type = 'S' session row per order.
     *
     * @var array<int, bool>
     */
    public $orderSessions = array();

    /** @var array<int, array<string, mixed>> */
    public $finished = array();

    /** @var array<int, array<string, mixed>> */
    public $noted = array();

    /** @var array<int, array<string, mixed>> */
    public $logs = array();

    public function __construct()
    {
        $this->orders[42] = cscart_order();
        $this->orderSessions[42] = true;
    }

    public function getOrder($orderId)
    {
        return isset($this->orders[(int) $orderId]) ? $this->orders[(int) $orderId] : array();
    }

    public function getProcessorParams($orderId)
    {
        $id = (int) $orderId;
        return isset($this->processorParamsByOrder[$id]) ? $this->processorParamsByOrder[$id] : array();
    }

    public function getChildOrders($parentOrderId)
    {
        $id = (int) $parentOrderId;
        return isset($this->childOrdersByParent[$id]) ? $this->childOrdersByParent[$id] : array();
    }

    public function finishPayment($orderId, array $ppResponse)
    {
        $id = (int) $orderId;
        if ($this->failBeforePayment) {
            $this->failBeforePayment = false;
            throw new RuntimeException('Failure before CMS payment');
        }
        $usedFinishPayment = !empty($this->orderSessions[$id]);
        if ($usedFinishPayment) {
            unset($this->orderSessions[$id]);
        }
        $this->finished[] = array(
            'order_id' => $id,
            'response' => $ppResponse,
            'via' => $usedFinishPayment ? 'fn_finish_payment' : 'fn_change_order_status',
        );
        if (($this->orders[$id]['is_parent_order'] ?? 'N') === 'Y' && isset($this->childOrdersByParent[$id])) {
            foreach ($this->childOrdersByParent[$id] as &$child) {
                $child['status'] = $ppResponse['order_status'];
            }
            unset($child);
        } else {
            $this->orders[$id]['status'] = $ppResponse['order_status'];
        }
        if ($this->failAfterPayment) {
            $this->failAfterPayment = false;
            throw new RuntimeException('Failure after CMS payment');
        }
    }

    public function notePayment($orderId, array $ppResponse)
    {
        $id = (int) $orderId;
        $notePayload = $ppResponse;
        unset($notePayload['order_status']);
        $this->noted[] = array(
            'order_id' => $id,
            'response' => $notePayload,
        );
    }

    public function log($message, array $context = array())
    {
        $this->logs[] = array(
            'message' => (string) $message,
            'context' => $context,
        );
    }
}

function cscart_reverse_verification_client($status = 'paid', array $overrides = array())
{
    $payload = array_replace_recursive(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => $status,
        'is_test' => true,
        'order' => array(
            'external_id' => 'cscart_42_0',
            // Server trims trailing zeros ("100.00" -> "100"); the snapshot
            // is "100.00". Reverse-verify must treat them equal.
            'amount' => '100',
            'currency' => 'USD',
        ),
    ), $overrides);

    return new Paymos\Client(
        new Paymos\ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test', 30),
        new Paymos\Http\MockTransport(array(
            new Paymos\Http\HttpResponse(200, json_encode($payload), array()),
        )),
        static function () {
            return 1709000000;
        }
    );
}

function test_cscart_webhook_ignores_a_stale_event_after_a_failed_invoice()
{
    // BUG-135: the invoice already ended underpaid and the order is Failed
    // ('F'). A delayed underpaid_waiting must not finish the payment again.
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'underpaid',
        'renew_count' => 0,
    ));
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42]['status'] = 'F';

    $body = json_encode(cscart_invoice_event('evt_stale', 'invoice.underpaid_waiting', 'underpaid_waiting'));
    $result = (new WebhookProcessor($adapter, $store, new InMemoryEventStore()))
        ->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'a stale event is acknowledged, not retried.');
    assertSameValue(0, count($adapter->finished), 'a stale event after a final status must not move the order.');
    assertSameValue('underpaid', $store->findByExternalOrderId('cscart_42_0')['status'], 'the final status must stay recorded.');
}

final class CommitAwareTestEventStore implements Paymos\Webhook\CommitAwareEventStoreInterface
{
    /** @var array<string, bool> event id => committed */
    public $events = array();

    /** @var string */
    private $pending = '';

    public function remember($eventId, $ttlSeconds)
    {
        if (array_key_exists((string) $eventId, $this->events)) {
            return false;
        }
        $this->events[(string) $eventId] = false;
        $this->pending = (string) $eventId;
        return true;
    }

    public function isCommitted($eventId)
    {
        return !empty($this->events[(string) $eventId]);
    }

    public function commit()
    {
        if ($this->pending !== '') {
            $this->events[$this->pending] = true;
            $this->pending = '';
        }
    }

    public function release()
    {
        if ($this->pending !== '') {
            unset($this->events[$this->pending]);
            $this->pending = '';
        }
    }
}

function test_cscart_webhook_answers_409_while_the_event_is_still_being_processed()
{
    // BUG-103: another delivery of this event holds the lock and has not
    // finished. A 200 "duplicate" would mark it delivered — lost if that
    // delivery then fails. Answer 409 and leave the lock alone.
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");
    $events = new CommitAwareTestEventStore();
    $events->events['evt_inflight'] = false;
    $adapter = new FakeCsCartAdapter();

    $body = json_encode(cscart_invoice_event('evt_inflight', 'invoice.paid', 'paid'));
    $result = (new WebhookProcessor($adapter, new InMemoryInvoiceStore(), $events))
        ->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(409, $result->statusCode(), 'an event still in flight must be answered non-2xx so the server retries.');
    assertSameValue(true, array_key_exists('evt_inflight', $events->events), 'the retry must not release the lock the first delivery still holds.');
    assertSameValue(0, count($adapter->finished), 'nothing may be applied while the event is in flight.');
}

function test_cscart_webhook_blocks_sandbox_settlement_in_live_mode_including_multivendor_children()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
            'live' => array(
                'base_url' => 'https://api.paymos.live',
                'api_key' => 'pk_live_123',
                'api_secret' => 'sk_live_123',
                'project_id' => 'prj_live_123',
                'webhook_secret' => 'whsec_live',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 100,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_100_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $adapter->orders[100] = cscart_order(array('order_id' => 100, 'status' => 'T', 'is_parent_order' => 'Y'));
    $adapter->childOrdersByParent[100] = array(
        array('order_id' => 101, 'status' => 'O', 'parent_order_id' => 100),
        array('order_id' => 102, 'status' => 'O', 'parent_order_id' => 100),
    );
    // Simulate production payments/paymos.php path: empty initial processorParams,
    // resolved per-order after HMAC verification showing mode='live'.
    $adapter->processorParamsByOrder[100] = cscart_processor_params(array('mode' => 'live'));

    $events = new CommitAwareTestEventStore();
    $processor = new WebhookProcessor($adapter, $store, $events, static function () {
        throw new RuntimeException('Cross-env mismatch must block before reverse verification.');
    });

    $body = json_encode(cscart_invoice_event('evt_sbx_in_live_mv', 'invoice.paid', 'paid', array(
        'data' => array('order' => array('external_id' => 'cscart_100_0')),
    )));
    $sig = cscart_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $sig, array(), 1709000000);
    assertSameValue(200, $first->statusCode(), 'Sandbox paid during live mode must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $first->body(), 'Response must indicate environment_mismatch.');
    assertTrueValue(!empty($events->events['evt_sbx_in_live_mv']), 'Mismatch event must commit dedup to avoid retry storm.');
    assertSameValue(0, count($adapter->finished), 'Sandbox paid during live mode must NEVER call finishPayment.');
    assertSameValue('O', $adapter->childOrdersByParent[100][0]['status'], 'First Multi-Vendor child order must stay Open (O).');
    assertSameValue('O', $adapter->childOrdersByParent[100][1]['status'], 'Second Multi-Vendor child order must stay Open (O).');
    assertSameValue('awaiting_client', $store->findByExternalOrderId('cscart_100_0')['status'], 'Snapshot must remain non-paid.');
    assertSameValue(1, count($adapter->noted), 'Settlement mismatch must record manual-review note via notePayment.');
    assertContainsValue('sandbox', $adapter->noted[0]['response']['reason_text'], 'Review note must name attempt environment.');
    assertContainsValue('live', $adapter->noted[0]['response']['reason_text'], 'Review note must name active environment.');
    assertSameValue('environment_mismatch', $adapter->logs[0]['context']['reason'], 'Mismatch must be logged.');

    // Duplicate redelivery is acknowledged cleanly without re-noting or finishing.
    $second = $processor->handle($body, $sig, array(), 1709000000);
    assertSameValue(200, $second->statusCode(), 'Retry of committed mismatch event returns 200.');
    assertTrueValue($second->isDuplicate(), 'Retry is deduplicated.');
    assertSameValue(0, count($adapter->finished), 'Retry never calls finishPayment.');
    assertSameValue(1, count($adapter->noted), 'Retry does not duplicate review note.');

    // Non-settlement sandbox event while mode=live is ignored without mutating order or snapshot.
    $confBody = json_encode(cscart_invoice_event('evt_sbx_conf_in_live', 'invoice.confirming', 'confirming', array(
        'data' => array('order' => array('external_id' => 'cscart_100_0')),
    )));
    $confRes = $processor->handle($confBody, cscart_signed_header('whsec_sandbox', $confBody, 1709000000), array(), 1709000000);
    assertSameValue(200, $confRes->statusCode(), 'Non-settlement mismatch returns 200.');
    assertSameValue(0, count($adapter->finished), 'Non-settlement mismatch never calls finishPayment.');
    assertSameValue('awaiting_client', $store->findByExternalOrderId('cscart_100_0')['status'], 'Non-settlement mismatch leaves snapshot untouched.');
}

function test_cscart_webhook_holds_live_settlement_when_active_mode_is_sandbox()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
            'live' => array(
                'base_url' => 'https://api.paymos.live',
                'api_key' => 'pk_live_123',
                'api_secret' => 'sk_live_123',
                'project_id' => 'prj_live_123',
                'webhook_secret' => 'whsec_live',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_live_42',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'live',
        'project_id' => 'prj_live_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.live/pay/inv_live_42',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42]['status'] = 'O';
    $events = new CommitAwareTestEventStore();
    $processor = new WebhookProcessor($adapter, $store, $events);

    $body = json_encode(cscart_invoice_event('evt_live_in_sbx', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_live_42',
            'project_id' => 'prj_live_123',
            'is_test' => false,
        ),
    )));
    $result = $processor->handle(
        $body,
        cscart_signed_header('whsec_live', $body, 1709000000),
        cscart_processor_params(array('mode' => 'sandbox')),
        1709000000
    );

    assertSameValue(200, $result->statusCode(), 'Live paid during sandbox mode must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $result->body(), 'Response must report environment_mismatch.');
    assertSameValue(0, count($adapter->finished), 'Live paid during sandbox mode must not call finishPayment.');
    assertSameValue('O', $adapter->orders[42]['status'], 'Order must stay Open (O), neither paid nor failed/cancelled.');
    assertSameValue('awaiting_client', $store->findByExternalOrderId('cscart_42_0')['status'], 'Snapshot must remain open.');
    assertSameValue(1, count($adapter->noted), 'Live-in-sandbox must record manual-review note.');
    assertContainsValue('inv_live_42', $adapter->noted[0]['response']['reason_text'], 'Review note must name the live Paymos invoice.');
}

function test_cscart_webhook_order_scoped_params_override_ambient_caller_params()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
            'live' => array(
                'base_url' => 'https://api.paymos.live',
                'api_key' => 'pk_live_123',
                'api_secret' => 'sk_live_123',
                'project_id' => 'prj_live_123',
                'webhook_secret' => 'whsec_live',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42]['status'] = 'O';
    // Order #42 belongs to a LIVE payment method, even if caller passes ambient sandbox params
    // loaded from an attacker-supplied $_REQUEST['order_id'] / $_REQUEST['payment_id'].
    $adapter->processorParamsByOrder[42] = cscart_processor_params(array('mode' => 'live'));

    $events = new CommitAwareTestEventStore();
    $processor = new WebhookProcessor($adapter, $store, $events, static function () {
        throw new RuntimeException('Order-scoped live mode must block before reverse verification.');
    });

    $body = json_encode(cscart_invoice_event('evt_ambient_bypass', 'invoice.paid', 'paid'));
    $result = $processor->handle(
        $body,
        cscart_signed_header('whsec_sandbox', $body, 1709000000),
        cscart_processor_params(array('mode' => 'sandbox')),
        1709000000
    );

    assertSameValue(200, $result->statusCode(), 'Ambient sandbox params must not bypass order-scoped live mode.');
    assertContainsValue('environment_mismatch', $result->body(), 'Response must report environment_mismatch.');
    assertSameValue(0, count($adapter->finished), 'finishPayment must NOT be called when order-scoped mode is live.');
    assertSameValue('O', $adapter->orders[42]['status'], 'Order must remain Open.');
    assertSameValue(1, count($adapter->noted), 'Manual-review note must be recorded.');
}

function test_cscart_webhook_fails_closed_when_order_processor_params_missing_explicit_mode()
{
    paymos_cscart_reset_test_state();
    paymos_cscart_write_generated_config("array(
        'config_version' => 2,
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
            ),
        ),
    )");

    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42]['status'] = 'O';
    // Payment method deleted/replaced: getProcessorParams(42) returns [] and generated config has no top-level mode.
    $events = new CommitAwareTestEventStore();
    $processor = new WebhookProcessor($adapter, $store, $events, static function () {
        throw new RuntimeException('Missing explicit mode must fail closed before reverse verification.');
    });

    $body = json_encode(cscart_invoice_event('evt_missing_mode', 'invoice.paid', 'paid'));
    $result = $processor->handle(
        $body,
        cscart_signed_header('whsec_sandbox', $body, 1709000000),
        array(),
        1709000000
    );

    assertSameValue(200, $result->statusCode(), 'Missing explicit mode must fail closed with non-5xx 200.');
    assertContainsValue('environment_mismatch', $result->body(), 'Response must report environment_mismatch.');
    assertSameValue(0, count($adapter->finished), 'Missing explicit mode must NEVER default to sandbox and finish order.');
    assertSameValue('O', $adapter->orders[42]['status'], 'Order must stay Open.');
    assertSameValue(1, count($adapter->noted), 'Manual-review note must be recorded.');
}
