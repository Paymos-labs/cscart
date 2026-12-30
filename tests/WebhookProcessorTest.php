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

function test_cscart_webhook_blocks_reopening_terminal_non_open_single_and_multivendor_orders()
{
    // R6-A5-04: invoice.paid must NEVER reopen a Cancelled ('I'), Declined ('D'), Failed ('F'),
    // or custom configured cancelled/failed CS-Cart order (single or Multi-Vendor child).
    $singleCases = array(
        array('status' => 'I', 'params' => cscart_processor_params()),
        array('status' => 'D', 'params' => cscart_processor_params()),
        array('status' => 'F', 'params' => cscart_processor_params()),
        array('status' => 'X', 'params' => cscart_processor_params(array('cancelled_status' => 'X'))),
        array('status' => 'Y', 'params' => cscart_processor_params(array('failed_status' => 'Y'))),
    );

    foreach ($singleCases as $idx => $case) {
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
        $adapter->orders[42]['status'] = $case['status'];
        $adapter->processorParamsByOrder[42] = $case['params'];
        $events = new CommitAwareTestEventStore();
        $processor = new WebhookProcessor($adapter, $store, $events, static function () {
            return cscart_reverse_verification_client('paid');
        });

        $eventId = 'evt_terminal_single_' . $idx;
        $body = json_encode(cscart_invoice_event($eventId, 'invoice.paid', 'paid'));
        $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), $case['params'], 1709000000);

        assertSameValue(200, $result->statusCode(), 'Terminal non-open order status ' . $case['status'] . ' must ack with 200.');
        assertTrueValue(!empty($events->events[$eventId]), 'Terminal non-open order event must commit dedup.');
        assertSameValue(0, count($adapter->finished), 'Terminal non-open order status ' . $case['status'] . ' must NEVER call finishPayment.');
        assertSameValue($case['status'], $adapter->orders[42]['status'], 'Terminal non-open order status ' . $case['status'] . ' must remain unchanged.');
        assertSameValue(1, count($adapter->noted), 'Terminal non-open order status ' . $case['status'] . ' must record manual-review note via notePayment.');
        assertContainsValue('inv_123', $adapter->noted[0]['response']['reason_text'], 'Manual-review note must reference the Paymos invoice.');
        assertContainsValue($case['status'], $adapter->noted[0]['response']['reason_text'], 'Manual-review note must name the terminal order status.');
    }

    // Multi-Vendor parent order (status='T', is_parent_order='Y') with any child in I/D/F must NOT call finishPayment
    foreach (array('I', 'D', 'F') as $mvStatus) {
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
            'cscart_order_id' => 100,
            'paymos_invoice_id' => 'inv_mv_100',
            'external_order_id' => 'cscart_100_0',
            'environment' => 'sandbox',
            'project_id' => 'prj_123',
            'amount' => '100.00',
            'currency' => 'USD',
            'payment_url' => 'https://paymos.test/pay/inv_mv_100',
            'status' => 'awaiting_client',
            'renew_count' => 0,
        ));

        $adapter = new FakeCsCartAdapter();
        $adapter->orders[100] = cscart_order(array('order_id' => 100, 'status' => 'T', 'is_parent_order' => 'Y'));
        $adapter->childOrdersByParent[100] = array(
            array('order_id' => 101, 'status' => 'O', 'parent_order_id' => 100),
            array('order_id' => 102, 'status' => $mvStatus, 'parent_order_id' => 100),
        );
        $adapter->processorParamsByOrder[100] = cscart_processor_params();

        $events = new CommitAwareTestEventStore();
        $processor = new WebhookProcessor($adapter, $store, $events, static function () {
            return cscart_reverse_verification_client('paid', array(
                'invoice_id' => 'inv_mv_100',
                'order' => array('external_id' => 'cscart_100_0'),
            ));
        });

        $eventId = 'evt_terminal_mv_' . $mvStatus;
        $body = json_encode(cscart_invoice_event($eventId, 'invoice.paid', 'paid', array(
            'data' => array(
                'invoice_id' => 'inv_mv_100',
                'order' => array('external_id' => 'cscart_100_0'),
            ),
        )));
        $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

        assertSameValue(200, $result->statusCode(), 'Multi-Vendor child terminal status ' . $mvStatus . ' must ack with 200.');
        assertTrueValue(!empty($events->events[$eventId]), 'Multi-Vendor terminal guard must commit dedup.');
        assertSameValue(0, count($adapter->finished), 'Multi-Vendor child terminal status ' . $mvStatus . ' must NEVER call finishPayment.');
        assertSameValue('O', $adapter->childOrdersByParent[100][0]['status'], 'Open sibling child order must remain unchanged.');
        assertSameValue($mvStatus, $adapter->childOrdersByParent[100][1]['status'], 'Terminal child order must remain in ' . $mvStatus . '.');
        assertSameValue(1, count($adapter->noted), 'Multi-Vendor terminal guard must record manual-review note via notePayment.');
    }
}

