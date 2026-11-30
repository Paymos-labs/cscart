{assign var="paymos_uid" value=$payment_id|default:"new"|escape:"html"}
{assign var="paymos_mode_val" value="sandbox"}
{if !empty($processor_params.mode)}{assign var="paymos_mode_val" value=$processor_params.mode}{/if}
{assign var="paymos_pending_val" value="O"}
{if !empty($processor_params.pending_status)}{assign var="paymos_pending_val" value=$processor_params.pending_status}{/if}
{assign var="paymos_paid_val" value="P"}
{if !empty($processor_params.paid_status)}{assign var="paymos_paid_val" value=$processor_params.paid_status}{/if}
{assign var="paymos_confirming_val" value="O"}
{if !empty($processor_params.confirming_status)}{assign var="paymos_confirming_val" value=$processor_params.confirming_status}{/if}
{assign var="paymos_failed_val" value="F"}
{if !empty($processor_params.failed_status)}{assign var="paymos_failed_val" value=$processor_params.failed_status}{/if}
{assign var="paymos_cancelled_val" value="D"}
{if !empty($processor_params.cancelled_status)}{assign var="paymos_cancelled_val" value=$processor_params.cancelled_status}{/if}
{assign var="paymos_debug_val" value="N"}
{if !empty($processor_params.debug_logging)}{assign var="paymos_debug_val" value=$processor_params.debug_logging}{/if}

<div class="control-group">
    <label class="control-label" for="paymos-refund-order_{$paymos_uid}">{__("paymos.refund_an_order")}</label>
    <div class="controls">
        <input type="number" min="1" id="paymos-refund-order_{$paymos_uid}" class="input-small" aria-label="{__("paymos.refund_order_id")|escape}" />
        <button type="button" class="btn" id="paymos-refund-open_{$paymos_uid}" data-url="{"paymos.refunds"|fn_url|escape}">{__("paymos.refund_open")}</button>
    </div>
</div>
<script>
{literal}
(function () {
    var uid = '{/literal}{$paymos_uid|escape:"javascript"}{literal}';
    var button = document.getElementById('paymos-refund-open_' + uid);
    var input = document.getElementById('paymos-refund-order_' + uid);
    if (!button || !input) return;
    button.addEventListener('click', function () {
        var orderId = String(input.value || '').trim();
        if (!/^[1-9][0-9]*$/.test(orderId)) return;
        var baseUrl = button.getAttribute('data-url') || '';
        if (!baseUrl) return;
        var sep = baseUrl.indexOf('?') === -1 ? '?' : '&';
        window.location.href = baseUrl + sep + 'order_id=' + encodeURIComponent(orderId);
    });
}());
{/literal}
</script>

<div class="control-group">
    <label class="control-label" for="paymos_mode_{$paymos_uid}">{__("paymos.mode")}</label>
    <div class="controls">
        <select name="payment_data[processor_params][mode]" id="paymos_mode_{$paymos_uid}">
            <option value="sandbox" {if $paymos_mode_val == "sandbox"}selected="selected"{/if}>{__("paymos.mode_sandbox")}</option>
            <option value="live" {if $paymos_mode_val == "live"}selected="selected"{/if}>{__("paymos.mode_live")}</option>
        </select>
        <p class="muted description">{__("paymos.mode_description")}</p>
    </div>
</div>

<div class="control-group">
    <label class="control-label" for="paymos-connect-button_{$paymos_uid}">{__("paymos.connect_paymos")}</label>
    <div class="controls">
        <button type="button" class="btn btn-primary" id="paymos-connect-button_{$paymos_uid}">{__("paymos.connect_paymos")}</button>
        <span id="paymos-connect-status_{$paymos_uid}" class="muted" aria-live="polite"></span>
    </div>
</div>

