{strip}
<div class="listing accounts">
	<div class="header">
		<h1>{tr}Accounts{/tr}</h1>
	</div>
	<div class="body">
		<h2>{tr}Next{/tr} {$days} {tr}days{/tr}</h2>
		{if $forecast}
			<p class="help-block">{tr}Planned lines not yet marked paid across the bank accounts; one whose date has come stays until you tick it. Each cash account has its own balance column, so you can see when one needs topping up from another, with the total at the end. They start from where each account stands:{/tr} {$startBalance} {tr}together.{/tr} {tr}Press the tick when one has been paid: it becomes a transaction on the account waiting for its statement line.{/tr}</p>
			<table class="table table-condensed table-striped">
				<thead><tr><th>{tr}Due{/tr}</th><th>{tr}Account{/tr}</th><th>{tr}What{/tr}</th><th>{tr}Repeat{/tr}</th><th class="text-right">{tr}Paid out{/tr}</th><th class="text-right">{tr}Paid in{/tr}</th>{foreach $cashCols as $c}<th class="text-right">{$c.title|escape}</th>{/foreach}<th class="text-right">{tr}Total{/tr}</th><th></th></tr></thead>
				<tbody>
					<tr class="info">
						<td colspan="6"><strong>{tr}Opening balance{/tr}</strong> <small>{tr}(each account as at its own balance date){/tr}</small></td>
						{foreach $cashCols as $c}<td class="text-right">{$opening[$c.account_id].amount}{if $opening[$c.account_id].as_at}<br /><small>{$opening[$c.account_id].as_at}{if $opening[$c.account_id].source == 'noted'} ({tr}noted{/tr}){/if}</small>{/if}</td>{/foreach}
						<td class="text-right">{$startBalance}</td><td></td>
					</tr>
					{foreach $forecast as $f}
						<tr>
							<td>{$f.date|escape}{if $f.overdue} <span class="label label-warning">{tr}due{/tr}</span>{/if}</td>
							<td><a href="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php?content_id={$f.account_id}">{$f.account|escape}</a></td>
							<td>{$f.description|escape}{if $f.via == 'paypal'} <small>(PayPal)</small>{/if}</td>
							<td><a href="{$smarty.const.ACCOUNTS_PKG_URL}plan.php?content_id={$f.account_id}&amp;xref_id={$f.xref_id}" title="{tr}Edit this planned line{/tr}">{if $f.repeat}{$f.repeat|escape}{else}{tr}once{/tr}{/if}</a></td>
							<td class="text-right">{$f.out}</td><td class="text-right">{$f.in}</td>{foreach $cashCols as $c}<td class="text-right{if $f.bal[$c.account_id].neg} text-danger{/if}">{$f.bal[$c.account_id].v}</td>{/foreach}<td class="text-right{if $f.negTotal} text-danger{/if}">{$f.balance}</td>
							<td class="text-right">{if $canNote && $f.movable}{form class="form-inline" style="display:inline"}<input type="hidden" name="account_id" value="{$f.account_id}" /><input type="hidden" name="days" value="{$days}" /><button type="submit" class="btn btn-link btn-xs" name="mark_paid" value="{$f.xref_id}" title="{tr}Paid: add it to the account as a transaction awaiting its statement line{/tr}">{biticon ipackage="icons" iname="dialog-ok-apply" iexplain="Mark paid"}</button>{/form}{/if}</td>
						</tr>
					{/foreach}
				</tbody>
				<tfoot>
					<tr><th colspan="4">{tr}Total{/tr}</th><th class="text-right">{$totalOut}</th><th class="text-right">{$totalIn}</th><th colspan="{$spanFoot}"></th></tr>
					<tr><th colspan="{$spanSpare}">{tr}Spare (paid in less paid out){/tr}</th><th class="text-right">{$spare}</th><th></th></tr>
				</tfoot>
			</table>
		{else}
			<p>{tr}Nothing planned in this period. Add planned lines from an account's Planned page.{/tr}</p>
		{/if}
		{if $balances}
			<h2>{tr}Balances{/tr}</h2>
			{form}
				<table class="table table-condensed">
					<thead><tr><th>{tr}Account{/tr}</th><th class="text-right">{tr}Balance{/tr}</th><th>{tr}As at{/tr}</th>{if $canNote}<th>{tr}Note a new balance{/tr}</th>{/if}</tr></thead>
					<tbody>
						{foreach $balances as $b}
							<tr>
								<td><a href="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php?content_id={$b.account_id}">{$b.title|escape}</a>{if !$b.cash} <small>({tr}not cash{/tr})</small>{/if}</td>
								<td class="text-right">{$b.amount}</td>
								<td>{if $b.source == 'statement'}{$b.as_at} <small>({tr}statement{/tr})</small>{elseif $b.source == 'noted'}{$b.as_at} <small>({tr}noted{/tr})</small>{else}<small>{tr}opening{/tr}</small>{/if}</td>
								{if $canNote}<td><input type="text" class="form-control" name="balance[{$b.account_id}]" value="" style="width:9em" /></td>{/if}
							</tr>
						{/foreach}
					</tbody>
				</table>
				{if $canNote}<p><input type="submit" class="btn btn-default" name="note_balance" value="{tr}Save balances{/tr}" /></p>{/if}
			{/form}
		{/if}
		<h2>{tr}Accounts{/tr}</h2>
		{if $accounts}
			<table class="table table-condensed table-striped">
				<thead>
					<tr><th>{tr}Account{/tr}</th><th>{tr}Kind{/tr}</th><th>{tr}Contact{/tr}</th><th>{tr}Transactions{/tr}</th><th>{tr}Due, to confirm{/tr}</th><th>{tr}Awaiting statement{/tr}</th></tr>
				</thead>
				<tbody>
					{foreach $accounts as $a}
						<tr>
							<td><a href="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php?content_id={$a.content_id|escape}">{$a.title|escape}</a></td>
							<td>{if $a.content_type_guid == 'accountspaypal'}{tr}PayPal{/tr}{elseif $a.content_type_guid == 'accountsrent'}{tr}Rent{/tr}{else}{tr}Bank{/tr}{/if}</td>
							<td>{$a.contact_title|escape}</td>
							<td>{$a.txn_count|escape}</td>
							<td>{if !empty($counts[$a.content_id].due)}<a href="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php?content_id={$a.content_id|escape}">{$counts[$a.content_id].due}</a>{/if}</td>
							<td>{if !empty($counts[$a.content_id].awaiting)}<a href="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php?content_id={$a.content_id|escape}">{$counts[$a.content_id].awaiting}</a>{/if}</td>
						</tr>
					{/foreach}
				</tbody>
			</table>
		{else}
			<p>{tr}No accounts yet.{/tr}</p>
		{/if}
		{if $canCreate}
			<p><a class="btn btn-default" href="{$smarty.const.ACCOUNTS_PKG_URL}edit_account.php">{tr}New account{/tr}</a></p>
		{/if}
	</div>
</div>
{/strip}
