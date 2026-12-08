<?php

declare(strict_types=1);

use PaymosCsCart\CheckoutProcessor;
use PaymosCsCart\InMemoryInvoiceStore;

function test_cscart_checkout_paid_observation_does_not_suppress_payment_callback()
{
    foreach (array('paid', 'paid_over') as $status) {
        cscart_checkout_config_for_renewal();
        $store = cscart_store_with_existing_link('awaiting_client');
        $invoices = new SequencedPaymosInvoices(array(array('invoice_id' => 'inv_existing',
            'payment_url' => 'https://paymos.test/pay/inv_existing', 'status' => $status)));
        (new CheckoutProcessor($store, static function () use ($invoices) { return $invoices; }))
            ->start(42, cscart_order(), cscart_processor_params());
        assertSameValue('awaiting_client', $store->findByCsCartOrderId(42)['status'], 'Checkout did not apply native payment.');
        $event = cscart_invoice_event('evt_checkout_race_' . $status, 'invoice.' . $status, $status,
            array('data' => array('invoice_id' => 'inv_existing')));
        $adapter = new FakeCsCartAdapter();
        $processor = new \PaymosCsCart\WebhookProcessor($adapter, $store, new \Paymos\Webhook\InMemoryEventStore(),
            static function () use ($event) {
                return new \Paymos\Client(new \Paymos\ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'),
                    new \Paymos\Http\MockTransport(array(new \Paymos\Http\HttpResponse(200, json_encode($event['data']), array()))));
            });
        $body = json_encode($event);
        assertSameValue(200, $processor->handle($body, cscart_signed_header('whsec_sandbox', $body, 1709000000),
            cscart_processor_params(), 1709000000)->statusCode(), 'The paid callback remains applicable.');
        assertSameValue(1, count($adapter->finished), 'Native payment is completed once.');
        assertSameValue($status, $store->findByCsCartOrderId(42)['status'], 'Only callback records applied terminal state.');
    }
}

function test_cscart_checkout_preserves_an_already_applied_paid_snapshot()
{
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('paid');
    $invoices = new SequencedPaymosInvoices(array(array('invoice_id' => 'inv_existing',
        'payment_url' => 'https://paymos.test/pay/inv_existing', 'status' => 'paid')));
    (new CheckoutProcessor($store, static function () use ($invoices) { return $invoices; }))
        ->start(42, cscart_order(), cscart_processor_params());
    assertSameValue('paid', $store->findByCsCartOrderId(42)['status'], 'Applied final state remains final.');
}

function test_cscart_checkout_creates_invoice_and_stores_snapshot()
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

    $invoices = new FakePaymosInvoices();
    $store = new InMemoryInvoiceStore();
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return new FakePaymosClient($invoices);
    });

    $result = $processor->start(42, cscart_order(), cscart_processor_params());

    assertSameValue('inv_123', $result['invoice_id'], 'CS-Cart checkout must return Paymos invoice id.');
    assertSameValue('https://paymos.test/pay/inv_123', $result['payment_url'], 'CS-Cart checkout must return hosted checkout URL.');
    assertSameValue('prj_123', $invoices->payloads[0]['project_id'], 'CS-Cart checkout payload must include project id.');
    assertSameValue('100', $invoices->payloads[0]['amount'], 'CS-Cart checkout payload must keep order amount as a string.');
    assertSameValue('USD', $invoices->payloads[0]['currency'], 'CS-Cart checkout payload must use order currency.');
    assertSameValue('cscart_42_0', $invoices->payloads[0]['external_order_id'], 'CS-Cart checkout payload must use stable external order id.');
    assertSameValue('77', $invoices->payloads[0]['client_id'], 'CS-Cart checkout must use user_id as client_id, not email.');

    $row = $store->findByCsCartOrderId(42);
    assertSameValue('inv_123', $row['paymos_invoice_id'], 'CS-Cart checkout must store invoice snapshot.');
    assertSameValue('100', $row['amount'], 'CS-Cart checkout must store amount snapshot.');
}

