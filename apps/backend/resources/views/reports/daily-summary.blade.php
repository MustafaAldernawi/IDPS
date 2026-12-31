@php
    $products = array_column([...$report['products'], ...$report['asphalt']['products']], null, 'code');
    $produced = fn (string $code) => $n($products[$code]['produced'] ?? null);
    $percent = fn (string $metric) => in_array($value($metric), ['—', 'S/D'], true) ? $value($metric) : '% '.$value($metric);
    $left = ['L. P. G.' => 'LPG', 'L. N.' => 'LIGHT_NAPHTHA', 'H. N.' => 'HEAVY_NAPHTHA', 'Reformate' => 'REFORMATE', 'S. R. N.' => 'UNPROCESSED_NAPHTHA', 'Kerosene' => 'KEROSENE', 'Gas Oil' => 'DIESEL', 'Fuel Oil' => 'HEAVY_FUEL_OIL'];
    $right = [['Zawia Asphalt', $produced('ASPHALT')], ['Zawia V. G. O.', $produced('VACUUM_GAS_OIL')], ['Benghazi Asphalt', $value('benghazi.asphalt')], ['Benghazi V. G. O.', $value('benghazi.vgo')], ['1 Liter Cans', $value('cans.1L')], ['4 Liter Cans', $value('cans.4L')], ['20 Liter Gallon', $value('cans.20L')], ['200 Liter Bbls', $value('cans.200L')]];
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Summary daily report {{ $report['date'] }}</title>@include('reports.daily-style')
<style>body { font-size: 10px; } td, th { padding: 5px 6px; } h1 { font-size: 13px; } table { margin-bottom: 14px; }</style></head><body>
<p style="text-align:center;margin:0"><img src="{{ $logo }}" style="width:18mm" alt=""></p>
<h1><u>Summary Daily Report</u><br>For Azzawiya Oil Refining Company Units</h1>
@if ($state)<p class="state">{{ $ar($state) }}</p>@endif
<table class="plain" style="margin-bottom:4px"><tr><td class="l">To: Planning &amp; Oil Processing, N. O. C</td><td class="r">Date: {{ implode('/', array_reverse(explode('/', $date))) }}</td></tr></table>
<table>
<tr><th rowspan="2" class="l">Process Type</th><th rowspan="2">Through</th><th colspan="2">Quantity</th></tr>
<tr><th>Metric Tonnes</th><th>BBLS</th></tr>
<tr><td class="l">Crude Oil Received (MT)</td><td>PipeLine + Tankers</td><td>{{ $n($report['crude']['received']) }}</td><td>{{ $value('barrels.received') }}</td></tr>
<tr><td rowspan="2" class="l">Crude Oil Processed (MT)</td><td>Daily Processed</td><td>{{ $n($report['crude']['processed']) }}</td><td>{{ $value('barrels.processed') }}</td></tr>
<tr><td>T. P. C. D</td><td>{{ $n($report['year']['processed']['quantity']) }}</td><td>{{ $n($report['year']['processed']['barrels']) }}</td></tr>
<tr><td rowspan="2" class="l">Reduced Crude Oil Processed (MT)</td><td>Asphalt Al Zawia</td><td>{{ $n($report['asphalt']['feed']) }}</td><td></td></tr>
<tr><td>Asphalt Benghazi</td><td>{{ $value('benghazi.feed') }}</td><td></td></tr>
</table>
<table>
<tr><th rowspan="2">Capacity</th><td class="l">Plant 1</td><td>{{ $percent('capacity.CDU_1') }}</td><td class="l">Plant 2</td><td>{{ $percent('capacity.CDU_2') }}</td></tr>
<tr><td class="l">Al Zawia Asphalt</td><td>{{ $percent('capacity.ASPHALT_ZAWIYA') }}</td><td class="l">Benghazi Asphalt</td><td>{{ $percent('capacity.ASPHALT_BENGHAZI') }}</td></tr>
</table>
<table>
<tr><th colspan="4" class="l">Daily Productions (MT)</th></tr>
@foreach (array_keys($left) as $index => $label)
<tr><td class="l" style="width:28%">{{ $label }}</td><td style="width:20%">{{ $produced($left[$label]) }}</td><td class="l" style="width:32%">{{ $right[$index][0] }}</td><td>{{ $right[$index][1] }}</td></tr>
@endforeach
</table>
<table><tr><th style="width:22%;height:90px">Remarks</th><td class="r" style="vertical-align:top">{{ $ar($report['sheet']['remarks'] ?? '', 80) }}</td></tr></table>
@include('reports.daily-footer')
</body></html>
