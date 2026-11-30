{strip}
<div class="display accounts">
	<div class="header">
		<div class="floaticon">
			{if $canPlan}<a title="{tr}Planned lines{/tr}" href="{$smarty.const.ACCOUNTS_PKG_URL}plan.php?content_id={$gContent->mContentId}">{biticon ipackage="icons" iname="x-office-calendar" iexplain="Planned lines"}</a>{/if}
			{if $canImport}<a title="{tr}Import statements{/tr}" href="{$smarty.const.ACCOUNTS_PKG_URL}import_statement.php?content_id={$gContent->mContentId}">{biticon ipackage="icons" iname="go-down" iexplain="Import statements"}</a>{/if}
			{if $canUpdate}<a title="{tr}Edit{/tr}" href="{$smarty.const.ACCOUNTS_PKG_URL}edit_account.php?content_id={$gContent->mContentId}">{biticon ipackage="icons" iname="accessories-text-editor" iexplain="Edit"}</a>{/if}
		</div>
		<h1>{$gContent->getTitle()|escape}</h1>
		{if $contactLink && $contactLink.xref}
			<p>{tr}Contact{/tr}: <a href="{$smarty.const.BIT_ROOT_URL}index.php?content_id={$contactLink.xref|escape}">{$contactLink.contact_title|escape}</a></p>
		{/if}
	</div>
	<div class="body">
		{if $filled}<p class="alert alert-success">{$filled} {tr}more lines linked to suppliers{/tr}.</p>{/if}
		<form method="get" action="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php" class="form-inline">
			<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
			<label for="ty">{tr}Tax year{/tr}</label>
			<select name="ty" id="ty" class="form-control" onchange="this.form.submit()">
				<option value="">{tr}All{/tr}</option>
				{foreach $taxYears as $y}<option value="{$y|escape}"{if $y == $ty} selected="selected"{/if}>{$y|escape}</option>{/foreach}
			</select>
			<noscript><input type="submit" class="btn btn-default" value="{tr}Show{/tr}" /></noscript>
			<span class="help-block">{$total} {tr}lines{/tr}{if $opening !== null}; {tr}opening balance{/tr} {$opening}{/if}{if $closing !== ''}; {tr}closing balance{/tr} {$closing}{/if}</span>
		</form>
		{jstabs}
			{jstab title="Statement"}
		{if $rows}
			<table class="table table-condensed table-striped">
				<thead>
					<tr><th>{tr}Date{/tr}</th><th>{tr}Type{/tr}</th><th>{tr}Description{/tr}</th><th>{tr}Supplier{/tr}</th><th class="text-right">{tr}Paid out{/tr}</th><th class="text-right">{tr}Paid in{/tr}</th><th class="text-right">{tr}Balance{/tr}</th></tr>
				</thead>
				<tbody>
					{foreach $rows as $r}
						<tr>
							<td>{$r.date|escape}</td><td>{$r.item|escape}</td><td>{$r.desc|escape}{if $r.via}<br /><small class="text-muted">{$r.via|escape}</small>{/if}</td>
							<td>{if $r.supplier_id}<a href="{$smarty.const.BIT_ROOT_URL}index.php?content_id={$r.supplier_id}">{$r.supplier|escape}</a>{/if}{if $canUpdate} <a class="btn btn-default btn-xs" title="{tr}Set supplier{/tr}" href="{$smarty.const.ACCOUNTS_PKG_URL}edit_line.php?content_id={$gContent->mContentId}&amp;xref_id={$r.xref_id}&amp;ty={$ty|escape:'url'}&amp;page={$page}">{if $r.supplier_id}{tr}Change{/tr}{else}{tr}Set{/tr}{/if}</a>{/if}</td>
							<td class="text-right">{$r.out}</td><td class="text-right">{$r.in}</td><td class="text-right">{$r.balance}</td>
						</tr>
					{/foreach}
				</tbody>
			</table>
			{pagination}
		{else}
			<p>{tr}No transactions yet.{/tr}</p>
		{/if}
			{/jstab}
			{if $isPaypalAcct}{jstab title="Unmatched"}
		<h3>{tr}PayPal money in or out with no bank line yet{/tr}</h3>
		{if $ppUnmatched}
			<p class="help-block">{tr}Funding and payout lines the import could not pair with a bank line (same amount, a few days either side). The bank line may not be imported yet: importing a bank statement tries again by itself. Pair one by hand here if it will not.{/tr}</p>
			{form}
				<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
				<table class="table table-condensed">
					<thead><tr><th>{tr}Date{/tr}</th><th>{tr}Type{/tr}</th><th>{tr}Who{/tr}</th><th class="text-right">{tr}Amount{/tr}</th>{if $canUpdate}<th>{tr}Bank line{/tr}</th>{/if}</tr></thead>
					<tbody>
						{foreach $ppUnmatched as $u}
							<tr><td>{$u.date|escape}</td><td>{$u.item|escape}</td><td>{$u.name|escape}</td><td class="text-right">{$u.amount}</td>
								{if $canUpdate}<td>{if $u.cands}<select name="bank[{$u.xref_id}]" class="form-control input-sm">{foreach $u.cands as $c}<option value="{$c.xref_id}">{if $c.exact}= {/if}{$c.label|escape}</option>{/foreach}</select> <button type="submit" class="btn btn-default btn-xs" name="link_paypal" value="{$u.xref_id}" title="{tr}Pair with the chosen bank line{/tr}">{biticon ipackage="icons" iname="dialog-ok" iexplain="Pair"}</button>{else}<small>{tr}no bank line to pick{/tr}</small>{/if}</td>{/if}
							</tr>
						{/foreach}
					</tbody>
				</table>
			{/form}
		{else}
			<p>{tr}None: every funding and payout line is paired with a bank line.{/tr}</p>
		{/if}
		<h3>{tr}Bank lines naming PayPal with no PayPal line{/tr}</h3>
		{if $bankUnmatched}
			<p class="help-block">{tr}Bank lines that mention PayPal and have no funding or payout line paired with them, on any account. A PayPal row for them may not be imported yet.{/tr}</p>
			<table class="table table-condensed">
				<thead><tr><th>{tr}Date{/tr}</th><th>{tr}Account{/tr}</th><th>{tr}Description{/tr}</th><th class="text-right">{tr}Amount{/tr}</th></tr></thead>
				<tbody>{foreach $bankUnmatched as $b}<tr><td>{$b.date|escape}</td><td>{$b.account|escape}</td><td>{$b.desc|escape}</td><td class="text-right">{$b.amount}</td></tr>{/foreach}</tbody>
			</table>
		{else}
			<p>{tr}None.{/tr}</p>
		{/if}
			{/jstab}{/if}
			{if $dueRows || $unrecRows || $canPlan}{jstab title="Unreconciled"}
		{if $dueRows}
			<h3>{tr}Due, not yet marked paid{/tr}</h3>
			<p class="help-block">{tr}Planned lines dated on or before the day this account's balance is held at, so not in the front-page list. Press the tick when one has been paid and it becomes a transaction waiting for its statement line. One that has not happened yet (a PayPal payment, say) just waits here.{/tr}</p>
			<table class="table table-condensed">
				<thead><tr><th>{tr}Due{/tr}</th><th>{tr}What{/tr}</th><th class="text-right">{tr}Paid out{/tr}</th><th class="text-right">{tr}Paid in{/tr}</th><th></th></tr></thead>
				<tbody>
					{foreach $dueRows as $r}
						<tr><td>{$r.date|escape}</td><td>{$r.description|escape}{if $r.via == 'paypal'} <small>(PayPal)</small>{/if}</td><td class="text-right">{$r.out}</td><td class="text-right">{$r.in}</td>
							<td class="text-right">{if $canPlan}{form class="form-inline" style="display:inline"}<input type="hidden" name="content_id" value="{$gContent->mContentId}" /><button type="submit" class="btn btn-link btn-xs" name="mark_paid" value="{$r.xref_id}" title="{tr}Paid: add it to the account as a transaction awaiting its statement line{/tr}">{biticon ipackage="icons" iname="dialog-ok-apply" iexplain="Mark paid"}</button>{/form}{/if}</td></tr>
					{/foreach}
				</tbody>
			</table>
		{/if}
		<h3>{tr}Paid, awaiting the statement{/tr}</h3>
		{if $unrecRows}
			<p class="help-block">{tr}Transactions you have marked paid that are not on a statement yet. They are not in the Statement tab or its running balance, and they do not change your balance. A statement import matches them by amount and date and clears them by itself; pair one by hand here only if it did not.{/tr}</p>
			{form}
				<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
				<table class="table table-condensed">
					<thead><tr><th>{tr}Paid{/tr}</th><th>{tr}What{/tr}</th><th class="text-right">{tr}Paid out{/tr}</th><th class="text-right">{tr}Paid in{/tr}</th>{if $canPlan}<th>{tr}Matches statement line{/tr}</th><th></th>{/if}</tr></thead>
					<tbody>
						{foreach $unrecRows as $u}
							<tr><td>{$u.date|escape}</td><td>{$u.description|escape}</td><td class="text-right">{$u.out}</td><td class="text-right">{$u.in}</td>
								{if $canPlan}<td>{if $u.cands}<select name="line[{$u.xref_id}]" class="form-control input-sm">{foreach $u.cands as $c}<option value="{$c.xref_id}">{if $c.exact}= {/if}{$c.label|escape}</option>{/foreach}</select> <button type="submit" class="btn btn-default btn-xs" name="reconcile_unrec" value="{$u.xref_id}" title="{tr}Match to the chosen statement line and clear it{/tr}">{biticon ipackage="icons" iname="dialog-ok" iexplain="Match"}</button>{else}<small>{tr}no statement line yet{/tr}</small>{/if}</td>
								<td class="text-right"><button type="submit" class="btn btn-link btn-xs" name="discard_unrec" value="{$u.xref_id}" onclick="return confirm('{tr}Discard this transaction? Use it only if it was marked paid by mistake.{/tr}')" title="{tr}Marked paid by mistake{/tr}">{biticon ipackage="icons" iname="edit-delete" iexplain="Discard"}</button></td>{/if}
							</tr>
						{/foreach}
					</tbody>
				</table>
			{/form}
		{else}
			<p>{tr}None.{/tr}</p>
		{/if}
			{/jstab}{/if}
			{if $planRows || $canPlan}{jstab title="Planned"}
		{if $planRows}
			{if $canPlan}<p><a href="{$smarty.const.ACCOUNTS_PKG_URL}plan.php?content_id={$gContent->mContentId}">{tr}Edit planned lines{/tr}</a></p>{/if}
			<p class="help-block">{tr}From a balance now of{/tr} {$planNow}, {tr}starting the day after it.{/tr}</p>
			<table class="table table-condensed">
				<thead><tr><th>{tr}Due{/tr}</th><th>{tr}What{/tr}</th><th class="text-right">{tr}Paid out{/tr}</th><th class="text-right">{tr}Paid in{/tr}</th><th class="text-right">{tr}Projected balance{/tr}</th><th></th></tr></thead>
				<tbody>
					{foreach $planRows as $r}
						<tr class="text-muted"><td>{$r.date|escape}</td><td>{$r.description|escape}</td><td class="text-right">{$r.out}</td><td class="text-right">{$r.in}</td><td class="text-right">{$r.balance}</td>
							<td class="text-right">{if $canPlan && $r.movable}{form class="form-inline" style="display:inline"}<input type="hidden" name="content_id" value="{$gContent->mContentId}" /><button type="submit" class="btn btn-link btn-xs" name="mark_paid" value="{$r.xref_id}" title="{tr}Paid: add it to the account as a transaction awaiting its statement line{/tr}">{biticon ipackage="icons" iname="dialog-ok-apply" iexplain="Mark paid"}</button>{/form}{/if}</td></tr>
					{/foreach}
				</tbody>
			</table>
		{elseif $canPlan}
			<p><a href="{$smarty.const.ACCOUNTS_PKG_URL}plan.php?content_id={$gContent->mContentId}">{tr}Add planned lines{/tr}</a></p>
		{/if}
			{/jstab}{/if}
		{/jstabs}
	</div>
</div>
{/strip}
