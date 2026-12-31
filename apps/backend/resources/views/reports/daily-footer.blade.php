<table class="plain approvals"><tr>
@foreach (array_reverse($version['steps']) as $step)
<td>{{ $ar($step['title']) }}<br>
@if ($step['approver_name'])<b>{{ $ar('اعتمده: '.$step['approver_name'], 34) }}</b><br>{{ $local($step['approved_at']) }}@else<br>........................@endif
</td>
@endforeach
</tr></table>
<p class="foot">IDPS @if ($version['id'])&nbsp;|&nbsp; Version {{ $version['revision_no'] }} &nbsp;|&nbsp; {{ $version['id'] }}@endif</p>