function test_cscart_checkout_invoices_in_primary_currency_not_secondary()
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

    $invoices = new FakePaymosInvoices();
    $store = new InMemoryInvoiceStore();
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return new FakePaymosClient($invoices);
    });

    // Order total is denominated in the primary currency (EUR); the storefront
    // merely displays USD. The invoice must use EUR, never the display currency.
    $order = cscart_order(array(
        'currency' => 'EUR',
        'secondary_currency' => 'USD',
        'total' => '100.00',
    ));

    $processor->start(42, $order, cscart_processor_params());

    assertSameValue('EUR', $invoices->payloads[0]['currency'], 'CS-Cart checkout must invoice in the order primary currency, not secondary_currency.');
    assertSameValue('EUR', $store->findByCsCartOrderId(42)['currency'], 'CS-Cart snapshot must store the primary currency.');
}

function test_cscart_checkout_reuses_existing_invoice_when_snapshot_matches()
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

    $invoices = new FakePaymosInvoices();
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_existing',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_existing',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));

    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return new FakePaymosClient($invoices);
    });

    $result = $processor->start(42, cscart_order(), cscart_processor_params());

    // New behavior: always call the server (idempotent on external_order_id) so a
    // stale/expired cached payment_url is never reused. A matching snapshot keeps
    // the SAME external_order_id (renew_count not bumped), so the server returns
    // the live invoice for that id; reused stays '1'.
    assertSameValue('1', $result['reused'], 'CS-Cart checkout must mark a matching snapshot as reused.');
    assertSameValue(1, count($invoices->payloads), 'CS-Cart checkout must call the server (idempotent) even on a matching snapshot.');
    assertSameValue('cscart_42_0', $invoices->payloads[0]['external_order_id'], 'Matching snapshot must reuse the same external_order_id, not bump it.');
}

final class SequencedPaymosInvoices
{
    /** @var array<int, array<string, mixed>> */
    public $payloads = array();

    /** @var array<int, string> every call in order: "create", "get <id>", "cancel <id>" */
    public $calls = array();

    /** @var array<int, mixed> one answer (an invoice array or an exception to throw) per cancel() */
    public $cancelAnswers = array();

    /** @var array<int, mixed> one answer (an invoice array or an exception to throw) per get() */
    public $getAnswers = array();

    /** @var array<int, array<string, mixed>> */
    private $responses;

    /**
     * @param array<int, array<string, mixed>> $responses One per create() call, in order.
     */
    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function create(array $payload)
    {
        $this->calls[] = 'create';
        $this->payloads[] = $payload;
        return array_shift($this->responses);
    }

    public function cancel($invoiceId, $reason)
    {
        $this->calls[] = 'cancel ' . $invoiceId;

        return self::answer(array_shift($this->cancelAnswers));
    }

    public function get($invoiceId)
    {
        $this->calls[] = 'get ' . $invoiceId;

        return self::answer(array_shift($this->getAnswers));
    }

    private static function answer($answer)
    {
        if ($answer instanceof \Exception) {
            throw $answer;
        }
        if (!is_array($answer)) {
            throw new \RuntimeException('SequencedPaymosInvoices has no queued answer.');
        }

        return $answer;
    }

    public function invoices()
    {
        return $this;
    }
}

function cscart_checkout_config_for_renewal()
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
}

