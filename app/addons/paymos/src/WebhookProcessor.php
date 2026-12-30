<?php

declare(strict_types=1);

namespace PaymosCsCart;

use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\EventStoreInterface;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

final class WebhookProcessor
{
    /** @var CsCartAdapterInterface */
    private $cscart;

    /** @var InvoiceStoreInterface */
    private $invoiceStore;

    /** @var EventStoreInterface */
    private $eventStore;

    /** @var callable|null */
    private $clientFactory;

    /** @var RefundAdapter|null */
    private $refundAdapter;

    public function __construct(
        CsCartAdapterInterface $cscart,
        InvoiceStoreInterface $invoiceStore,
        EventStoreInterface $eventStore,
        ?callable $clientFactory = null,
        ?RefundAdapter $refundAdapter = null
    ) {
        $this->cscart = $cscart;
        $this->invoiceStore = $invoiceStore;
        $this->eventStore = $eventStore;
        $this->clientFactory = $clientFactory;
        $this->refundAdapter = $refundAdapter;
    }

    /**
     * Resolve the X-Webhook-Signature header across standard CGI/FPM, Apache
     * rewrite redirects, and case-insensitive request header APIs.
     *
     * @param array<string, mixed>      $server
     * @param array<string, mixed>|null $headers
     */
    public static function resolveSignatureHeader(array $server, ?array $headers = null): string
    {
        foreach (array('HTTP_X_WEBHOOK_SIGNATURE', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE') as $key) {
            if (isset($server[$key]) && is_scalar($server[$key])) {
                $value = trim((string) $server[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        if ($headers === null) {
            if (function_exists('getallheaders')) {
                $fetched = getallheaders();
                $headers = is_array($fetched) ? $fetched : array();
            } elseif (function_exists('apache_request_headers')) {
                $fetched = apache_request_headers();
                $headers = is_array($fetched) ? $fetched : array();
            } else {
                $headers = array();
            }
        }

        foreach ($headers as $name => $value) {
            if (is_string($name) && strcasecmp($name, 'X-Webhook-Signature') === 0 && is_scalar($value)) {
                $trimmed = trim((string) $value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $processorParams
     */
    public function handleMode($mode, $rawBody, $signatureHeader, array $processorParams, $now = null)
    {
        if ((string) $mode !== 'webhook') {
            return new CallbackResult(400, 'Invalid callback mode');
        }

        return $this->handle($rawBody, $signatureHeader, $processorParams, $now);
    }

    /**
     * @param array<string, mixed> $processorParams
     */
    public function handle($rawBody, $signatureHeader, array $processorParams, $now = null)
    {
        $reserved = false;
        try {
            $config = Config::fromProcessorParams($processorParams);
            $verified = (new MultiEnvironmentWebhookVerifier($config->webhookSecrets(), $this->eventStore))
                ->process($signatureHeader, $rawBody, $now);
            $reserved = true;
            $environment = $verified->environment();
            $event = $verified->event();

            if (!$event->isInvoiceEvent()) {
                if (strpos($event->type(), 'withdrawal.') === 0) {
                    $data = $event->toArray()['data'] ?? array();
                    if (!empty($data['invoice_id']) || !empty($data['mode'])) {
                        $adapter = $this->refundAdapter;
                        if ($adapter === null) {
                            RefundSchema::ensure();
                            $adapter = new RefundAdapter(new RefundIntentStore());
                        }
                        if (!$adapter->handleVerifiedWebhook($event, $environment)) {
                            $this->debugLog($processorParams, 'Paymos ignored refund webhook for unknown CS-Cart invoice.', array(
                                'event_type' => $event->type(),
                                'invoice_id' => isset($data['invoice_id']) && is_scalar($data['invoice_id']) ? (string) $data['invoice_id'] : '',
                            ));
                        }
                    }
                }
                $this->commitEvent();
                return new CallbackResult(200, 'OK');
            }

            $this->assertPayloadEnvironment($event, $environment);
            $mismatchOutcome = null;
            $this->applyVerifiedEvent($event, $environment, $processorParams, true, $mismatchOutcome);
            $this->commitEvent();

            if ($mismatchOutcome === 'manual_review') {
                return new CallbackResult(200, 'Manual review: environment_mismatch');
            }
            if ($mismatchOutcome === 'ignored') {
                return new CallbackResult(200, 'Ignored: environment_mismatch');
            }

            return new CallbackResult(200, 'OK');
        } catch (DuplicateEventException $e) {
            $this->debugLog($processorParams, 'Paymos duplicate webhook ignored.', array('duplicate' => true));
            return new CallbackResult(200, 'OK', true);
        } catch (EventInProgressException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            // The event or its order is busy. Release only our event reservation;
            // another delivery's reservation remains owner-fenced.
            $this->debugLog($processorParams, 'Paymos webhook is still being processed by another delivery.', array('in_progress' => true));
            return new CallbackResult(409, 'In progress');
        } catch (SignatureMismatchException $e) {
            return new CallbackResult(401, 'Bad signature');
        } catch (TimestampSkewException $e) {
            return new CallbackResult(401, 'Bad timestamp');
        } catch (\DomainException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            return new CallbackResult(400, 'Invalid invoice evidence');
        } catch (ApiException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->cscart->log('Paymos CS-Cart reverse API error.', array('status' => $e->statusCode(), 'error' => $e->getMessage()));
            if ($e->statusCode() === 429 || $e->statusCode() >= 500) {
                return new CallbackResult(503, 'Service unavailable');
            }
            return new CallbackResult(500, 'Processing failed');
        } catch (\InvalidArgumentException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->cscart->log('Paymos CS-Cart configuration error.', array('error' => $e->getMessage()));
            return new CallbackResult(500, 'Configuration error');
        } catch (\RuntimeException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            if ($e->getMessage() === 'refund_payment_busy') {
                $this->debugLog($processorParams, 'Paymos refund webhook payment is busy.', array('in_progress' => true));
                return new CallbackResult(409, 'In progress');
            }
            $this->cscart->log('Paymos CS-Cart webhook processing failed.', array('error' => $e->getMessage()));
            if (in_array($e->getMessage(), array(
                'refund_database_unavailable',
                'refund_payment_lock_lost',
                'Paymos order lock could not be acquired.',
                'CS-Cart database is unavailable.',
            ), true)) {
                return new CallbackResult(503, 'Service unavailable');
            }
            return new CallbackResult(500, 'Processing failed');
        } catch (\Throwable $e) {
            // A PHP Error (e.g. a TypeError in a third-party order hook) during
            // mutation must still release the in-flight dedup lock, otherwise the
            // event is durably marked seen and the order is never retried.
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->cscart->log('Paymos CS-Cart webhook processing failed.', array('error' => $e->getMessage()));
            return new CallbackResult(500, 'Processing failed');
        }
    }

    /**
     * @param array<string, mixed> $processorParams
     * @param string|null $mismatchOutcome
     */
    private function applyVerifiedEvent(WebhookEvent $event, $environment, array $processorParams, $reverseVerify, &$mismatchOutcome = null)
    {
        $externalOrderId = $event->externalOrderId();
        if ($externalOrderId === '') {
            throw new \DomainException('Paymos webhook payload is missing external order id.');
        }

        $row = $this->invoiceStore->findByExternalOrderId($externalOrderId);
        if (!is_array($row)) {
            throw new \RuntimeException('Paymos CS-Cart invoice snapshot was not found.');
        }

        return $this->applyEventToCsCart($event, $environment, $row, $processorParams, $reverseVerify, $mismatchOutcome);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $processorParams
     * @param string|null $mismatchOutcome
     */
    private function applyEventToCsCart(WebhookEvent $event, $environment, array $row, array $processorParams, $reverseVerify, &$mismatchOutcome = null)
    {
        return $this->invoiceStore->synchronized($row['cscart_order_id'], function () use ($event, $environment, $row, $processorParams, $reverseVerify, &$mismatchOutcome) {
            $fresh = $this->invoiceStore->findByExternalOrderId($event->externalOrderId());
            if (!is_array($fresh) || (int) $fresh['cscart_order_id'] !== (int) $row['cscart_order_id']) {
                throw new \RuntimeException('Paymos invoice snapshot changed while acquiring its lock.');
            }
            return $this->applyLockedEventToCsCart($event, $environment, $fresh, $processorParams, $reverseVerify, $mismatchOutcome);
        });
    }

    private function applyLockedEventToCsCart(WebhookEvent $event, $environment, array $row, array $processorParams, $reverseVerify, &$mismatchOutcome = null)
    {
        // Always resolve order-scoped processor params AFTER HMAC verification
        // and snapshot lookup with priority over any caller-supplied params so
        // ambient CS-Cart $processor_data from unauthenticated request inputs
        // can never override the real order's active mode.
        $resolved = $this->cscart->getProcessorParams((int) $row['cscart_order_id']);
        if (is_array($resolved) && count($resolved) > 0) {
            $processorParams = $resolved;
        }

        $config = Config::fromProcessorParams($processorParams);
        $this->assertRowMatchesEvent($row, $event, $environment);

        $activeEnvironment = $config->explicitEnvironment();
        $rowEnvironment = isset($row['environment']) && is_scalar($row['environment']) ? (string) $row['environment'] : '';
        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)
            || !EnvironmentGuard::isSettlementAllowed($rowEnvironment, $activeEnvironment)) {
            $action = StatusMapper::invoiceAction($event->type(), $event->status());
            $note = EnvironmentGuard::mismatchNote($event->invoiceId(), $environment, $activeEnvironment);
            $isSettlement = ($action === StatusMapper::ACTION_PAYMENT_COMPLETE);
            $mismatchOutcome = $isSettlement ? 'manual_review' : 'ignored';

            $this->cscart->log(
                $isSettlement
                    ? 'Paymos CS-Cart blocked settlement due to environment mismatch.'
                    : 'Paymos CS-Cart ignored event due to environment mismatch.',
                array(
                    'reason' => 'environment_mismatch',
                    'invoice_id' => $event->invoiceId(),
                    'order_id' => (int) $row['cscart_order_id'],
                    'attempt_environment' => EnvironmentGuard::normalize($environment),
                    'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                    'event_type' => $event->type(),
                    'note' => $note,
                )
            );

            if ($isSettlement) {
                $order = $this->cscart->getOrder((int) $row['cscart_order_id']);
                if (count($order) > 0) {
                    $this->cscart->notePayment((int) $row['cscart_order_id'], array(
                        'reason_text' => $note,
                        'transaction_id' => $this->transactionId($event),
                    ));
                }
            }

            return false;
        }

        if (StatusMapper::invoiceAction($event->type(), $event->status()) !== StatusMapper::ACTION_NOTE_PAID_LATE
            && StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '')) {
            if ($config->debugLogging()) {
                $this->cscart->log('Paymos ignored an invoice status that arrived after a final one. Invoice: ' . $event->invoiceId());
            }
            return false;
        }

        if ($reverseVerify && $this->requiresReverseVerify($event)) {
            $result = (new InvoiceReverseVerifier($this->client($environment, $processorParams)))->verify($event, array(
                'environment' => (string) $environment,
                'invoice_id' => (string) $row['paymos_invoice_id'],
                'project_id' => (string) $row['project_id'],
                'external_order_id' => (string) $row['external_order_id'],
                'amount' => (string) $row['amount'],
                'currency' => (string) $row['currency'],
            ));

            if (!$result->isVerified()) {
                throw new \DomainException('Paymos reverse verification failed: ' . $result->reason());
            }
        }

        $this->invoiceStore->assertLocked($row['cscart_order_id']);
        $action = StatusMapper::invoiceAction($event->type(), $event->status());

        if ($action === StatusMapper::ACTION_IGNORE) {
            return false;
        }

        $order = $this->cscart->getOrder((int) $row['cscart_order_id']);
        if (count($order) === 0) {
            throw new \RuntimeException('CS-Cart order for Paymos invoice snapshot was not found.');
        }

        // Roll-back guard: out-of-order webhook delivery (a stale confirming, a
        // late cancelled/expired/underpaid after paid) must never downgrade an
        // already-paid order. Reverse-verify covers forgery, not delivery order.
        if ($this->wouldRollBackPaidOrder($config, $order, $action)) {
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
            }
            if ($config->debugLogging()) {
                $this->cscart->log('Paymos ignored a stale invoice status after payment completed. Invoice: ' . $event->invoiceId());
            }
            return false;
        }

        // invoice-late-payment: money crossed the invoice's total AFTER it closed. The order keeps
        // its decision — notePayment records only payment info (never calling fn_finish_payment or
        // fn_change_order_status), plus a per-invoice marker in the row store. No status or stock change.
        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            if (!empty($row['paid_late_noted'])) {
                if ($config->debugLogging()) {
                    $this->cscart->log('Paymos paid-late note already recorded. Invoice: ' . $event->invoiceId());
                }
                return false;
            }

            $response = array(
                'reason_text' => 'Paymos: the customer finished paying for this order after the invoice closed. Check stock, then fulfil the order manually or refund the payment. Invoice: ' . $event->invoiceId(),
                'transaction_id' => $this->transactionId($event),
            );
            $this->cscart->notePayment((int) $row['cscart_order_id'], $response);
            $row['paid_late_noted'] = $event->id() !== '' ? $event->id() : '1';
            $this->invoiceStore->save($row);
            return false;
        }

        // Terminal non-open order guard: never reopen or mutate an already
        // Cancelled ('I'), Declined ('D'), Failed ('F'), or configured
        // cancelled/failed CS-Cart order (including Multi-Vendor child orders)
        // on ANY state-mutating action (payment complete, confirming,
        // awaiting_payment, cancel, fail). Leave order status untouched, record
        // a manual-review note for payment/progress actions, and only update
        // the stored invoice status when the event carries a terminal status.
        if (in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_CANCEL_ORDER,
            StatusMapper::ACTION_FAIL_ORDER,
        ), true)) {
            $terminalStatus = $this->terminalNonOpenOrderStatus($config, $order);
            if ($terminalStatus !== null) {
                $isPaymentOrProgress = in_array($action, array(
                    StatusMapper::ACTION_PAYMENT_COMPLETE,
                    StatusMapper::ACTION_CONFIRMING,
                    StatusMapper::ACTION_AWAITING_PAYMENT,
                ), true);

                if ($isPaymentOrProgress) {
                    $note = $action === StatusMapper::ACTION_PAYMENT_COMPLETE
                        ? 'Paymos: payment completed for invoice ' . $event->invoiceId()
                            . ', but the CS-Cart order is already in terminal status ' . $terminalStatus
                            . '. Order status was left unchanged; review manually or issue a refund.'
                        : 'Paymos: payment update (' . $event->type() . ') received for invoice ' . $event->invoiceId()
                            . ', but the CS-Cart order is already in terminal status ' . $terminalStatus
                            . '. Order status was left unchanged; review manually if funds settle.';
                    $this->cscart->notePayment((int) $row['cscart_order_id'], array(
                        'reason_text' => $note,
                        'transaction_id' => $this->transactionId($event),
                    ));
                }

                $this->cscart->log(
                    $action === StatusMapper::ACTION_PAYMENT_COMPLETE
                        ? 'Paymos CS-Cart blocked settlement on terminal non-open order.'
                        : 'Paymos CS-Cart blocked order update on terminal non-open order.',
                    array(
                        'reason' => 'terminal_order_status',
                        'order_id' => (int) $row['cscart_order_id'],
                        'order_status' => $terminalStatus,
                        'invoice_id' => $event->invoiceId(),
                        'event_type' => $event->type(),
                    )
                );

                if (StatusMapper::isFinalStatus($event->status())) {
                    $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
                }

                return false;
            }
        }

        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
            // Order total is in the primary currency; never fall back to the
            // snapshot row (that would compare the snapshot against itself).
            $currentAmount = $this->formatAmount($this->scalar($order, 'total', ''));
            $primaryCurrency = defined('CART_PRIMARY_CURRENCY') ? trim((string) CART_PRIMARY_CURRENCY) : '';
            $currentCurrency = strtoupper($this->scalar($order, 'currency', $primaryCurrency));
            if (!AmountGuard::isSafeToComplete(
                $row['amount'],
                $row['currency'],
                $currentAmount,
                $currentCurrency,
                $event->orderAmount(),
                $event->orderCurrency()
            )) {
                throw new \DomainException(AmountGuard::mismatchSummary(
                    $row['amount'],
                    $row['currency'],
                    $currentAmount,
                    $currentCurrency,
                    $event->orderAmount(),
                    $event->orderCurrency()
                ));
            }
        }

        $response = array(
            'order_status' => $this->statusForAction($config, $action),
            'reason_text' => $this->commentForAction($action, $event),
            'transaction_id' => $this->transactionId($event),
        );

        $this->cscart->finishPayment((int) $row['cscart_order_id'], $response);
        $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());

        return $action === StatusMapper::ACTION_PAYMENT_COMPLETE;
    }

    /**
     * On-chain tx hash from data.payment.transfers[] (latest confirmed), falling
     * back to the invoice id when the payload carries no transfers (sandbox or
     * simulated payment).
     */
    private function transactionId(WebhookEvent $event)
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        $transfers = null;
        if (isset($data['payment']['transfers']) && is_array($data['payment']['transfers'])) {
            $transfers = $data['payment']['transfers'];
        } elseif (isset($data['transfers']) && is_array($data['transfers'])) {
            $transfers = $data['transfers'];
        }

        if ($transfers !== null) {
            $confirmed = '';
            $latest = '';
            foreach ($transfers as $transfer) {
                if (!is_array($transfer) || !isset($transfer['tx_hash']) || !is_string($transfer['tx_hash']) || $transfer['tx_hash'] === '') {
                    continue;
                }
                $latest = $transfer['tx_hash'];
                $status = isset($transfer['status']) && is_string($transfer['status']) ? strtolower($transfer['status']) : '';
                if ($status === 'confirmed') {
                    $confirmed = $transfer['tx_hash'];
                }
            }
            if ($confirmed !== '') {
                return $confirmed;
            }
            if ($latest !== '') {
                return $latest;
            }
        }

        return $event->invoiceId();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRowMatchesEvent(array $row, WebhookEvent $event, $environment)
    {
        $rowEnv = isset($row['environment']) && is_scalar($row['environment']) ? trim((string) $row['environment']) : '';
        $rowProjectId = isset($row['project_id']) && is_scalar($row['project_id']) ? trim((string) $row['project_id']) : '';
        $rowExternalId = isset($row['external_order_id']) && is_scalar($row['external_order_id']) ? trim((string) $row['external_order_id']) : '';
        $rowInvoiceId = isset($row['paymos_invoice_id']) && is_scalar($row['paymos_invoice_id']) ? trim((string) $row['paymos_invoice_id']) : '';

        if ($rowEnv === '' || $rowEnv !== (string) $environment) {
            throw new \DomainException('Paymos event environment does not match CS-Cart invoice snapshot.');
        }
        if ($rowProjectId === '' || $event->projectId() === '' || $rowProjectId !== $event->projectId()) {
            throw new \DomainException('Paymos event project does not match CS-Cart invoice snapshot.');
        }
        if ($rowExternalId === '' || $event->externalOrderId() === '' || $rowExternalId !== $event->externalOrderId()) {
            throw new \DomainException('Paymos event external order does not match CS-Cart invoice snapshot.');
        }
        if ($rowInvoiceId === '' || $event->invoiceId() === '' || $rowInvoiceId !== $event->invoiceId()) {
            throw new \DomainException('Paymos event invoice id does not match CS-Cart invoice snapshot.');
        }
    }

    private function assertPayloadEnvironment(WebhookEvent $event, $environment)
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        $isTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $environment)) {
            throw new \DomainException('Webhook payload is_test does not match verified environment.');
        }
    }

    private function requiresReverseVerify(WebhookEvent $event)
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        return in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
            StatusMapper::ACTION_NOTE_PAID_LATE,
        ), true);
    }

    /**
     * @param array<string, mixed> $processorParams
     */
    private function client($environment, array $processorParams)
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $environment);
        }

        return new Client(Config::fromProcessorParams($processorParams)->clientConfigForEnvironment($environment));
    }

    /**
     * @param array<string, mixed> $order
     */
    private function wouldRollBackPaidOrder(Config $config, array $order, $action)
    {
        // Protect any at-or-past-paid order: the configured paid status plus the
        // CS-Cart built-in Complete ('C') status that merchants commonly advance
        // paid orders to. For Multi-Vendor parent orders (status='T'), check child
        // order statuses since children hold the real paid/complete status.
        $protectedStatuses = array($config->status('paid'), 'C');
        $isProtected = false;

        if (($order['is_parent_order'] ?? 'N') === 'Y') {
            $parentId = isset($order['order_id']) && is_scalar($order['order_id']) ? (int) $order['order_id'] : 0;
            $children = $parentId > 0 ? $this->cscart->getChildOrders($parentId) : array();
            foreach ($children as $child) {
                $childStatus = is_array($child) ? $this->scalar($child, 'status', '') : '';
                if ($childStatus !== '' && in_array($childStatus, $protectedStatuses, true)) {
                    $isProtected = true;
                    break;
                }
            }
        } else {
            $currentStatus = $this->scalar($order, 'status', '');
            if ($currentStatus !== '' && in_array($currentStatus, $protectedStatuses, true)) {
                $isProtected = true;
            }
        }

        if (!$isProtected) {
            return false;
        }

        return in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ), true);
    }

    /**
     * Return the matching terminal non-open CS-Cart order status code when the
     * order (or any Multi-Vendor child order) is already Cancelled ('I'),
     * Declined ('D'), Failed ('F'), or in the configured cancelled/failed status.
     *
     * @param array<string, mixed> $order
     * @return string|null
     */
    private function terminalNonOpenOrderStatus(Config $config, array $order)
    {
        $nonTerminal = array(
            $config->status('paid'),
            'C',
            $config->status('pending'),
            $config->status('confirming'),
        );
        $terminalStatuses = array();
        foreach (array('I', 'D', 'F', $config->status('cancelled'), $config->status('failed')) as $status) {
            if (!is_string($status) || $status === '' || in_array($status, $nonTerminal, true)) {
                continue;
            }
            if (!in_array($status, $terminalStatuses, true)) {
                $terminalStatuses[] = $status;
            }
        }

        $currentStatus = $this->scalar($order, 'status', '');
        if ($currentStatus !== '' && in_array($currentStatus, $terminalStatuses, true)) {
            return $currentStatus;
        }

        if (($order['is_parent_order'] ?? 'N') === 'Y') {
            $parentId = isset($order['order_id']) && is_scalar($order['order_id']) ? (int) $order['order_id'] : 0;
            $children = $parentId > 0 ? $this->cscart->getChildOrders($parentId) : array();
            foreach ($children as $child) {
                $childStatus = is_array($child) ? $this->scalar($child, 'status', '') : '';
                if ($childStatus !== '' && in_array($childStatus, $terminalStatuses, true)) {
                    return $childStatus;
                }
            }
        }

        return null;
    }

    /**
     * Diagnostic logging gated on the admin debug_logging toggle. Operational
     * failures (config/processing errors) log unconditionally; routine
     * diagnostics (duplicates, roll-back skips) only when debug is enabled.
     *
     * @param array<string, mixed> $processorParams
     * @param array<string, mixed> $context
     */
    private function debugLog(array $processorParams, $message, array $context = array())
    {
        try {
            if (!Config::fromProcessorParams($processorParams)->debugLogging()) {
                return;
            }
        } catch (\Exception $e) {
            return;
        }

        $this->cscart->log($message, $context);
    }

    private function statusForAction(Config $config, $action)
    {
        switch ($action) {
            case StatusMapper::ACTION_CONFIRMING:
                return $config->status('confirming');
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return $config->status('paid');
            case StatusMapper::ACTION_FAIL_ORDER:
                return $config->status('failed');
            case StatusMapper::ACTION_CANCEL_ORDER:
                return $config->status('cancelled');
            case StatusMapper::ACTION_AWAITING_PAYMENT:
            default:
                return $config->status('pending');
        }
    }

    private function commentForAction($action, WebhookEvent $event)
    {
        $invoice = $event->invoiceId();
        switch ($action) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'Paymos payment is confirming. Invoice: ' . $invoice;
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return 'Paymos payment completed. Invoice: ' . $invoice;
            case StatusMapper::ACTION_FAIL_ORDER:
                return 'Paymos payment failed or remained underpaid. Invoice: ' . $invoice;
            case StatusMapper::ACTION_CANCEL_ORDER:
                return 'Paymos invoice expired or was cancelled. Invoice: ' . $invoice;
            default:
                return 'Awaiting Paymos payment. Invoice: ' . $invoice;
        }
    }

    private function formatAmount($value)
    {
        // Keep invalid native amounts invalid for AmountGuard, never rounded
        // into an apparently matching payment amount.
        return AmountGuard::normalizeDecimal($value);
    }

    /**
     * @param array<string, mixed> $source
     */
    private function scalar(array $source, $key, $fallback)
    {
        return isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== ''
            ? trim((string) $source[$key])
            : (string) $fallback;
    }

    private function commitEvent()
    {
        if (method_exists($this->eventStore, 'commit')) {
            $this->eventStore->commit();
        }
    }

    private function releaseEvent()
    {
        if (method_exists($this->eventStore, 'release')) {
            $this->eventStore->release();
        }
    }
}
