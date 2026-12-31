@php
    $crude = $report['crude'];
    $year = $report['year'];
    $units = ['CDU_1' => 'الوحدة الأولى', 'CDU_2' => 'الوحدة الثانية'];
    $percent = fn (string $metric) => in_array($value($metric), ['—', 'S/D'], true) ? $value($metric) : $value($metric).' %';
    $status = ['departed' => 'غادرت', 'operating' => 'عملية المناولة جارية', 'berthed' => 'على الرصيف', 'arrived' => 'في الانتظار', 'scheduled' => 'متوقعة', 'shipped' => 'شُحنت في'];
    $weather = ['good' => 'جيدة', 'moderate' => 'متوسطة', 'bad' => 'رديئة'][$report['sheet']['weather_code'] ?? ''] ?? '—';
    $port = ['open' => 'مفتوح', 'closed' => 'مغلق'][$report['sheet']['port_code'] ?? ''] ?? '—';
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Daily report {{ $report['date'] }}</title>@include('reports.daily-style')</head><body>
<table class="plain"><tr>
<td style="width:30%"></td>
<td><img src="{{ $logo }}" style="width:15mm" alt=""><h1>{{ $ar('التقرير اليومي لإنتاج المصفاة') }}</h1>{{ $date }} {{ $ar('بتاريخ') }}</td>
<td style="width:30%" class="r">{{ $ar("شركة الزاوية لتكرير النفط ش.م.ل\n".$facility."\nالإدارة العامة للعمليات\nإدارة المنتجات والخام\nمنسقية تخطيط ومتابعة الإنتاج") }}</td>
</tr></table>
@if ($state)<p class="state">{{ $ar($state) }}</p>@endif

<h2>{{ $ar('أولًا: المصفاة') }}</h2>
<table>
<tr><th>{{ $ar('الرصيد بالبراميل') }}</th><th>{{ $ar('الرصيد بالطن المتري') }}</th><th>{{ $ar('أيام التشغيل') }}</th><th>{{ $ar('الطاقة: الوحدة الثانية') }}</th><th>{{ $ar('الطاقة: الوحدة الأولى') }}</th></tr>
<tr><td>{{ $value('barrels.stock') }}</td><td>{{ $n($crude['stock']) }}</td><td>{{ $value('operating_days.REFINERY') }}</td><td>{{ $percent('capacity.CDU_2') }}</td><td>{{ $percent('capacity.CDU_1') }}</td></tr>
</table>
<table>
<tr><th>{{ $ar('بالبراميل') }}</th><th>{{ $ar('بالطن المتري') }}</th><th style="width:40%">{{ $ar('الخام') }}</th></tr>
<tr><td>{{ $value('barrels.processed') }}</td><td>{{ $n($crude['processed']) }}</td><td class="r">{{ $ar('مكرر يومي') }}</td></tr>
<tr><td>{{ $n($year['processed']['barrels']) }}</td><td>{{ $n($year['processed']['quantity']) }}</td><td class="r">{{ $ar('مكرر من بداية السنة') }}</td></tr>
<tr><td>{{ $value('barrels.received') }}</td><td>{{ $n($crude['received']) }}</td><td class="r">{{ $ar('المستلم اليومي') }}</td></tr>
<tr><td>{{ $n($year['received']['barrels']) }}</td><td>{{ $n($year['received']['quantity']) }}</td><td class="r">{{ $ar('المستلم من بداية السنة') }}</td></tr>
<tr><td colspan="2">@forelse (array_reverse($crude['mix']) as $item){{ $item['share_pct'] === null ? '—' : $n($item['share_pct']).'%' }} {{ $ar($item['crude_name']) }}@if (! $loop->last) &nbsp;|&nbsp; @endif @empty — @endforelse</td><td class="r">{{ $ar('نسبة الخام المكرر') }}</td></tr>
</table>

@foreach ([['منتجات التكرير النهائية بالطن المتري', $report['products'], null], ['ثانيًا: أسفلت الزاوية', $report['asphalt']['products'], 'ASPHALT_ZAWIYA']] as [$title, $products, $plant])
<h2>{{ $ar($title) }}</h2>
@if ($plant)
<table><tr><th>{{ $ar('أيام التشغيل') }}</th><th>{{ $ar('مخزون الخام المقطوف بالطن المتري') }}</th><th>{{ $ar('الطاقة الإنتاجية') }}</th></tr>
<tr><td>{{ $value('operating_days.ASPHALT_ZAWIYA') }}</td><td>{{ $n($report['asphalt']['topped_stock']['stock']) }}</td><td>{{ $percent('capacity.ASPHALT_ZAWIYA') }}</td></tr></table>
@endif
<table>
@php
    // Versions approved before the two states were separated hold one combined figure.
    $split = array_key_exists('allocated', $products[0]);