function test_cscart_checkout_preserves_three_decimal_currency_and_renews_on_third_digit_change()
{
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $invoices = new SequencedPaymosInvoices(array(
        array('invoice_id' => 'inv_first', 'payment_url' => 'https://paymos.test/pay/inv_first', 'status' => 'awaiting_client'),
        array('invoice_id' => 'inv_second', 'payment_url' => 'https://paymos.test/pay/inv_second', 'status' => 'awaiting_client'),
    ));
    $invoices->cancelAnswers = array(array('invoice_id' => 'inv_first', 'status' => 'cancelled', 'is_final' => true));
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });
    $processor->start(42, cscart_order(array('total' => '10.001', 'currency' => 'BHD')), cscart_processor_params());
    assertSameValue('10.001', $invoices->payloads[0]['amount'], 'BHD invoice must retain its third decimal digit.');
    assertSameValue('10.001', $store->findByCsCartOrderId(42)['amount'], 'BHD snapshot keeps the exact amount.');
    $processor->start(42, cscart_order(array('total' => '10.002', 'currency' => 'BHD')), cscart_processor_params());
    assertSameValue('10.002', $invoices->payloads[1]['amount'], 'Renewed BHD invoice keeps the changed exact amount.');
    assertSameValue('cscart_42_1', $invoices->payloads[1]['external_order_id'], 'Third digit change bumps the external ID.');
    assertSameValue(array('create', 'cancel inv_first', 'create'), $invoices->calls, 'Old invoice is closed before replacement.');
}

function cscart_store_with_existing_link($status)
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'cscart_order_id' => 42,
        'paymos_invoice_id' => 'inv_existing',
        'external_order_id' => 'cscart_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://paymos.test/pay/inv_existing',
        'status' => $status,
        'renew_count' => 0,
    ));

    return $store;
}

function test_cscart_checkout_renews_when_the_server_answers_with_an_expired_invoice()
{
    // BUG-090 (CS-Cart): the checkout always asks the server, but the server
    // answers a repeated external_order_id with the SAME invoice whatever its
    // state. An expired one must be replaced, not handed to the buyer.
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('awaiting_client');
    $invoices = new SequencedPaymosInvoices(array(
        array('invoice_id' => 'inv_existing', 'payment_url' => 'https://paymos.test/pay/inv_existing', 'status' => 'expired', 'is_final' => true),
        array('invoice_id' => 'inv_fresh', 'payment_url' => 'https://paymos.test/pay/inv_fresh', 'status' => 'awaiting_client'),
    ));
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });

    $result = $processor->start(42, cscart_order(), cscart_processor_params());

    assertSameValue(array('create', 'create'), $invoices->calls, 'the server just answered "expired": no cancel is needed.');
    assertSameValue('https://paymos.test/pay/inv_fresh', $result['payment_url'], 'an expired invoice must be replaced by a fresh one.');
    assertSameValue('0', $result['reused'], 'a replaced invoice is not reused.');
    assertSameValue('cscart_42_1', $invoices->payloads[1]['external_order_id'], 'the fresh invoice needs a new external order id.');
    assertSameValue('cscart_42_1', $store->findByCsCartOrderId(42)['external_order_id'], 'the snapshot must point at the fresh invoice.');
}

function test_cscart_checkout_renews_at_once_when_the_invoice_is_already_final()
{
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('cancelled');
    $invoices = new SequencedPaymosInvoices(array(
        array('invoice_id' => 'inv_fresh', 'payment_url' => 'https://paymos.test/pay/inv_fresh', 'status' => 'awaiting_client'),
    ));
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });

    $result = $processor->start(42, cscart_order(), cscart_processor_params());

    assertSameValue(1, count($invoices->payloads), 'a recorded final status goes straight to a fresh invoice.');
    assertSameValue('cscart_42_1', $invoices->payloads[0]['external_order_id'], 'the fresh invoice needs a new external order id.');
    assertSameValue('https://paymos.test/pay/inv_fresh', $result['payment_url'], 'the buyer must get the fresh invoice.');
}