function test_cscart_webhook_ignores_foreign_refund_with_200_and_commits_dedup()
{
    // R6-A5-05 / W5-PR-07: Signed withdrawal.* refund webhooks for unknown foreign invoices
    // (both WITH and WITHOUT external_order_id) must be cleanly ignored with HTTP 200 and
    // committed dedup (no HTTP 400 retry storm), while known-order mismatches still return 400.
    foreach (array('with_external_order_id' => 'other-store-refund-1', 'without_external_order_id' => null) as $case => $extId) {
        paymos_cscart_reset_test_state();
        PaymosCsCart\Config::useConfigForTests(array(
            'environments' => array(
                'sandbox' => array('webhook_secret' => 'whsec_sandbox'),
                'live' => array('webhook_secret' => 'whsec_live'),
            ),
        ));

        list($db, $store, $refundAdapter, $http) = cscart_refund_fixture();
        $events = new CommitAwareTestEventStore();
        $native = new FakeCsCartAdapter();
        $processor = new WebhookProcessor($native, new InMemoryInvoiceStore(), $events, null, $refundAdapter);

        $data = array(
            'withdrawal_id' => 'wd_foreign_' . $case,
            'invoice_id' => 'inv_foreign_999',
            'project_id' => 'prj_other_store',
            'mode' => 'full',
            'status' => 'completed',
            'is_test' => true,
            'amount' => '50',
            'currency' => 'USDT',
            'network' => 'TRC20',
        );
        if ($extId !== null) {
            $data['external_order_id'] = $extId;
        }
        $eventId = 'evt_foreign_refund_' . $case;
        $body = json_encode(array(
            'event_id' => $eventId,
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => 1709000000,
            'data' => $data,
        ));
        $sig = cscart_signed_header('whsec_sandbox', $body, 1709000000);

        $first = $processor->handle($body, $sig, cscart_processor_params(), 1709000000);
        assertSameValue(200, $first->statusCode(), 'Foreign refund (' . $case . ') must return HTTP 200, not 400 retry storm.');
        assertTrueValue(!empty($events->events[$eventId]), 'Foreign refund (' . $case . ') must commit dedup.');
        assertSameValue(0, count($db->unbound), 'Foreign refund (' . $case . ') must not persist unbound CS-Cart rows.');
        assertSameValue(0, $http->reads, 'Foreign refund (' . $case . ') must not trigger reverse API reads.');

        $dup = $processor->handle($body, $sig, cscart_processor_params(), 1709000000);
        assertSameValue(200, $dup->statusCode(), 'Redelivered foreign refund (' . $case . ') returns 200.');
        assertTrueValue($dup->isDuplicate(), 'Redelivered foreign refund (' . $case . ') is deduplicated.');
    }

    // Known CS-Cart invoice ('inv_123' in sandbox) receiving a LIVE-signed refund webhook still fails closed with HTTP 400
    paymos_cscart_reset_test_state();
    PaymosCsCart\Config::useConfigForTests(array(
        'environments' => array(
            'sandbox' => array('webhook_secret' => 'whsec_sandbox'),
            'live' => array('webhook_secret' => 'whsec_live'),
        ),
    ));
    list($db, $store, $refundAdapter) = cscart_refund_fixture();
    $events = new CommitAwareTestEventStore();
    $processor = new WebhookProcessor(new FakeCsCartAdapter(), new InMemoryInvoiceStore(), $events, null, $refundAdapter);
    $mismatchBody = json_encode(array(
        'event_id' => 'evt_known_order_env_mismatch',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array(
            'withdrawal_id' => 'wd_mismatch_live',
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'external_order_id' => 'dashboard-live-mismatch',
            'mode' => 'full',
            'status' => 'completed',
            'is_test' => false,
            'amount' => '120',
            'currency' => 'USDT',
            'network' => 'TRC20',
        ),
    ));
    $mismatchRes = $processor->handle(
        $mismatchBody,
        cscart_signed_header('whsec_live', $mismatchBody, 1709000000),
        cscart_processor_params(),
        1709000000
    );
    assertSameValue(400, $mismatchRes->statusCode(), 'Known CS-Cart order environment mismatch must still return HTTP 400.');
    assertFalseValue(isset($events->events['evt_known_order_env_mismatch']), 'Rejected known-order mismatch must release event claim.');
}

