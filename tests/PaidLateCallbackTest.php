<?php

declare(strict_types=1);

use Paymos\Webhook\InMemoryEventStore;
use PaymosCsCart\WebhookProcessor;
use PaymosCsCart\InMemoryInvoiceStore;

// invoice-late-payment: a paid_late event on an invoice whose row holds a FINAL status (expired)
// is reverse-verified against the Merchant API and calls notePayment() ONLY (never finishPayment()
// or status mutation), recording a per-invoice marker so sequential duplicates stay silent.

function cscart_late_store()
{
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
        'status' => 'expired',
        'renew_count' => 0,
    ));

    return $store;
}

function cscart_paid_late_body($eventId)
{
    return json_encode(cscart_invoice_event($eventId, 'invoice.paid_late', 'expired', array(
        'data' => array('paid_late_at' => 1777978800),
    )));
}

function test_cscart_paid_late_notes_with_current_status_and_changes_nothing()
{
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
    $store = cscart_late_store();
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42] = cscart_order(array('status' => 'C'));
    $reverseCalls = 0;
    $processor = new WebhookProcessor($adapter, $store, new InMemoryEventStore(), static function () use (&$reverseCalls) {
        $reverseCalls++;
        return cscart_reverse_verification_client('expired');
    });

    $body = cscart_paid_late_body('evt_late_1');
    $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(1, $reverseCalls, 'paid_late must be reverse-verified via the Merchant API.');
    assertSameValue(0, count($adapter->finished), 'paid_late must NEVER call finishPayment or mutate status.');
    assertSameValue(1, count($adapter->noted), 'paid_late must produce exactly one notePayment call.');
    assertFalseValue(array_key_exists('order_status', $adapter->noted[0]['response']), 'notePayment payload must not carry order_status.');
    assertTrueValue(
        strpos($adapter->noted[0]['response']['reason_text'], 'finished paying for this order after the invoice closed') !== false,
        'reason_text names the late fact.'
    );
    assertSameValue('C', $adapter->orders[42]['status'], 'the order status stays as it was.');
    assertSameValue('evt_late_1', $store->findByExternalOrderId('cscart_42_0')['paid_late_noted'], 'marker records the event id.');
    assertSameValue('expired', $store->findByExternalOrderId('cscart_42_0')['status'], 'row status stays final.');
    assertTrueValue($result->statusCode() === 200 || $result->statusCode() === 204, 'the note outcome acknowledges.');
}

function test_cscart_paid_late_sequential_duplicate_is_silent()
{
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
    $store = cscart_late_store();
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42] = cscart_order(array('status' => 'C'));
    $eventStore = new InMemoryEventStore();
    $processor = new WebhookProcessor($adapter, $store, $eventStore, static function () {
        return cscart_reverse_verification_client('expired');
    });

    foreach (array('evt_late_1', 'evt_late_2') as $eventId) {
        $body = cscart_paid_late_body($eventId);
        $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);
    }

    assertSameValue(0, count($adapter->finished), 'paid_late never calls finishPayment.');
    assertSameValue(1, count($adapter->noted), 'a sequential duplicate must not note twice.');
    assertSameValue('C', $adapter->orders[42]['status'], 'duplicates stay inert.');
}

function test_cscart_paid_late_rejects_failed_reverse_verification()
{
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
    $store = cscart_late_store();
    $adapter = new FakeCsCartAdapter();
    $adapter->orders[42] = cscart_order(array('status' => 'D'));
    $events = new CommitAwareTestEventStore();
    // API disagrees with expired status (returns awaiting_client): reverse verification must fail closed.
    $processor = new WebhookProcessor($adapter, $store, $events, static function () {
        return cscart_reverse_verification_client('awaiting_client');
    });

    $body = cscart_paid_late_body('evt_late_forged');
    $result = $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000), cscart_processor_params(), 1709000000);

    assertSameValue(400, $result->statusCode(), 'Forged/disagreeing paid_late must be rejected with 400.');
    assertSameValue(0, count($adapter->noted), 'Failed reverse-verify must never record a paid_late note.');
    assertSameValue(0, count($adapter->finished), 'Failed reverse-verify must never finish payment.');
    assertFalseValue(isset($events->events['evt_late_forged']), 'Rejected paid_late leaves event retryable.');
}