function test_cscart_checkout_keeps_an_invoice_the_server_holds_open_past_the_old_deadline()
{
    // BUG-163: confirming a network moves expires_at on the server and sends
    // no webhook. The server's answer to the create call decides; an open
    // invoice is kept under the same external order id.
    foreach (array('awaiting_payment', 'confirming', 'underpaid_waiting') as $status) {
        cscart_checkout_config_for_renewal();
        $store = cscart_store_with_existing_link('awaiting_client');
        $invoices = new SequencedPaymosInvoices(array(
            array('invoice_id' => 'inv_existing', 'payment_url' => 'https://paymos.test/pay/inv_existing', 'status' => $status, 'is_final' => false, 'expires_at' => time() - 3600),
            array('invoice_id' => 'inv_second', 'payment_url' => 'https://paymos.test/pay/inv_second', 'status' => 'awaiting_client'),
        ));
        $processor = new CheckoutProcessor($store, static function () use ($invoices) {
            return $invoices;
        });

        $result = $processor->start(42, cscart_order(), cscart_processor_params());

        assertSameValue('https://paymos.test/pay/inv_existing', $result['payment_url'], $status . ': the open invoice keeps its link.');
        assertSameValue('1', $result['reused'], $status . ': the open invoice is reused.');
        assertSameValue(1, count($invoices->payloads), $status . ': no second invoice is created.');
        assertSameValue('cscart_42_0', $invoices->payloads[0]['external_order_id'], $status . ': the external order id is not bumped.');
    }
}

function cscart_api_error($status, $code, $detail)
{
    return \Paymos\Exception\ApiException::fromResponse($status, json_encode(array(
        'type' => 'https://paymos.io/errors/' . $code,
        'title' => 'Error',
        'status' => $status,
        'detail' => $detail,
        'code' => $code,
    )), array());
}

function cscart_start_expecting_block(CheckoutProcessor $processor, array $order)
{
    try {
        $processor->start(42, $order, cscart_processor_params());
    } catch (\Paymos\Plugin\InvoiceReplacementBlockedException $e) {
        return $e;
    }

    throw new RuntimeException('checkout must refuse to replace an invoice it cannot prove closed.');
}

function test_cscart_checkout_cancels_the_old_invoice_when_the_amount_changes()
{
    // BUG-166: a changed order gets a new external_order_id; the old invoice
    // is cancelled on the server first, or the buyer could pay both.
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('awaiting_client');
    $invoices = new SequencedPaymosInvoices(array(
        array('invoice_id' => 'inv_fresh', 'payment_url' => 'https://paymos.test/pay/inv_fresh', 'status' => 'awaiting_client'),
    ));
    $invoices->cancelAnswers[] = array('invoice_id' => 'inv_existing', 'status' => 'cancelled');
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });

    $result = $processor->start(42, cscart_order(array('total' => '120.00')), cscart_processor_params());

    assertSameValue(array('cancel inv_existing', 'create'), $invoices->calls, 'the old invoice is cancelled before the new one is created.');
    assertSameValue('cscart_42_1', $invoices->payloads[0]['external_order_id'], 'the new invoice gets a new external order id.');
    assertSameValue('https://paymos.test/pay/inv_fresh', $result['payment_url'], 'the buyer gets the new invoice.');
    assertSameValue('cancelled', $store->findByExternalOrderId('cscart_42_0')['status'], 'the old row records the cancel, so its cancelled webhook is ignored as stale.');
}

function test_cscart_checkout_cancels_an_unstarted_invoice_past_its_deadline_before_replacing_it()
{
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('awaiting_client');
    $invoices = new SequencedPaymosInvoices(array(
        array('invoice_id' => 'inv_existing', 'payment_url' => 'https://paymos.test/pay/inv_existing', 'status' => 'awaiting_client', 'is_final' => false, 'expires_at' => time() - 3600),
        array('invoice_id' => 'inv_fresh', 'payment_url' => 'https://paymos.test/pay/inv_fresh', 'status' => 'awaiting_client'),
    ));
    $invoices->cancelAnswers[] = array('invoice_id' => 'inv_existing', 'status' => 'cancelled');
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });

    $result = $processor->start(42, cscart_order(), cscart_processor_params());

    assertSameValue(array('create', 'cancel inv_existing', 'create'), $invoices->calls, 'read (idempotent create), cancel, create.');
    assertSameValue('https://paymos.test/pay/inv_fresh', $result['payment_url'], 'the buyer gets the new invoice.');
}

