<?php

namespace App\Services;

use ArPHP\I18N\Arabic;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * The two printed forms of the daily report, drawn from the same frozen version that was approved.
 * Both come from one source, so the summary can never show other figures than the detailed form.
 */
class DailyReportPdf
{
    private Arabic $arabic;

    public function __construct(private DailyReport $reports, private DailyApprovals $approvals)
    {
        $this->arabic = new Arabic;
    }

    public function download(Request $request): Response
    {
        $data = $request->validate($this->reports->scope() + ['form' => 'required|in:detailed,summary', 'version_id' => 'nullable|uuid']);
        [$facility, $date] = [$data['facility_id'], $data['date']];
        $this->reports->authorizeReading($request, $facility);
        if (isset($data['version_id'])) {
            abort_unless(DB::table('daily_report_versions')->where('id', $data['version_id'])->where('facility_id', $facility)->where('business_date', $date)->exists(), 404);
            $report = $this->approvals->versionData($request, $data['version_id']);
            $version = $report['version'];
        } else {
            $report = $this->approvals->present($request, $facility, $date);
            $version = ['id' => $report['approval']['version_id'], 'status' => $report['approval']['state']] + $report['approval'];
        }
        // Snapshots hold objects; one plain shape keeps the views simple.
        $report = json_decode(json_encode($report, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $output = $this->render($data['form'], $report, $version, (string) DB::table('facilities')->where('id', $facility)->value('name_ar'));
        Governance::audit($request, 'export', 'daily-reports', $version['id'] ?? $facility, null, ['form' => $data['form'], 'date' => $date, 'status' => $version['status'], 'sha256' => hash('sha256', $output)]);

        return response($output, 200, [
            'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'attachment; filename="daily-report-'.$date.'-'.$data['form'].'.pdf"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $version
     */
    public function render(string $form, array $report, array $version, string $facility): string
    {
        $values = $report['sheet']['values'] ?? [];
        $html = view('reports.daily-'.$form, [
            'report' => $report, 'version' => $version, 'facility' => $facility,
            'date' => str_replace('-', '/', $report['date']),
            'state' => ['approved' => '', 'in_review' => 'قيد الاعتماد، وليس تقريرًا نهائيًا', 'returned' => 'نسخة أُرجعت للتعديل، غير سارية', 'superseded' => 'نسخة قديمة حلت محلها نسخة أحدث'][$version['status']] ?? 'مسودة غير معتمدة',
            'ar' => $this->text(...), 'n' => self::number(...),
            'value' => fn (string $metric): string => self::typed($values[$metric] ?? null),
            'local' => fn (?string $time): string => $time === null ? '' : CarbonImmutable::parse($time, 'UTC')->setTimezone(TankMovement::TIMEZONE)->format('Y/m/d H:i'),
            'logo' => 'data:image/png;base64,'.base64_encode((string) file_get_contents(resource_path('images/refinery-logo.png'))),
        ])->render();
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    /** The renderer draws left to right without joining letters, so each line is shaped and ordered here. */
    private function text(?string $text, int $width = 200): HtmlString
    {
        $lines = [];
        // The shaping library doubles the alef of "لًا", so the mark on that ligature is left out.
        $text = str_replace(['لًا', 'لاً'], 'لا', (string) $text);
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', $paragraph) ?: [] as $word) {
                if ($line !== '' && mb_strlen($line.' '.$word) > $width) {
                    $lines[] = $line;
                    $line = '';
                }
                $line = ltrim($line.' '.$word);
            }
            $lines[] = $line;
        }

        return new HtmlString(implode('<br>', array_map(fn (string $line): string => e(preg_match('/\p{Arabic}/u', $line) ? $this->arabic->utf8Glyphs($line, 1000, false, true) : $line), $lines)));
    }

    /** Exact decimal text with thousands separators; unknown is a dash, never zero. */
    private static function number(string|int|null $value): string
    {
        if ($value === null) {
            return '—';
        }
        [$whole, $fraction] = explode('.', (string) $value) + [1 => ''];
        $fraction = rtrim($fraction, '0');

        return preg_replace('/\B(?=(\d{3})+$)/', ',', $whole).($fraction === '' ? '' : '.'.$fraction);
    }

    /** @param array{quantity: ?string, flag: ?string}|null $value */
    private static function typed(?array $value): string
    {
        return ($value['flag'] ?? null) === 'shutdown' ? 'S/D' : self::number($value['quantity'] ?? null).(($value['flag'] ?? null) === 'at_least' ? ' +' : '');
    }
}
