{capture name="mainbox"}
{assign var="paymos_summary" value=null}
{if !empty($paymos_refund_panel.summary)}{assign var="paymos_summary" value=$paymos_refund_panel.summary}{/if}
{assign var="paymos_asset_currency" value=""}
{if !empty($paymos_summary.refund_asset) && !empty($paymos_summary.refund_asset.currency)}{assign var="paymos_asset_currency" value=$paymos_summary.refund_asset.currency}{/if}
<p>{__("paymos.refund_order")} #{$paymos_refund_panel.order_id|default:""|escape}</p>
<dl class="dl-horizontal">
    <dt>{__("paymos.refund_full")}</dt><dd>{if !empty($paymos_summary.full_refund_amount)}{$paymos_summary.full_refund_amount|escape}{if $paymos_asset_currency != ""} {$paymos_asset_currency|escape}{/if}{else}—{/if}</dd>
    <dt>{__("paymos.refund_overpayment")}</dt><dd>{if !empty($paymos_summary.overpayment_refund_amount)}{$paymos_summary.overpayment_refund_amount|escape}{if $paymos_asset_currency != ""} {$paymos_asset_currency|escape}{/if}{else}—{/if}</dd>
    <dt>{__("paymos.refund_recipient")}</dt><dd>{if !empty($paymos_summary.sender_address)}{$paymos_summary.sender_address|escape}{else}—{/if}</dd>
</dl>
{if empty($paymos_refund_panel.can_full) && empty($paymos_refund_panel.can_overpayment)}<p class="muted" role="status">{__("paymos.refund_unavailable")}</p>{/if}
<form action="{"paymos.refund"|fn_url}" method="post">
    <input type="hidden" name="security_hash" value="{$paymos_refund_security_hash|default:""|escape}" />
    <input type="hidden" name="order_id" value="{$paymos_refund_panel.order_id|default:""|escape}" />
    <input type="hidden" name="request_token" value="{$paymos_refund_panel.request_token|default:""|escape}" />
    <button type="submit" name="refund_mode" value="full" class="btn" data-copy="refund_full_action" {if empty($paymos_refund_panel.can_full)}disabled{/if}>{__("paymos.refund_full_action")}</button>
    <button type="submit" name="refund_mode" value="overpayment" class="btn" data-copy="refund_overpayment_action" {if empty($paymos_refund_panel.can_overpayment)}disabled{/if}>{__("paymos.refund_overpayment_action")}</button>
</form>
{if !empty($paymos_refund_panel.operations)}
{foreach $paymos_refund_panel.operations as $operation}
<div class="well">
    <dl class="dl-horizontal">
        <dt>{__("paymos.refund_type")}</dt><dd>{$operation.mode|default:""|escape}</dd>
        <dt>{__("paymos.refund_transfer_record")}</dt><dd>{$operation.cash_state|default:""|escape} / {$operation.projection_state|default:""|escape}</dd>
        <dt>{__("paymos.refund_amount")}</dt><dd>{if !empty($operation.observation) && !empty($operation.observation.amount)}{$operation.observation.amount|escape}{if !empty($operation.observation.currency)} {$operation.observation.currency|escape}{/if}{if !empty($operation.observation.network)} {$operation.observation.network|escape}{/if}{else}—{/if}</dd>
        <dt>{__("paymos.refund_recipient")}</dt><dd>{if !empty($operation.observation) && !empty($operation.observation.first_sender)}{$operation.observation.first_sender|escape}{else}—{/if}</dd>
        {if !empty($operation.full_draft)}<dt>{__("paymos.refund_order_total")}</dt><dd>{$operation.full_draft.amount|default:""|escape}{if !empty($operation.full_draft.currency)} {$operation.full_draft.currency|escape}{/if}</dd>{/if}
        {if !empty($operation.review_reason)}<dt>{__("paymos.refund_reason")}</dt><dd>{$operation.review_reason|escape}</dd>{/if}
    </dl>
    <form action="{"paymos.refund_reconcile"|fn_url}" method="post">
        <input type="hidden" name="security_hash" value="{$paymos_refund_security_hash|default:""|escape}" />
        <input type="hidden" name="order_id" value="{$paymos_refund_panel.order_id|default:""|escape}" />
        <input type="hidden" name="operation_id" value="{$operation.operation_id|default:""|escape}" />
        <button type="submit" class="btn">{if !empty($operation.mode) && $operation.mode == "full"}{__("paymos.refund_check_full")}{else}{__("paymos.refund_check_overpayment")}{/if}</button>
    </form>
</div>
{/foreach}
{/if}
{if !empty($paymos_refund_panel.unbound)}
{foreach $paymos_refund_panel.unbound as $observation}
<div class="well">
    {if !empty($observation.observation)}
    <p>{__("paymos.refund_external")}: {$observation.observation.mode|default:""|escape} / {$observation.observation.status|default:""|escape}</p>
    <p>{$observation.observation.amount|default:""|escape}{if !empty($observation.observation.currency)} {$observation.observation.currency|escape}{/if}{if !empty($observation.observation.network)} {$observation.observation.network|escape}{/if}</p>
    {/if}
    {if !empty($observation.review_reason)}<p>{__("paymos.refund_reason")}: {$observation.review_reason|escape}</p>{/if}
</div>
{/foreach}
{/if}
{/capture}
{include file="common/mainbox.tpl" title=__("paymos.refunds") content=$smarty.capture.mainbox}