function test_cscart_checkout_does_not_replace_an_invoice_the_buyer_can_still_pay()
{
    foreach (array('awaiting_payment', 'confirming', 'underpaid_waiting', 'paid') as $status) {
        cscart_checkout_config_for_renewal();
        $store = cscart_store_with_existing_link('awaiting_client');
        $invoices = new SequencedPaymosInvoices(array());
        $invoices->cancelAnswers[] = cscart_api_error(409, 'invoice_cannot_be_cancelled', 'Invoice cannot be cancelled in status ' . $status . '.');
        $invoices->getAnswers[] = array('invoice_id' => 'inv_existing', 'status' => $status);
        $processor = new CheckoutProcessor($store, static function () use ($invoices) {
            return $invoices;
        });

        $e = cscart_start_expecting_block($processor, cscart_order(array('total' => '120.00')));

        assertSameValue($status, $e->result()->status(), $status . ': the blocking status is reported.');
        assertSameValue(array('cancel inv_existing', 'get inv_existing'), $invoices->calls, $status . ': cancel, read, and no create.');
        assertSameValue('cscart_42_0', $store->findByCsCartOrderId(42)['external_order_id'], $status . ': the old invoice stays the order\'s invoice.');
        assertSameValue('awaiting_client', $store->findByCsCartOrderId(42)['status'], $status . ': an open or paid status read here is not recorded.');
    }
}

function test_cscart_checkout_does_not_replace_an_invoice_the_server_answers_404_for()
{
    cscart_checkout_config_for_renewal();
    $store = cscart_store_with_existing_link('awaiting_client');
    $invoices = new SequencedPaymosInvoices(array());
    $invoices->cancelAnswers[] = cscart_api_error(404, 'not_found', 'Invoice not found.');
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });

    $e = cscart_start_expecting_block($processor, cscart_order(array('total' => '120.00')));

    assertSameValue(\Paymos\Plugin\InvoiceReplacementResult::REASON_NOT_FOUND, $e->result()->reason(), 'the 404 is the reason.');
    assertSameValue(array('cancel inv_existing'), $invoices->calls, 'no invoice is created after a 404.');
}

function test_cscart_checkout_single_product_and_optional_fields()
{
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $invoices = new FakePaymosInvoices();
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return new FakePaymosClient($invoices);
    });

    $order = cscart_order(array(
        'total' => '47.00',
        'products' => array(
            '1001' => array(
                'product_id' => 501,
                'product' => "<b>Canvas</b> &amp; Blue\0",
                'product_options' => array(
                    array('option_name' => 'Color', 'variant_name' => 'Blue'),
                ),
                'short_description' => "<p>Museum grade</p><p>Cotton\0</p>",
                'amount' => '2',
                'price' => '24.50',
            ),
        ),
    ));

    $processor->start(42, $order, cscart_processor_params());
    $payload = $invoices->payloads[0];
    assertSameValue('47', $payload['amount'], 'CS-Cart native grand total must be preserved.');
    assertSameValue(
        array(
            array(
                'title' => 'Canvas & Blue (Color: Blue)',
                'quantity' => 2,
                'unit_amount' => '24.50',
                'description' => "Museum grade\nCotton",
            ),
        ),
        $payload['products'],
        'single CS-Cart product must map options, description, and unit price.'
    );

    // Minimal product with blank short_description omits the optional field without failing.
    $minInvoices = new FakePaymosInvoices();
    $minProcessor = new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($minInvoices) {
        return new FakePaymosClient($minInvoices);
    });
    $minOrder = cscart_order(array(
        'total' => '47.00',
        'products' => array(
            '1002' => array(
                'product' => 'Canvas · Blue',
                'short_description' => '<p>&nbsp;</p>',
                'amount' => 2,
                'price' => '24.50',
            ),
        ),
    ));
    $minProcessor->start(42, $minOrder, cscart_processor_params());
    assertSameValue(
        array(array('title' => 'Canvas · Blue', 'quantity' => 2, 'unit_amount' => '24.50')),
        $minInvoices->payloads[0]['products'],
        'blank short_description must be omitted without failing item.'
    );

    // Three-decimal currency unit price keeps exact 3rd decimal digit.
    $bhdInvoices = new FakePaymosInvoices();
    $bhdProcessor = new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($bhdInvoices) {
        return new FakePaymosClient($bhdInvoices);
    });
    $bhdProcessor->start(42, cscart_order(array(
        'total' => '20.002',
        'currency' => 'BHD',
        'products' => array(
            '1003' => array('product' => 'Precision Item', 'amount' => 2, 'price' => '10.001'),
        ),
    )), cscart_processor_params());
    assertSameValue('10.001', $bhdInvoices->payloads[0]['products'][0]['unit_amount'], 'three-decimal currency unit_amount must keep third digit.');
}