@endphp
<tr><th style="width:12%">{{ $ar('الفراغ بالأيام') }}</th><th style="width:17%">{{ $ar('مفرج عنه ولم يُشحن') }}</th>@if ($split)<th style="width:16%">{{ $ar('الجاهز للتصدير') }}</th>@endif<th style="width:16%">{{ $ar('المخزون الحالي') }}</th><th style="width:16%">{{ $ar('الإنتاج اليومي') }}</th><th>{{ $ar('المنتجات') }}</th></tr>
@foreach ($products as $product)
<tr><td>{{ $value('ullage.'.$product['code']) }}</td>@if ($split)<td>{{ $n($product['allocated']) }}</td>@endif<td>{{ $n($product['ready']) }}</td><td>{{ $n($product['stock']) }}</td><td>{{ $n($product['produced']) }}</td><td class="r">{{ $ar($product['name_ar'] ?? $product['code']) }}</td></tr>
@endforeach
</table>
@endforeach

<h2>{{ $ar('ثالثًا: أسفلت بنغازي') }}</h2>
<table><tr><th>{{ $ar('أيام التشغيل') }}</th><th>{{ $ar('مخزون الخام المقطوف بالطن المتري') }}</th><th>{{ $ar('الطاقة الإنتاجية') }}</th></tr>
<tr><td>{{ $value('operating_days.ASPHALT_BENGHAZI') }}</td><td>{{ $value('benghazi.topped_stock') }}</td><td>{{ $percent('capacity.ASPHALT_BENGHAZI') }}</td></tr></table>
<table>
<tr><th style="width:15%">{{ $ar('الفراغ بالأيام') }}</th><th style="width:19%">{{ $ar('جاهز للتصدير') }}</th><th style="width:19%">{{ $ar('إجمالي المخزون') }}</th><th style="width:19%">{{ $ar('الإنتاج اليومي') }}</th><th>{{ $ar('المنتجات') }}</th></tr>
@foreach ([['أسفلت', 'asphalt', 'BENGHAZI_ASPHALT'], ['ديزل خوائي', 'vgo', 'BENGHAZI_VACUUM_GAS_OIL']] as [$title, $key, $ullage])
<tr><td>{{ $value('ullage.'.$ullage) }}</td><td>{{ $value("benghazi.{$key}_ready") }}</td><td>{{ $value("benghazi.{$key}_stock") }}</td><td>{{ $value("benghazi.$key") }}</td><td class="r">{{ $ar($title) }}</td></tr>
@endforeach
</table>

<h2>{{ $ar('رابعًا: الوقود المستهلك داخليًا بالطن المتري') }}</h2>
<table><tr>@foreach (array_reverse($report['fuel']) as $fuel)<td>{{ $n($fuel['quantity']) }}</td><th>{{ $ar(['HEAVY_FUEL_OIL' => 'زيت وقود ثقيل', 'DIESEL' => 'وقود الديزل'][$fuel['code']]) }}</th>@endforeach</tr></table>

<h2>{{ $ar('حركة الميناء والضخ الخارجي') }}</h2>
<table>
<thead><tr><th style="width:21%">{{ $ar('ملاحظات') }}</th><th style="width:13%">{{ $ar('المنفذ (طن)') }}</th><th style="width:13%">{{ $ar('المعلن (طن)') }}</th><th style="width:18%">{{ $ar('نوع الشحنة') }}</th><th style="width:14%">{{ $ar('الرقم') }}</th><th>{{ $ar('وسيلة التحويل') }}</th></tr></thead>
@forelse ($report['port'] as $row)
<tr><td>{{ $row['business_date'] }} {{ $ar($status[$row['port_status']] ?? $row['port_status']) }}</td><td>{{ $n($row['quantity']) }}</td><td>{{ $n($row['planned_quantity']) }}</td><td>{{ $ar($row['cargo'] ?? '—', 24) }}</td><td>{{ $ar($row['number'] ?? '—', 20) }}</td><td class="r">{{ $ar($row['carrier'], 30) }}</td></tr>
@empty
<tr><td colspan="6">{{ $ar('لا توجد حركة معتمدة لهذا اليوم') }}</td></tr>
@endforelse
</table>
<table class="plain"><tr><td>{{ $ar('حالة الميناء: '.$port) }}</td><td>{{ $ar('حالة الجو: '.$weather) }}</td></tr></table>
@if ($report['sheet']['remarks'] ?? null)<p class="r">{{ $ar("ملاحظات:\n".$report['sheet']['remarks'], 120) }}</p>@endif
@include('reports.daily-footer')
</body></html>