<script>
{* Smarty owns { and } — an object literal whose brace is followed by a name and a
   colon ({security_hash: …}, {'Content-Type': …}) is parsed as a tag and aborts the
   whole page with a compiler error, so the script lives inside {literal} and only
   the escaped template expressions punch back out. *}
{literal}
(function (_, $) {
    var uid = '{/literal}{$paymos_uid|escape:"javascript"}{literal}';
    var button = document.getElementById('paymos-connect-button_' + uid);
    var status = document.getElementById('paymos-connect-status_' + uid);
    var urls = {
        connect_start: '{/literal}{"paymos.connect_start"|fn_url|escape:"javascript"}{literal}',
        connect_poll: '{/literal}{"paymos.connect_poll"|fn_url|escape:"javascript"}{literal}'
    };
    var messages = {
        starting: '{/literal}{__("paymos.connect_starting")|escape:"javascript"}{literal}',
        waiting: '{/literal}{__("paymos.connect_waiting")|escape:"javascript"}{literal}',
        tab_blocked: '{/literal}{__("paymos.connect_tab_blocked")|escape:"javascript"}{literal}',
        open_approval: '{/literal}{__("paymos.connect_open_approval")|escape:"javascript"}{literal}',
        code: '{/literal}{__("paymos.connect_code")|escape:"javascript"}{literal}',
        timed_out: '{/literal}{__("paymos.connect_timed_out")|escape:"javascript"}{literal}',
        request_failed: '{/literal}{__("paymos.connect_request_failed")|escape:"javascript"}{literal}',
        unexpected_response: '{/literal}{__("paymos.connect_unexpected_response")|escape:"javascript"}{literal}'
    };
    if (!button || !status) return;
    function post(mode, extra) {
        var body = {security_hash: (_ && _.security_hash) ? _.security_hash : ''};
        if (extra) { Object.keys(extra).forEach(function (k) { body[k] = extra[k]; }); }
        return fetch(urls[mode], {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: new URLSearchParams(body).toString()
        }).then(function (response) {
            var contentType = (response.headers && response.headers.get('content-type')) || '';
            if (contentType.toLowerCase().indexOf('application/json') === -1) {
                throw new Error(messages.unexpected_response);
            }
            return response.json().then(function (data) {
                if (!response.ok) {
                    var msg = (data && data.error) ? String(data.error) : messages.request_failed;
                    throw new Error(msg);
                }
                return data || {};
            });
        });
    }

    // Renders the recovery path as real markup so the merchant can still reach the
    // approval page after the browser blocked the tab.
    function manualApproval(url, userCode) {
        status.textContent = '';
        var reason = document.createTextNode(messages.tab_blocked + ' ');
        var link = document.createElement('a');
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = messages.open_approval;
        var code = document.createTextNode(' ' + messages.code + ' ' + userCode);
        status.appendChild(reason);
        status.appendChild(link);
        status.appendChild(code);
    }

    button.addEventListener('click', function () {
        button.disabled = true;
        status.textContent = ' ' + messages.starting;

        // Opened synchronously: browsers only honour window.open for a few seconds
        // after the click, so opening it once the start request resolves is blocked
        // on slow connections. No feature string — any feature string asks for a
        // popup window, which blockers reject far more often than a plain tab.
        var tab = window.open('', '_blank');
        if (tab) {
            try { tab.opener = null; } catch (error) { /* cross-origin hardening only */ }
        }

        var maxPollMs = 15 * 60 * 1000;
        var deadline = Date.now() + maxPollMs;

        post('connect_start', {paymos_return_url: window.location.href}).then(function (result) {
            if (result.error) throw new Error(result.error);
            var verificationUrl = typeof result.verification_url === 'string' ? result.verification_url : '';
            if (verificationUrl.toLowerCase().indexOf('https://') !== 0) {
                throw new Error(messages.unexpected_response);
            }
            if (tab && !tab.closed) {
                tab.location = verificationUrl;
                status.textContent = ' ' + messages.waiting + ' ' + messages.code + ' ' + result.user_code;
            } else {
                manualApproval(verificationUrl, result.user_code);
            }
            var interval = Math.max(1, Number(result.interval || 5)) * 1000;
            window.setTimeout(function poll() {
                if (!document.body || !document.body.contains(button)) {
                    return;
                }
                if (Date.now() > deadline) {
                    status.textContent = ' ' + messages.timed_out;
                    button.disabled = false;
                    return;
                }
                post('connect_poll').then(function (next) {
                    if (!document.body || !document.body.contains(button)) {
                        return;
                    }
                    if (next.error) throw new Error(next.error);
                    if (next.status === 'connected') { window.location.reload(); return; }
                    if (next.status === 'slow_down') {
                        // RFC 8628 §3.5: persist the +5s interval increase for all subsequent polls.
                        interval += 5000;
                    }
                    window.setTimeout(poll, interval);
                }).catch(function (error) {
                    status.textContent = ' ' + error.message;
                    button.disabled = false;
                });
            }, interval);
        }).catch(function (error) {
            if (tab && !tab.closed) { tab.close(); }
            status.textContent = ' ' + error.message;
            button.disabled = false;
        });
    });
}(window.Tygh || {}, window.Tygh ? window.Tygh.$ : null));
{/literal}
</script>

<div class="control-group">
    <label class="control-label" for="paymos_pending_status_{$paymos_uid}">{__("paymos.pending_status")}</label>
    <div class="controls">
        <input type="text"
               name="payment_data[processor_params][pending_status]"
               id="paymos_pending_status_{$paymos_uid}"
               value="{$paymos_pending_val|escape}"
               class="input-small" />
    </div>
</div>

<div class="control-group">
    <label class="control-label" for="paymos_paid_status_{$paymos_uid}">{__("paymos.paid_status")}</label>
    <div class="controls">
        <input type="text"
               name="payment_data[processor_params][paid_status]"
               id="paymos_paid_status_{$paymos_uid}"
               value="{$paymos_paid_val|escape}"
               class="input-small" />
    </div>
</div>

<div class="control-group">
    <label class="control-label" for="paymos_confirming_status_{$paymos_uid}">{__("paymos.confirming_status")}</label>
    <div class="controls">
        <input type="text"
               name="payment_data[processor_params][confirming_status]"
               id="paymos_confirming_status_{$paymos_uid}"
               value="{$paymos_confirming_val|escape}"
               class="input-small" />
    </div>
</div>

<div class="control-group">
    <label class="control-label" for="paymos_failed_status_{$paymos_uid}">{__("paymos.failed_status")}</label>
    <div class="controls">
        <input type="text"
               name="payment_data[processor_params][failed_status]"
               id="paymos_failed_status_{$paymos_uid}"
               value="{$paymos_failed_val|escape}"
               class="input-small" />
    </div>
</div>

<div class="control-group">
    <label class="control-label" for="paymos_cancelled_status_{$paymos_uid}">{__("paymos.cancelled_status")}</label>
    <div class="controls">
        <input type="text"
               name="payment_data[processor_params][cancelled_status]"
               id="paymos_cancelled_status_{$paymos_uid}"
               value="{$paymos_cancelled_val|escape}"
               class="input-small" />
    </div>
</div>

<div class="control-group">
    <label class="control-label" for="paymos_debug_logging_{$paymos_uid}">{__("paymos.debug_logging")}</label>
    <div class="controls">
        <input type="hidden" name="payment_data[processor_params][debug_logging]" value="N" />
        <input type="checkbox"
               name="payment_data[processor_params][debug_logging]"
               id="paymos_debug_logging_{$paymos_uid}"
               value="Y"
               {if $paymos_debug_val == "Y"}checked="checked"{/if} />
    </div>
</div>