function test_cscart_checkout_cart_products_and_all_or_nothing_fallback()
{
    cscart_checkout_config_for_renewal();
    $invoices = new FakePaymosInvoices();
    $processor = new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($invoices) {
        return new FakePaymosClient($invoices);
    });

    $order = cscart_order(array(
        'total' => '42.50',
        'products' => array(
            '2001' => array(
                'product' => 'Canvas · Blue',
                'short_description' => '<p>Giclée print</p>',
                'amount' => 2,
                'price' => '15.00',
            ),
            'ship' => array('type' => 'shipping', 'product' => 'Delivery', 'amount' => 1, 'price' => '5.00'),
            'disc' => array('type' => 'discount', 'product' => 'Coupon', 'amount' => 1, 'price' => '-5.00'),
            '2002' => array(
                'product' => 'Notebook',
                'amount' => 1,
                'price' => '12.50',
            ),
        ),
    ));
    $processor->start(42, $order, cscart_processor_params());
    $payload = $invoices->payloads[0];
    assertSameValue('42.5', $payload['amount'], 'CS-Cart native grand total must remain intact.');
    assertSameValue(
        array(
            array(
                'title' => 'Canvas · Blue',
                'quantity' => 2,
                'unit_amount' => '15.00',
                'description' => 'Giclée print',
            ),
            array(
                'title' => 'Notebook',
                'quantity' => 1,
                'unit_amount' => '12.50',
            ),
        ),
        $payload['products'],
        'CS-Cart cart must preserve all valid lines and exclude shipping/discount rows.'
    );

    $fifty = array();
    for ($i = 1; $i <= 50; $i++) {
        $fifty[(string) $i] = array('product' => 'Item ' . $i, 'amount' => 1, 'price' => '1.00');
    }
    $fiftyOne = $fifty;
    $fiftyOne['51'] = array('product' => 'Item 51', 'amount' => 1, 'price' => '1.00');

    $maxInvoices = new FakePaymosInvoices();
    (new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($maxInvoices) {
        return new FakePaymosClient($maxInvoices);
    }))->start(42, cscart_order(array('total' => '50.00', 'products' => $fifty)), cscart_processor_params());
    assertSameValue(50, count($maxInvoices->payloads[0]['products']), 'exactly 50 CS-Cart items must be sent.');

    $invalidCases = array(
        'fractional_qty' => array(
            '1' => array('product' => 'Valid', 'amount' => 1, 'price' => '20.00'),
            '2' => array('product' => 'Fabric', 'amount' => 1.5, 'price' => '10.00'),
        ),
        'blank_title' => array(
            '1' => array('product' => 'Valid', 'amount' => 1, 'price' => '20.00'),
            '2' => array('product' => "<b>&nbsp;</b>\0", 'amount' => 1, 'price' => '5.00'),
        ),
        'negative_price' => array(
            '1' => array('product' => 'Valid', 'amount' => 1, 'price' => '20.00'),
            '2' => array('product' => 'Broken', 'amount' => 1, 'price' => '-5.00'),
        ),
        'over_50' => $fiftyOne,
    );

    foreach ($invalidCases as $label => $items) {
        $caseInvoices = new FakePaymosInvoices();
        (new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($caseInvoices) {
            return new FakePaymosClient($caseInvoices);
        }))->start(42, cscart_order(array('total' => '42.50', 'products' => $items)), cscart_processor_params());

        $casePayload = $caseInvoices->payloads[0];
        assertSameValue('42.5', $casePayload['amount'], $label . ': fallback preserves native amount.');
        assertFalseValue(array_key_exists('products', $casePayload), $label . ': invalid CS-Cart cart reverts to amount-only.');
    }
}