function test_cscart_webhook_confirming_then_paid_never_reopens_terminal_single_or_multivendor_order()
{
    // R7-A4-01: real on-chain payments deliver invoice.confirming BEFORE invoice.paid.
    // Neither invoice.confirming nor the subsequent invoice.paid may reopen a Cancelled ('I'),
    // Declined ('D'), Failed ('F'), or custom cancelled/failed order (single or Multi-Vendor).
    $singleCases = array(
        array('status' => 'I', 'params' => cscart_processor_params()),
        array('status' => 'D', 'params' => cscart_processor_params()),
        array('status' => 'F', 'params' => cscart_processor_params()),
        array('status' => 'X', 'params' => cscart_processor_params(array('cancelled_status' => 'X'))),
        array('status' => 'Y', 'params' => cscart_processor_params(array('failed_status' => 'Y'))),
    );

    foreach ($singleCases as $idx => $case) {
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
        $adapter->orders[42]['status'] = $case['status'];
        $adapter->processorParamsByOrder[42] = $case['params'];
        $events = new CommitAwareTestEventStore();
        $processor = new WebhookProcessor($adapter, $store, $events, static function () {
            return cscart_reverse_verification_client('paid');
        });

        // Step 1: invoice.confirming arrives while order is terminal non-open
        $confBody = json_encode(cscart_invoice_event('evt_r7_conf_' . $idx, 'invoice.confirming', 'confirming'));
        $confRes = $processor->handle($confBody, cscart_signed_header('whsec_sandbox', $confBody, 1709000000), $case['params'], 1709000000);
        assertSameValue(200, $confRes->statusCode(), 'Confirming on terminal status ' . $case['status'] . ' must ack 200.');
        assertSameValue(0, count($adapter->finished), 'Confirming must NEVER call finishPayment on terminal status ' . $case['status'] . '.');
        assertSameValue($case['status'], $adapter->orders[42]['status'], 'Confirming must NEVER reopen order status ' . $case['status'] . '.');
        assertSameValue(1, count($adapter->noted), 'Confirming on terminal order must record manual-review note.');
        assertSameValue('awaiting_client', $store->findByExternalOrderId('cscart_42_0')['status'], 'Non-terminal confirming must not overwrite invoice snapshot status.');

        // Step 2: invoice.paid arrives next — order is STILL terminal, so payment MUST STILL be blocked!
        $paidBody = json_encode(cscart_invoice_event('evt_r7_paid_' . $idx, 'invoice.paid', 'paid'));
        $paidRes = $processor->handle($paidBody, cscart_signed_header('whsec_sandbox', $paidBody, 1709000001), $case['params'], 1709000001);
        assertSameValue(200, $paidRes->statusCode(), 'Subsequent paid on terminal status ' . $case['status'] . ' must ack 200.');
        assertSameValue(0, count($adapter->finished), 'Subsequent paid must NEVER call finishPayment after confirming on ' . $case['status'] . '.');
        assertSameValue($case['status'], $adapter->orders[42]['status'], 'Order must stay in terminal status ' . $case['status'] . '.');
        assertSameValue(2, count($adapter->noted), 'Both confirming and paid must leave manual-review notes.');
        assertSameValue('paid', $store->findByExternalOrderId('cscart_42_0')['status'], 'Terminal paid status must be persisted in snapshot.');
    }

    // Multi-Vendor parent order (status='T') with one terminal child ('I'/'D'/'F') and one open child ('O')
    foreach (array('I', 'D', 'F') as $mvStatus) {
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
            'cscart_order_id' => 100,
            'paymos_invoice_id' => 'inv_mv_100',
            'external_order_id' => 'cscart_100_0',
            'environment' => 'sandbox',
            'project_id' => 'prj_123',
            'amount' => '100.00',
            'currency' => 'USD',
            'payment_url' => 'https://paymos.test/pay/inv_mv_100',
            'status' => 'awaiting_client',
            'renew_count' => 0,
        ));

        $adapter = new FakeCsCartAdapter();
        $adapter->orders[100] = cscart_order(array('order_id' => 100, 'status' => 'T', 'is_parent_order' => 'Y'));
        $adapter->childOrdersByParent[100] = array(
            array('order_id' => 101, 'status' => 'O', 'parent_order_id' => 100),
            array('order_id' => 102, 'status' => $mvStatus, 'parent_order_id' => 100),
        );
        $adapter->processorParamsByOrder[100] = cscart_processor_params();
        $events = new CommitAwareTestEventStore();
        $processor = new WebhookProcessor($adapter, $store, $events, static function () {
            return cscart_reverse_verification_client('paid', array(
                'invoice_id' => 'inv_mv_100',
                'order' => array('external_id' => 'cscart_100_0'),
            ));
        });

        $confBody = json_encode(cscart_invoice_event('evt_r7_mv_conf_' . $mvStatus, 'invoice.confirming', 'confirming', array(
            'data' => array('invoice_id' => 'inv_mv_100', 'order' => array('external_id' => 'cscart_100_0')),
        )));
        $confRes = $processor->handle($confBody, cscart_signed_header('whsec_sandbox', $confBody, 1709000000), cscart_processor_params(), 1709000000);
        assertSameValue(200, $confRes->statusCode(), 'MV confirming on terminal child must ack 200.');
        assertSameValue(0, count($adapter->finished), 'MV confirming must NEVER call finishPayment.');
        assertSameValue('O', $adapter->childOrdersByParent[100][0]['status'], 'MV open sibling child stays untouched.');
        assertSameValue($mvStatus, $adapter->childOrdersByParent[100][1]['status'], 'MV terminal child stays in ' . $mvStatus . '.');
        assertSameValue(1, count($adapter->noted), 'MV confirming must record manual-review note.');

        $paidBody = json_encode(cscart_invoice_event('evt_r7_mv_paid_' . $mvStatus, 'invoice.paid', 'paid', array(
            'data' => array('invoice_id' => 'inv_mv_100', 'order' => array('external_id' => 'cscart_100_0')),
        )));
        $paidRes = $processor->handle($paidBody, cscart_signed_header('whsec_sandbox', $paidBody, 1709000001), cscart_processor_params(), 1709000001);
        assertSameValue(200, $paidRes->statusCode(), 'MV subsequent paid on terminal child must ack 200.');
        assertSameValue(0, count($adapter->finished), 'MV subsequent paid must NEVER call finishPayment.');
        assertSameValue('O', $adapter->childOrdersByParent[100][0]['status'], 'MV open sibling child still untouched after paid.');
        assertSameValue($mvStatus, $adapter->childOrdersByParent[100][1]['status'], 'MV terminal child still ' . $mvStatus . ' after paid.');
        assertSameValue(2, count($adapter->noted), 'MV paid must record second manual-review note.');
        assertSameValue('paid', $store->findByExternalOrderId('cscart_100_0')['status'], 'MV snapshot updated to terminal paid.');
    }
}

