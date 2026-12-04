{strip}
<div class="edit accounts">
	<div class="header">
		<h1>{tr}Import statements{/tr}: <a href="{$gContent->getDisplayUrl()}">{$gContent->getTitle()|escape}</a></h1>
	</div>
	<div class="body">
		{if !$isPaypal}
			<p class="well well-sm">
				{tr}Importing into{/tr}: <strong>{$gContent->getTitle()|escape}</strong>
				{if $bankNumber}&nbsp;&mdash; {tr}sort code{/tr} {$bankSortText|escape|default:'?'}, {tr}account{/tr} {$bankNumber|escape}
				{else}&nbsp;&mdash; <span class="text-muted">{tr}no account number recorded, so statements are not checked against it.{/tr} <a href="{$smarty.const.ACCOUNTS_PKG_URL}edit_account.php?content_id={$gContent->mContentId}">{tr}Add it{/tr}</a></span>{/if}
			</p>
		{/if}
		{formfeedback error=$errors}
		{if $result}
			<p class="alert alert-success">{tr}Added{/tr} {$result.added} {tr}transactions{/tr}{if $result.failed}, {$result.failed} {tr}failed{/tr}{/if}.{if $result.linked} {$result.linked} {tr}linked to suppliers{/tr}.{/if}{if $result.reconciled} {$result.reconciled} {tr}unreconciled transactions matched to statement lines{/tr}.{/if}{if $result.paypal} {tr}PayPal and bank lines paired{/tr}: {$result.paypal.linked}; {tr}PayPal lines still without a bank line{/tr}: {$result.paypal.paypal_left}; {tr}bank lines mentioning PayPal still without a PayPal line{/tr}: {$result.paypal.bank_left}.{/if}{if $result.opening !== null} {tr}Opening balance set to{/tr} {$result.opening|escape}.{/if} <a href="{$smarty.const.ACCOUNTS_PKG_URL}view_account.php?content_id={$gContent->mContentId}">{tr}View the statement{/tr}</a></p>
		{/if}

		{if $lines}
			<h2>{tr}Preview{/tr}</h2>
			<p>{$lines|@count} {tr}lines in{/tr} {$files|@count} {tr}file(s):{/tr} <strong>{$newCount}</strong> {tr}new{/tr}, {$lines|@count - $newCount} {tr}already held{/tr}.</p>
			{if $isPaypal}
				<p class="help-block">{tr}Every PayPal row that moves its balance is kept as a line of its own ledger. Funding and payout lines are then paired with the bank lines that carried the money (same amount, a few days either side).{/tr}</p>
				{if $itemCounts}<p><small>{tr}New lines by type{/tr}: {foreach $itemCounts as $t => $n}{$n} &times; {$t|escape}{if !$n@last}, {/if}{/foreach}.</small></p>{/if}
				{if $skipped}<p class="text-muted"><small>{tr}Not stored{/tr}: {foreach $skipped as $t => $n}{$n} &times; {$t|escape}{if !$n@last}, {/if}{/foreach}.</small></p>{/if}
				{if $unrecognised}<div class="alert alert-warning">{tr}Rows of a type not known, filed as Other PayPal transaction. Check these in the file:{/tr} {foreach $unrecognised as $t => $n}{$n} &times; {$t|escape}{if !$n@last}, {/if}{/foreach}</div>{/if}
			{/if}
			{foreach $numberChecks as $c}
				{if $c.result eq 'mismatch'}
					<p class="alert alert-danger"><strong>{tr}Wrong account?{/tr}</strong> {$c.file|escape} {tr}is for account{/tr} {$c.found.number|escape}{if $c.sortcode} ({tr}sort code{/tr} {$c.sortcode|escape}){/if}, {tr}but this account is{/tr} {$bankNumber|escape}{if $bankSortText} ({tr}sort code{/tr} {$bankSortText|escape}){/if}. {tr}It will not be imported here.{/tr}</p>
				{elseif $c.result eq 'ok'}
					<p class="text-success"><small>{$c.file|escape}: {tr}account number matches{/tr} ({$c.found.number|escape}).</small></p>
				{elseif $bankNumber}
					<p class="text-muted"><small>{$c.file|escape}: {tr}names no account number, checked by balance only.{/tr}</small></p>
				{/if}
			{/foreach}
			{if $gap}
				<div class="alert alert-warning">
					<p><strong>{tr}This statement does not follow on from the account.{/tr}</strong> {tr}Just before{/tr} {$continuity.date|escape} {tr}the statement implies a balance of{/tr} {$continuity.statement|escape}, {tr}but this account holds{/tr} {$continuity.account|escape}. {tr}Check it is the right account and that no earlier statement is missing.{/tr}</p>
				</div>
			{elseif $continuity}
				<p class="text-success"><small>{tr}The statement follows on from the account's balance{/tr} ({$continuity.account|escape} {tr}before{/tr} {$continuity.date|escape}).</small></p>
			{/if}
			{if $problems}
				<div class="alert alert-warning">
					<p>{tr}The printed balances do not reconcile with the lines in these places:{/tr}</p>
					<ul>{foreach $problems as $p}<li>{$p|escape}</li>{/foreach}</ul>
				</div>
			{else}
				<p class="alert alert-success">{tr}Printed balances reconcile with the lines.{/tr}</p>
			{/if}
			{if $matchView}
				<h3>{tr}Matched to transactions you marked paid{/tr}</h3>
				<p class="help-block">{tr}Same amount, dated close to the day it was paid. Importing adds the statement line and clears the transaction; nothing here changes your balance.{/tr}</p>
				<table class="table table-condensed">
					<thead><tr><th>{tr}Marked paid{/tr}</th><th>{tr}What{/tr}</th><th>{tr}Statement date{/tr}</th><th>{tr}Statement line{/tr}</th><th class="text-right">{tr}Amount{/tr}</th></tr></thead>
					<tbody>{foreach $matchView as $m}<tr><td>{$m.paid|escape}</td><td>{$m.what|escape}</td><td>{$m.date|escape}{if $m.days != 0} <small>({if $m.days > 0}+{/if}{$m.days} {tr}days{/tr})</small>{/if}</td><td>{$m.desc|escape}</td><td class="text-right">{$m.amount|escape}</td></tr>{/foreach}</tbody>
				</table>
			{/if}
			{if $stillUnmatched > 0}<p class="alert alert-info">{$stillUnmatched} {tr}transaction(s) marked paid are not on this statement yet and stay on the account's Unreconciled tab.{/tr}</p>{/if}
			{if $noteCheck}
				<h3>{tr}Balances you noted, against the statement{/tr}</h3>
				<table class="table table-condensed">
					<thead><tr><th>{tr}Day{/tr}</th><th class="text-right">{tr}Noted{/tr}</th><th class="text-right">{tr}Statement{/tr}</th><th></th></tr></thead>
					<tbody>{foreach $noteCheck as $c}<tr><td>{$c.date|escape}</td><td class="text-right">{$c.noted|escape}</td><td class="text-right">{$c.printed|escape}</td><td>{if $c.diff == 0}<span class="text-success">{tr}agrees{/tr}</span>{else}<span class="text-warning">{tr}differs by{/tr} {$c.diff|escape}</span>{/if}</td></tr>{/foreach}</tbody>
				</table>
			{/if}
			{if $otherTypes}
				<p class="alert alert-info">{tr}Types with no item of their own, filed as Other bank transaction:{/tr} {foreach $otherTypes as $t}<code>{$t|escape}</code> {/foreach}</p>
			{/if}
			<table class="table table-condensed table-striped">
				<thead><tr><th>{tr}Date{/tr}</th><th>{tr}Type{/tr}</th><th>{tr}Description{/tr}</th><th class="text-right">{tr}Amount{/tr}</th><th>{tr}Status{/tr}</th></tr></thead>
				<tbody>
					{foreach $lines as $l}
						<tr{if !$l.new} class="text-muted"{/if}>
							<td>{$l.date|escape}</td><td>{$l.type|escape}</td><td>{$l.desc|escape}</td>
							<td class="text-right">{$l.amount|escape}</td>
							<td>{if $l.new}{tr}new{/tr}{if isset($matchedLine[$l.key])} <small>{tr}clears{/tr}: {$matchedLine[$l.key]|escape}</small>{/if}{else}{tr}held{/tr}{/if}</td>
						</tr>
					{/foreach}
				</tbody>
			</table>
			{form}
				<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
				{foreach $pdfs as $name}<input type="hidden" name="carry_pdf[]" value="{$name|escape}" />{/foreach}
				{foreach $files as $name => $text}
					<input type="hidden" name="carry_name[]" value="{$name|escape}" />
					<textarea class="hidden" name="carry_csv[]">{$text|escape}</textarea>
				{/foreach}
				{if $offerDetails && !$numberBlocked}
					<div class="form-group">
						<label><input type="checkbox" name="save_details" value="1" /> {tr}Record sort code{/tr} {$offerDetails.sortcode_text|escape|default:'?'} {tr}and account number{/tr} {$offerDetails.number|escape} {tr}on this account{/tr} ({$gContent->getTitle()|escape}), {tr}so later statements are checked against it. Tick it only if this is the right account.{/tr}</label>
					</div>
				{/if}
				{if $gap && !$numberBlocked}
					<div class="form-group">
						<label><input type="checkbox" name="confirm_gap" value="1" /> {tr}Import anyway: I have checked it is the right account.{/tr}</label>
					</div>
				{/if}
				<div class="form-group submit">
					{if $numberBlocked}<p class="text-danger">{tr}Import is blocked: a statement names a different account.{/tr}</p>
					{elseif $newCount}<input type="submit" class="btn btn-primary" name="do_import" value="{tr}Import{/tr} {$newCount} {tr}new lines{/tr}" />
					{else}<p>{tr}Nothing new to import.{/tr}</p>{/if}
					<a class="btn btn-default" href="{$smarty.const.ACCOUNTS_PKG_URL}import_statement.php?content_id={$gContent->mContentId}">{tr}Start again{/tr}</a>
				</div>
			{/form}
		{else}
			{form enctype="multipart/form-data"}
				<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
				<div class="form-group">
					{formlabel label="Statement files" for="csv"}
					{forminput}
						<input type="file" class="form-control" name="csv[]" id="csv" multiple="multiple" accept=".csv,.pdf" />
						{formhelp note="Statement CSV downloads (business account), statement PDFs (personal account) or a PayPal activity CSV (PayPal account). Several at once is fine, and re-importing a statement adds nothing. You see a preview before anything is stored."}
					{/forminput}
				</div>
				<div class="form-group submit">
					<input type="submit" class="btn btn-primary" name="preview" value="{tr}Preview{/tr}" />
				</div>
			{/form}
		{/if}
		{if $archived}
			<h3>{tr}Imported statement files{/tr}</h3>
			<table class="table table-condensed">
				<thead><tr><th>{tr}File{/tr}</th><th>{tr}Imported{/tr}</th><th>{tr}Size{/tr}</th></tr></thead>
				<tbody>
					{foreach $archived as $f}<tr><td>{$f.name|escape}</td><td>{$f.mtime|bit_short_datetime}</td><td>{$f.size|@number_format} {tr}bytes{/tr}</td></tr>{/foreach}
				</tbody>
			</table>
		{/if}
	</div>
</div>
{/strip}