function test_cscart_checkout_retry_and_metadata_change_preserve_money_guards()
{
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $invoices = new SequencedPaymosInvoices(array(
        array('invoice_id' => 'inv_first', 'payment_url' => 'https://paymos.test/pay/inv_first', 'status' => 'awaiting_client'),
        array('invoice_id' => 'inv_first', 'payment_url' => 'https://paymos.test/pay/inv_first', 'status' => 'awaiting_client'),
        array('invoice_id' => 'inv_second', 'payment_url' => 'https://paymos.test/pay/inv_second', 'status' => 'awaiting_client'),
    ));
    $invoices->cancelAnswers[] = array('invoice_id' => 'inv_first', 'status' => 'cancelled');
    $processor = new CheckoutProcessor($store, static function () use ($invoices) {
        return $invoices;
    });

    $first = $processor->start(42, cscart_order(array(
        'total' => '100.00',
        'products' => array(
            '1' => array('product' => 'Original Product', 'amount' => 1, 'price' => '100.00'),
        ),
    )), cscart_processor_params());
    assertSameValue('0', $first['reused'], 'first create is not reused.');

    // Same financial snapshot reuses the existing external_order_id even if product presentation changed.
    $second = $processor->start(42, cscart_order(array(
        'total' => '100.00',
        'products' => array(
            '1' => array('product' => 'Renamed Product', 'amount' => 2, 'price' => '50.00'),
        ),
    )), cscart_processor_params());
    assertSameValue('1', $second['reused'], 'product metadata change alone must reuse matching financial snapshot.');
    assertSameValue('cscart_42_0', $invoices->payloads[1]['external_order_id'], 'reused attempt keeps external_order_id.');

    // Amount change cancels old invoice and cuts cscart_42_1 with current products.
    $third = $processor->start(42, cscart_order(array(
        'total' => '120.00',
        'products' => array(
            '1' => array('product' => 'Updated Product', 'amount' => 2, 'price' => '60.00'),
        ),
    )), cscart_processor_params());
    assertSameValue('0', $third['reused'], 'amount change must create new invoice.');
    assertSameValue(array('create', 'create', 'cancel inv_first', 'create'), $invoices->calls, 'create, idempotent reuse, cancel, bumped create.');
    assertSameValue('cscart_42_1', $invoices->payloads[2]['external_order_id'], 'bumped external_order_id must be used.');
    assertSameValue('Updated Product', $invoices->payloads[2]['products'][0]['title'], 'bumped invoice must include current products.');
}