function test_cscart_webhook_blocks_awaiting_underpaid_cancel_and_expired_on_terminal_orders()
{
    // R7-A4-01: awaiting_payment, underpaid_waiting, cancelled, expired, and underpaid must
    // also never call finishPayment() on terminal single or Multi-Vendor orders.
    $cases = array(
        array('event' => 'invoice.awaiting_payment', 'status' => 'awaiting_payment', 'progress' => true, 'terminal' => false),
        array('event' => 'invoice.underpaid_waiting', 'status' => 'underpaid_waiting', 'progress' => true, 'terminal' => false),
        array('event' => 'invoice.cancelled', 'status' => 'cancelled', 'progress' => false, 'terminal' => true),
        array('event' => 'invoice.expired', 'status' => 'expired', 'progress' => false, 'terminal' => true),
        array('event' => 'invoice.underpaid', 'status' => 'underpaid', 'progress' => false, 'terminal' => true),
    );

    foreach ($cases as $idx => $case) {
        foreach (array(false, true) as $isMultiVendor) {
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

            $orderId = $isMultiVendor ? 200 : 42;
            $extId = $isMultiVendor ? 'cscart_200_0' : 'cscart_42_0';
            $invId = $isMultiVendor ? 'inv_mv_200' : 'inv_123';

            $store = new InMemoryInvoiceStore();
            $store->save(array(
                'cscart_order_id' => $orderId,
                'paymos_invoice_id' => $invId,
                'external_order_id' => $extId,
                'environment' => 'sandbox',
                'project_id' => 'prj_123',
                'amount' => '100.00',
                'currency' => 'USD',
                'payment_url' => 'https://paymos.test/pay/' . $invId,
                'status' => 'awaiting_client',
                'renew_count' => 0,
            ));

            $adapter = new FakeCsCartAdapter();
            if ($isMultiVendor) {
                $adapter->orders[200] = cscart_order(array('order_id' => 200, 'status' => 'T', 'is_parent_order' => 'Y'));
                $adapter->childOrdersByParent[200] = array(
                    array('order_id' => 201, 'status' => 'O', 'parent_order_id' => 200),
                    array('order_id' => 202, 'status' => 'I', 'parent_order_id' => 200),
                );
                $adapter->processorParamsByOrder[200] = cscart_processor_params();
            } else {
                $adapter->orders[42]['status'] = 'I';
                $adapter->processorParamsByOrder[42] = cscart_processor_params();
            }

            $events = new CommitAwareTestEventStore();
            $processor = new WebhookProcessor($adapter, $store, $events, static function () use ($case, $invId, $extId) {
                return cscart_reverse_verification_client($case['status'], array(
                    'invoice_id' => $invId,
                    'order' => array('external_id' => $extId),
                ));
            });

            $eventId = 'evt_r7_all_' . $idx . '_' . ($isMultiVendor ? 'mv' : 'single');
            $body = json_encode(cscart_invoice_event($eventId, $case['event'], $case['status'], array(
                'data' => array('invoice_id' => $invId, 'order' => array('external_id' => $extId)),
            )));
            $res = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

            assertSameValue(200, $res->statusCode(), $case['event'] . ' on terminal order must ack 200.');
            assertTrueValue(!empty($events->events[$eventId]), $case['event'] . ' must commit dedup.');
            assertSameValue(0, count($adapter->finished), $case['event'] . ' must NEVER call finishPayment on terminal order.');

            if ($isMultiVendor) {
                assertSameValue('O', $adapter->childOrdersByParent[200][0]['status'], $case['event'] . ' must leave MV sibling child untouched.');
                assertSameValue('I', $adapter->childOrdersByParent[200][1]['status'], $case['event'] . ' must leave MV cancelled child in I.');
            } else {
                assertSameValue('I', $adapter->orders[42]['status'], $case['event'] . ' must leave single order in I.');
            }

            if ($case['progress']) {
                assertSameValue(1, count($adapter->noted), $case['event'] . ' progress action must record manual-review note.');
            } else {
                assertSameValue(0, count($adapter->noted), $case['event'] . ' cancel/fail action must not spam manual-review note.');
            }

            $expectedSnapshotStatus = $case['terminal'] ? $case['status'] : 'awaiting_client';
            assertSameValue($expectedSnapshotStatus, $store->findByExternalOrderId($extId)['status'], $case['event'] . ' snapshot status mismatch.');
        }
    }
}