function test_cscart_checkout_formats_float_unit_amounts_locale_independently()
{
    // BUG-1467: PHP 7.4 LC_NUMERIC comma-decimal locales must never turn float unit_amount into "24,5".
    cscart_checkout_config_for_renewal();
    $previousLocale = setlocale(LC_NUMERIC, '0');
    setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'German_Germany.1252', 'fr_FR.UTF-8', 'French_France.1252');
    try {
        $invoices = new FakePaymosInvoices();
        $processor = new CheckoutProcessor(new InMemoryInvoiceStore(), static function () use ($invoices) {
            return new FakePaymosClient($invoices);
        });
        $processor->start(42, cscart_order(array(
            'total' => '44.49',
            'products' => array(
                '1' => array('product' => 'Item A', 'amount' => 1, 'price' => 24.5),
                '2' => array('product' => 'Item B', 'amount' => 1, 'price' => 19.99),
                '3' => array('product' => 'Micro', 'amount' => 1, 'price' => 1e-9),
                '4' => array('product' => 'Free', 'amount' => 1, 'price' => 0.0),
            ),
        )), cscart_processor_params());
        assertSameValue('24.5', $invoices->payloads[0]['products'][0]['unit_amount'], 'Float 24.5 formats dot-decimal.');
        assertSameValue('19.99', $invoices->payloads[0]['products'][1]['unit_amount'], 'Float 19.99 keeps exact cents.');
        assertSameValue('0.000000001', $invoices->payloads[0]['products'][2]['unit_amount'], 'Scientific float formats dot-decimal.');
        assertSameValue('0', $invoices->payloads[0]['products'][3]['unit_amount'], 'Zero float formats cleanly.');
    } finally {
        if (is_string($previousLocale)) {
            setlocale(LC_NUMERIC, $previousLocale);
        }
    }
}

function test_cscart_checkout_persists_pending_intent_before_post_and_recovers_after_timeout_bug1198()
{
    cscart_checkout_config_for_renewal();
    $store = new InMemoryInvoiceStore();
    $attempts = 0;
    $cancelled = array();
    $payloads = array();
    $processor = new CheckoutProcessor($store, static function () use (&$attempts, &$cancelled, &$payloads, $store) {
        return new class($attempts, $cancelled, $payloads, $store) {
            private $attempts;
            private $cancelled;
            private $payloads;
            private $store;
            public function __construct(&$attempts, &$cancelled, &$payloads, $store)
            {
                $this->attempts = &$attempts;
                $this->cancelled = &$cancelled;
                $this->payloads = &$payloads;
                $this->store = $store;
            }
            public function invoices() { return $this; }
            public function create(array $payload)
            {
                $this->attempts++;
                $this->payloads[] = $payload;
                if ($this->attempts === 1) {
                    $pending = $this->store->findByExternalOrderId($payload['external_order_id']);
                    assertTrueValue(is_array($pending) && $pending['status'] === 'creating', 'Pending intent must be saved before HTTP POST.');
                    throw new \RuntimeException('simulated timeout');
                }
                if ($this->attempts === 2) {
                    return array('invoice_id' => 'inv_cs_recovered', 'payment_url' => 'https://paymos.test/pay/inv_cs_recovered', 'status' => 'awaiting_client');
                }
                return array('invoice_id' => 'inv_cs_renewed', 'payment_url' => 'https://paymos.test/pay/inv_cs_renewed', 'status' => 'awaiting_client');
            }
            public function cancel($invoiceId, $reason)
            {
                $this->cancelled[] = $invoiceId;
                return array('invoice_id' => $invoiceId, 'status' => 'cancelled');
            }
            public function get($invoiceId)
            {
                return array('invoice_id' => $invoiceId, 'status' => 'awaiting_client');
            }
        };
    });

    $threw = false;
    try {
        $processor->start(42, cscart_order(array('total' => '100.00')), cscart_processor_params());
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'First create attempt fails with lost HTTP response.');

    $result = $processor->start(42, cscart_order(array('total' => '150.00')), cscart_processor_params());
    assertSameValue('inv_cs_renewed', $result['invoice_id'], 'Recovered CS-Cart invoice is closed before creating renewed invoice.');
    assertSameValue('cscart_42_0', $payloads[1]['external_order_id'], 'Replay uses exact original external_order_id.');
    assertSameValue('100', $payloads[1]['amount'], 'Replay uses exact original amount.');
    assertSameValue(array('inv_cs_recovered'), $cancelled, 'Recovered invoice is cancelled prior to replacement.');
    assertSameValue('cscart_42_1', $payloads[2]['external_order_id'], 'Renewed invoice uses bumped key.');
}
