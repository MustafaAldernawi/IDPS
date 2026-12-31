<?php

namespace Database\Seeders;

use App\Jobs\ReforecastEvent;
use App\Models\User;
use App\Services\Governance;
use App\Services\TankLedger;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demonstration data for a separate database, never the working one.
 *
 * Every record goes through the same API as a person's entry, by separate entering and approving
 * accounts, while the clock moves from the first month to now. Rates and yields come from the
 * refinery's own reports; the values marked ASSUMED are not in any report and need its engineers.
 */
class DemoOperationsSeeder extends Seeder
{
    private const TAG = 'بيانات تجريبية';

    private const WHY = 'إعداد قاعدة التجربة ببيانات تجريبية';

    /** Two topping units, 100% = 15,000 t/day (2026 targets) = 2 × 386 m³/h (daily form TEC/TEM/053). */
    private const FULL_FEED = 15000;

    /** Actual weight yields, January to August 2025 technical meeting. */
    private const YIELDS = ['LPG' => .0087, 'UNPROCESSED_NAPHTHA' => .1403, 'GASOLINE' => .1036, 'KEROSENE' => .1529, 'DIESEL' => .2503, 'HEAVY_FUEL_OIL' => .2886];

    /** Production targets for the year 2026 in tonnes. */
    private const YEAR_TARGETS = ['LPG' => 64058, 'UNPROCESSED_NAPHTHA' => 795517, 'GASOLINE' => 558997, 'KEROSENE' => 821250, 'DIESEL' => 1404338, 'HEAVY_FUEL_OIL' => 1587750];

    /** Asphalt unit: 20 of 25 m³/h on the daily form; yields of 2025. Topped crude density 0.95 is ASSUMED. */
    private const ASPHALT_FEED = 456;

    /** Yearly feed target of the Zawiya asphalt unit in tonnes, and its planned stops by calendar month. */
    private const ASPHALT_TARGET = 182400;

    private const ASPHALT_STOPS = [6 => [15, 'نزع الكربون من أنابيب الفرن الرئيسي'], 11 => [30, 'الصيانة الشاملة للبرج الرئيسي والفرن الرئيسي']];

    /** Code => name, content, capacity in tonnes. Numbers follow the daily form; every capacity is ASSUMED. */
    private const TANKS = [
        'CR_1' => ['خزان الشرارة 1', 'SHARARA', 70000], 'CR_2' => ['خزان الشرارة 2', 'SHARARA', 70000],
        'CR_3' => ['خزان الحمادة', 'HAMADA', 30000], 'CR_4' => ['خزان مسلة والسرير', 'MESLA_SARIR', 40000],
        'TK_142' => ['خزان الخام المقطوف 142', 'TOPPED_CRUDE', 10000], 'TK_147' => ['خزان الأسفلت 147', 'ASPHALT', 7000],
        'TK_4_3' => ['خزان الديزل 4-3', 'DIESEL', 40000], 'TK_4_4' => ['خزان الديزل 4-4', 'DIESEL', 40000],
        'TK_3_6' => ['خزان الكيروسين 3-6', 'KEROSENE', 45000],
        'TK_2_2' => ['خزان زيت الوقود 2-2', 'HEAVY_FUEL_OIL', 45000], 'TK_2_3' => ['خزان زيت الوقود 2-3', 'HEAVY_FUEL_OIL', 45000],
        'NAPHTHA' => ['خزان النافثا غير المعالجة', 'UNPROCESSED_NAPHTHA', 45000], 'LPG' => ['خزانات غاز النفط المسال', 'LPG', 4000],
        'REFORMATE' => ['خزان البنزين المحسن', 'REFORMATE', 15000], 'LIGHT_NAPHTHA' => ['خزان النافثا الخفيفة', 'LIGHT_NAPHTHA', 4000],
        'MTBE' => ['خزان محسن البنزين MTBE', 'MTBE', 14000], 'GASOLINE_95' => ['خزان بنزين السيارات 95', 'GASOLINE_95', 20000],
    ];

    /** Product => parameter, name, unit, minimum, maximum, usual result, spread. Limits are ASSUMED; results follow the daily form. */
    private const SPECS = [
        'LPG' => [['C5_PLUS', 'نسبة C5 وما فوق', 'percent', null, '2', .4, .3]],
        'UNPROCESSED_NAPHTHA' => [['DENSITY_15', 'الكثافة عند 15 م°', 'kg_m3', '650', '750', 712, 8]],
        'KEROSENE' => [['FLASH_POINT', 'نقطة الوميض', 'degC', '38', null, 44, 1.8]],
        'DIESEL' => [['FLASH_POINT', 'نقطة الوميض', 'degC', '60', null, 76, 4], ['RECOVERY_350', 'المسترجع عند 350 م°', 'percent', '85', null, 87.2, 1.2]],
        'HEAVY_FUEL_OIL' => [['VISCOSITY_82_2', 'اللزوجة عند 82.2 م°', 'cSt', null, '20', 15.2, .9]],
        'GASOLINE_95' => [['RON', 'الرقم الأوكتاني', 'octane', '95', null, 95.5, .3]],
        'ASPHALT' => [['PENETRATION', 'درجة الاختراق', 'dmm', '60', '70', 65, 2.5]],
    ];

    /** Code => unit, monthly target, monthly actual: January to August 2025, divided by eight. */
    private const CHEMICALS = [
        'TRISODIUM_PHOSPHATE' => ['kg', 250, 354], 'NALCO_ELIMINOX' => ['L', 183, 212], 'BELGARD_EV2050' => ['kg', 534, 298],
        'RO_ANTISCALANT' => ['kg', 625, 218], 'GREEN_DYE' => ['kg', 200, 580], 'ANTISTATIC' => ['L', 80, 40],
    ];

    private const DAY = 'Y-m-d';

    /** How far back approved months go, and how many finished months also have tank movements. */
    public int $months = 6;

    public int $detailedMonths = 2;

    private CarbonImmutable $end;

    private string $facility;

    /** @var array<string, string> role code => bearer token */
    private array $tokens = [];

    /** @var array<string, array<string, string>> catalog => code => id */
    private array $ids = [];

    /** @var list<array{int, int, Closure}> */
    private array $timeline = [];

    /** @var array<string, array<string, float>> local day => unit => crude feed */
    private array $feed = [];

    /** @var array<string, list<array{int, int}>> berth => occupied periods */
    private array $berths = ['BERTH_1' => [], 'BERTH_2' => [], 'BERTH_3' => []];

    private int $voyages = 0;

    public function run(): void
    {
        $database = DB::connection()->getDatabaseName();
        if (app()->environment('local') ? ! str_starts_with($database, 'idps_demo') : ! app()->environment('testing')) {
            throw new RuntimeException('Demonstration data needs its own local database named idps_demo.');
        }
        if (DB::table('users')->exists() || DB::table('audit_logs')->exists()) {
            throw new RuntimeException('This database already has records. Recreate the demo database instead of seeding it again.');
        }
        mt_srand(2026);
        $this->end = CarbonImmutable::now('UTC');
        $current = CarbonImmutable::parse($this->end->setTimezone('Africa/Tripoli')->format('Y-m').'-01', 'UTC');
        $first = $current->subMonths($this->months);
        try {
            CarbonImmutable::setTestNow($first->subDays(12)->setTime(7, 0));
            Carbon::setTestNow($first->subDays(12)->setTime(7, 0));
            $this->setUp();
            $this->definitions($first);
            for ($month = $first; $month <= $current; $month = $month->addMonth()) {
                $this->feedOf($month);
            }
            for ($month = $first; $month <= $current; $month = $month->addMonth()) {
                $this->planned($month);
                $this->monthly($month, $month == $current);
                if ($month >= $current->subMonths($this->detailedMonths)) {
                    $this->movements($month, $month == $current);
                }
            }
            $this->opening($current->subMonths($this->detailedMonths));
            $this->dailyForm();
            $this->play();
            $this->clock($this->end);
            $this->openWork();
            foreach (DB::table('operations_outbox')->where('event_type', 'like', 'event.%')->orderBy('created_at')->pluck('id') as $entry) {
                ReforecastEvent::dispatchSync($entry);
            }
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
            DB::table('api_tokens')->whereIn('token_hash', array_map(fn (string $token) => hash('sha256', $token), array_values($this->tokens)))->delete();
        }
    }

    // ---- accounts and reference data ----

    private function setUp(): void
    {
        (new DatabaseSeeder)->run();
        $password = app()->environment('testing') ? 'Demo-password-1!' : 'Demo-'.bin2hex(random_bytes(6));
        $accounts = [];
        $this->facility = DB::table('facilities')->where('code', 'ZAWIYA')->value('id');
        foreach (DB::table('roles')->get() as $role) {
            $accounts[$role->code] = $this->account($role->code, $role->name_ar, $role->id, $password);
        }
        $departments = [];
        foreach (['إدارة المنتجات والخام' => null, 'منسقية مراقبة الحركة' => 'إدارة المنتجات والخام', 'منسقية مراقبة العمليات البحرية' => 'إدارة المنتجات والخام', 'منسقية تخطيط ومتابعة الإنتاج' => 'إدارة المنتجات والخام', 'إدارة الإنتاج' => null, 'إدارة التشغيل' => null, 'منسقية التشغيل' => 'إدارة التشغيل', 'هندسة العمليات' => null, 'المختبر' => null] as $name => $parent) {
            $departments[$name] = $this->send('SYSTEM_ADMIN', 'departments', ['name_ar' => $name, 'parent_id' => $departments[$parent] ?? null, 'reason' => self::WHY])['id'];
        }
        foreach ([
            'MOVEMENT_CONTROLLER' => ['مراقب حركة الخام والمنتجات', 'منسقية مراقبة الحركة', ['movement.read', 'movement.write', 'distribution.read', 'marine.read', 'production.read']],
            'MOVEMENT_APPROVER' => ['معتمد حركة الخام والمنتجات', 'إدارة الإنتاج', ['movement.read', 'movement.approve', 'distribution.read', 'production.read', 'engineering.read']],
            'MARINE_CONTROLLER' => ['مراقب العمليات البحرية', 'منسقية مراقبة العمليات البحرية', ['marine.read', 'marine.write', 'distribution.read']],
            'OPERATIONS_CONTROLLER' => ['مشغّل توزيع الخام والمرافق', 'إدارة التشغيل', ['movement.read', 'movement.write', 'production.read', 'production.write', 'events.read', 'events.write', 'engineering.read']],
            'DISTRIBUTION_CONTROLLER' => ['منسق توزيع المنتجات', 'منسقية التشغيل', ['distribution.read', 'distribution.write', 'movement.read', 'quality.read', 'marine.read']],
            'DISTRIBUTION_APPROVER' => ['معتمد التوزيع والتصدير', 'منسقية التشغيل', ['distribution.read', 'distribution.approve', 'movement.read', 'quality.read', 'marine.read']],
        ] as $code => [$name, $department, $permissions]) {
            $role = $this->send('SYSTEM_ADMIN', 'roles', ['name_ar' => $name, 'department_id' => $departments[$department], 'permissions' => ['catalogs.read', ...$permissions], 'reason' => self::WHY])['id'];
            $accounts[$code] = $this->account($code, $name, $role, $password);
        }
        $view = ['movement.read', 'distribution.read', 'marine.read'];
        foreach (['PLANNING_ENGINEER' => 'منسقية تخطيط ومتابعة الإنتاج', 'OPERATIONS_MANAGER' => 'إدارة التشغيل', 'MANAGEMENT_VIEWER' => null] as $code => $department) {
            $role = DB::table('roles')->where('code', $code)->first();
            $permissions = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('rp.role_id', $role->id)->pluck('p.code')->all();
            $this->send('SYSTEM_ADMIN', 'roles/'.$role->id, ['name_ar' => $role->name_ar, 'department_id' => $departments[$department] ?? null, 'permissions' => [...$permissions, ...$view], 'active' => true, 'version' => $role->version, 'reason' => self::WHY], 'PUT');
        }
        if (! app()->environment('testing')) {
            $path = base_path('../../.local/demo-accounts.json');
            file_put_contents($path, json_encode(['password_for_all' => $password, 'accounts' => $accounts], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            chmod($path, 0600);
        }

        foreach ([['m3', 'volume', 'م³'], ['degC', 'quality', '°م'], ['cSt', 'quality', 'cSt'], ['octane', 'quality', 'RON'], ['kg_m3', 'quality', 'كجم/م³'], ['dmm', 'quality', '0.1 مم'], ['ppm', 'quality', 'ppm']] as [$code, $dimension, $symbol]) {
            $this->catalog('measurement-units', ['code' => $code, 'dimension' => $dimension, 'display_symbol' => $symbol]);
        }
        foreach (['CDU_1' => 'وحدة التقطير الأولى (القديمة)', 'CDU_2' => 'وحدة التقطير الثانية (الجديدة)', 'REFORMING' => 'وحدات معالجة وتحسين النافثا'] as $code => $name) {
            $this->catalog('units', ['code' => $code, 'name_ar' => $name, 'facility_id' => $this->facility]);
        }
        foreach ([['REFORMATE', 'بنزين محسن', 'intermediate_stream'], ['LIGHT_NAPHTHA', 'نافثا خفيفة', 'intermediate_stream'], ['MTBE', 'محسن البنزين MTBE', 'blend_additive'], ['GASOLINE_95', 'بنزين سيارات 95', 'final_product']] as [$code, $name, $stage]) {
            $this->catalog('products', ['code' => $code, 'name_ar' => $name, 'stage' => $stage]);
        }
        $this->catalog('crudes', ['code' => 'WAFA', 'name_ar' => 'الوفاء']);
        $this->catalog('crudes', ['code' => 'MESLA_SARIR', 'name_ar' => 'مسلة والسرير']);
        foreach (['units' => 'refinery_units', 'products' => 'product_catalog', 'crudes' => 'crude_catalog', 'berths' => 'berths'] as $catalog => $table) {
            $this->ids[$catalog] = DB::table($table)->pluck('id', 'code')->all();
        }
        foreach (self::TANKS as $code => [$name, $content, $capacity]) {
            $crude = $this->ids['crudes'][$content] ?? null;
            $this->catalog('tanks', ['code' => $code, 'name_ar' => $name, 'facility_id' => $this->facility, 'content_kind' => $crude ? 'crude' : 'product', 'crude_id' => $crude, 'product_id' => $crude ? null : $this->ids['products'][$content], 'capacity' => (string) $capacity, 'unit_code' => 't', 'active' => true]);
        }
        $this->ids['tanks'] = DB::table('tanks')->pluck('id', 'code')->all();
    }

    /** @return array{email: string, name: string} */
    private function account(string $code, string $name, string $role, string $password): array
    {
        $email = strtolower($code).'@demo.idps.local';
        $user = User::create(['name' => $name.' (تجربة)', 'email' => $email, 'password' => $password]);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => $role]);
        $this->tokens[$code] = bin2hex(random_bytes(32));
        DB::table('api_tokens')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'token_hash' => hash('sha256', $this->tokens[$code]), 'expires_at' => $this->end->addDay(), 'created_at' => now()]);
        $request = Request::create('/internal/demo-seed');
        $request->setUserResolver(fn () => $user);
        Governance::audit($request, 'created', 'users', $user->id, null, ['name' => $user->name, 'email' => $email], self::WHY);

        return ['email' => $email, 'name' => $name];
    }

    /** @param array<string, mixed> $data */
    private function catalog(string $catalog, array $data): void
    {
        $this->send('SYSTEM_ADMIN', 'catalogs/'.$catalog, $data);
    }

    private function definitions(CarbonImmutable $first): void
    {
        $from = ['facility_id' => $this->facility, 'effective_from' => $first->subDays(12)->format(self::DAY), 'source_reference' => self::TAG.' — حد مفترض يراجعه المختبر وهندسة العمليات'];
        foreach (self::SPECS as $product => $specs) {
            foreach ($specs as [$parameter, $name, $unit, $min, $max]) {
                $id = $this->send('LAB_ENGINEER', 'references/quality-specifications', $from + ['product_id' => $this->ids['products'][$product], 'parameter_code' => $parameter, 'name_ar' => $name, 'unit_code' => $unit, 'spec_min' => $min, 'spec_max' => $max])['id'];
                $this->send('PROCESS_ENGINEER', 'references/quality-specifications/'.$id.'/approve', ['reason' => self::WHY]);
            }
        }
        $factor = fn (string $carrier, string $unit, string $value, string $basis) => ['carrier_code' => $carrier, 'input_unit_code' => $unit, 'gj_per_unit' => $value, 'basis' => $basis, 'source_reference' => self::TAG.' — معامل عام مفترض'];
        foreach ([
            ['code' => 'PRODUCTION_TARGET_ACHIEVEMENT', 'title' => 'تحقيق مستهدف الإنتاج', 'formula_code' => 'production_achievement_pct', 'product_ids' => array_values(array_intersect_key($this->ids['products'], self::YIELDS))],
            ['code' => 'SPECIFIC_ENERGY_CONSUMPTION', 'title' => 'استهلاك الطاقة لكل طن خام', 'formula_code' => 'specific_energy_gj_per_t', 'energy_factors' => [$factor('FUEL_GAS', 't', '47.5', 'LHV'), $factor('HEAVY_FUEL_OIL', 't', '40.2', 'LHV'), $factor('LPG', 't', '46.1', 'LHV'), $factor('ELECTRICITY', 'kWh', '0.0036', 'site_electricity')]],
            ['code' => 'REFINERY_LOSS_RATE', 'title' => 'نسبة الفاقد', 'formula_code' => 'unaccounted_loss_pct', 'loss_category_code' => 'TOTAL_LOSS'],
        ] as $definition) {
            $id = $this->send('PROCESS_ENGINEER', 'engineering/kpi-definitions', $from + $definition + ['reason' => self::WHY])['id'];
            $this->send('OPERATIONS_MANAGER', 'engineering/kpi-definitions/'.$id.'/approve', ['reason' => self::WHY]);
        }
    }

    // ---- plans and monthly records ----

    /** Daily crude feed of each unit: 88–97% load, with one power-cut trip of the new unit in the last finished month. */
    private function feedOf(CarbonImmutable $month): void
    {
        $load = $this->near(.93, .04);
        $trip = $this->tripDay();
        for ($day = $month; $day < $month->addMonth(); $day = $day->addDay()) {
            foreach (['CDU_1', 'CDU_2'] as $unit) {
                $share = $unit !== 'CDU_2' ? 1 : match ($day->format(self::DAY)) {
                    $trip->format(self::DAY) => .35, $trip->addDay()->format(self::DAY) => .15, default => 1,
                };
                $this->feed[$day->format(self::DAY)][$unit] = round(self::FULL_FEED / 2 * min(1, $load * $this->near(1, .015)) * $share, 1);
            }
        }
    }

    private function tripDay(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->end->setTimezone('Africa/Tripoli')->format('Y-m').'-12', 'UTC')->subMonth();
    }

    private function planned(CarbonImmutable $month): void
    {
        $this->at($month->subDays(6)->setTime(8, 0), function () use ($month): void {
            $days = $month->daysInMonth;
            $base = ['facility_id' => $this->facility, 'period_month' => $month->format('Y-m'), 'unit_code' => 't', 'source_reference' => self::TAG.' — مستهدفات 2026 موزعة على الأيام'];
            $targets = array_map(fn (string $product, int $year) => ['product_id' => $this->ids['products'][$product], 'quantity' => $this->number($year / 365 * $days), 'unit_code' => 't'], array_keys(self::YEAR_TARGETS), self::YEAR_TARGETS);
            $this->approved('plans', $base + ['title' => 'خطة إنتاج '.$month->format('Y-m'), 'targets' => $targets], 'PLANNING_ENGINEER', 'OPERATIONS_MANAGER');
            foreach (['CDU_1' => self::FULL_FEED / 2 * $days, 'CDU_2' => self::FULL_FEED / 2 * $days, 'ASPHALT_ZAWIYA' => self::ASPHALT_TARGET / 365 * $days] as $unit => $quantity) {
                $this->approved('unit-feed-targets', $base + ['unit_id' => $this->ids['units'][$unit], 'quantity' => $this->number($quantity)], 'PLANNING_ENGINEER', 'OPERATIONS_MANAGER');
            }
            foreach (self::CHEMICALS as $code => [$unit, $target]) {
                $id = $this->send('PLANNING_ENGINEER', 'chemical-targets', array_replace($base, ['unit_code' => $unit]) + ['chemical_code' => $code, 'quantity' => $this->number($target), 'available_at' => $this->iso(now())])['id'];
                $this->send('OPERATIONS_MANAGER', 'chemical-targets/'.$id.'/approve', ['reason' => self::WHY]);
            }
        });
    }

    private function monthly(CarbonImmutable $month, bool $current): void
    {
        $period = $month->format('Y-m');
        $days = $month->daysInMonth;
        $minor = $current ? 'MESLA_SARIR' : 'HAMADA';
        $daily = [];
        for ($day = $month; $day < $month->addMonth(); $day = $day->addDay()) {
            foreach (array_keys(self::YIELDS) as $product) {
                $daily[$product][$day->format(self::DAY)] = $this->produced($product, $day);
            }
        }
        foreach ($current ? range(1, $days) : [] as $number) {
            $day = $month->addDays($number - 1);
            $this->at($day->addDay()->setTime(6, 0), function () use ($daily, $day, $period): void {
                foreach ($daily as $product => $quantities) {
                    $this->measured('production-records', $period, ['product_id' => $this->ids['products'][$product], 'business_date' => $day->format(self::DAY), 'quantity' => $this->number($quantities[$day->format(self::DAY)])], 'التقرير اليومي للإنتاج');
                }
            });
        }
        [$stopped, $reason] = self::ASPHALT_STOPS[$month->month] ?? [0, null];
        $asphaltDays = $days - $stopped;
        $feed = fn (string $unit): float => array_sum(array_column($this->between($month, $month->addMonth()), $unit));
        $total = $feed('CDU_1') + $feed('CDU_2');

        // The month is closed on its last evening, so the next month can be forecast from it.
        $this->at($month->addMonth()->subDay()->setTime(20, 0), function () use ($daily, $period, $total, $minor): void {
            $report = 'التقرير الشهري '.$period;
            foreach ($daily as $product => $quantities) {
                $sum = array_reduce($quantities, fn (string $sum, float $value) => bcadd($sum, $this->number($value), 6), '0');
                $this->measured('production-records', $period, ['product_id' => $this->ids['products'][$product], 'quantity' => $sum], $report);
            }
            $share = $this->minorShare($minor);
            foreach (['SHARARA' => 1 - $share, $minor => $share] as $crude => $part) {
                $this->measured('crude-feed-records', $period, ['crude_id' => $this->ids['crudes'][$crude], 'quantity' => $this->number($total * $part)], $report);
            }
            foreach ([['FUEL_GAS', 't', $total * .0275], ['HEAVY_FUEL_OIL', 't', $total * .0087], ['LPG', 't', $total * .0002], ['ELECTRICITY', 'kWh', 3624000]] as [$code, $unit, $quantity]) {
                $this->measured('energy-records', $period, ['carrier_code' => $code, 'unit_code' => $unit, 'quantity' => $this->number($quantity * $this->near(1, .04))], $report);
            }
            $this->measured('loss-records', $period, ['category_code' => 'TOTAL_LOSS', 'quantity' => $this->number($total * $this->near(.0155, .003))], $report);
            foreach (self::CHEMICALS as $code => [$unit, , $actual]) {
                $this->measured('chemical-records', $period, ['chemical_code' => $code, 'unit_code' => $unit, 'quantity' => $this->number($actual * $this->near(1, .12))], $report);
            }
            // Steam and water targets of 2020 at about 85%; the gas output equals the gas burnt.
            foreach ([['gas', 't', 11500], ['electricity', 'kWh', 5900000], ['steam', 't', 50800], ['distilled_water', 'm3', 37200], ['drinking_water', 'm3', 37200], ['sea_water', 'm3', 3346000]] as [$code, $unit, $quantity]) {
                $this->measured('utility-outputs', $period, ['utility_code' => $code, 'unit_code' => $unit, 'quantity' => $this->number($quantity * $this->near(1, .05))], $report);
            }
        });
        $this->at($month->addMonth()->subDay()->setTime(20, 30), function () use ($month): void {
            if (DB::table('monthly_observations')->where('status', 'approved')->distinct()->count('period_month') < 3) {
                return;
            }
            foreach (array_keys(self::YIELDS) as $product) {
                $this->send('PROCESS_ENGINEER', 'ai/forecasts', ['product_code' => $product, 'period_month' => $month->addMonth()->format('Y-m'), 'as_of' => $this->iso(now()), 'facility_id' => $this->facility]);
            }
        });
        // Operating days are known only once the month has ended.
        $this->at($month->addMonth()->setTime(9, 0), function () use ($period, $feed, $days, $asphaltDays, $reason): void {
            $tripped = $this->tripDay()->format('Y-m') === $period;
            $this->measured('unit-operations', $period, ['unit_id' => $this->ids['units']['CDU_1'], 'operating_days' => (string) $days, 'quantity' => $this->number($feed('CDU_1'))], 'تقرير التشغيل');
            $this->measured('unit-operations', $period, ['unit_id' => $this->ids['units']['CDU_2'], 'operating_days' => (string) ($tripped ? $days - 1.5 : $days), 'stop_reason' => $tripped ? 'انقطاع التيار الكهربائي' : null, 'quantity' => $this->number($feed('CDU_2'))], 'تقرير التشغيل');
            $asphalt = ['unit_id' => $this->ids['units']['ASPHALT_ZAWIYA']];
            $quantity = self::ASPHALT_FEED * $asphaltDays;
            $this->measured('unit-operations', $period, $asphalt + ['product_id' => $this->ids['products']['TOPPED_CRUDE'], 'operating_days' => (string) $asphaltDays, 'stop_reason' => $reason, 'quantity' => $this->number($quantity)], 'تقرير التشغيل');
            foreach ($quantity > 0 ? ['ASPHALT' => .5888, 'VACUUM_GAS_OIL' => .375] : [] as $product => $yield) {
                $this->measured('production-records', $period, $asphalt + ['product_id' => $this->ids['products'][$product], 'quantity' => $this->number($quantity * $yield)], 'تقرير التشغيل');
            }
        });
        if ($this->tripDay()->format('Y-m') === $period) {
            $this->event('CDU_2', 'unplanned', 'trip', $this->tripDay()->setTime(6, 0), 36, 'توقف وحدة التقطير الثانية بسبب انقطاع التيار الكهربائي');
        }
    }

    private function event(string $unit, string $kind, string $type, CarbonImmutable $start, int $hours, string $reason): void
    {
        $state = [];
        $this->at($start->addHour(), function () use (&$state, $unit, $kind, $type, $start, $hours, $reason): void {
            $state = $this->send('OPERATIONS_CONTROLLER', 'events', ['facility_id' => $this->facility, 'unit_id' => $this->ids['units'][$unit], 'kind' => $kind, 'event_type' => $type, 'started_at' => $this->iso($start), 'known_at' => $this->iso(now()), 'expected_end_at' => $this->iso($start->addHours($hours)), 'reason' => $reason, 'source_reference' => self::TAG.' — سجل المناوبة', 'idempotency_key' => 'demo-'.$unit.'-'.$start->format('Ymd')]);
        });
        $this->at($start->addHours($hours + 1), function () use (&$state, $start, $hours): void {
            $state = $this->send('OPERATIONS_CONTROLLER', 'events/'.$state['id'].'/restart', ['revision_no' => $state['revision_no'], 'actual_end_at' => $this->iso($start->addHours($hours)), 'reason' => 'عادت الوحدة إلى التشغيل']);
            $this->send('PROCESS_ENGINEER', 'events/'.$state['id'].'/approve', ['revision_no' => $state['revision_no'], 'reason' => 'مراجعة التوقف']);
        });
    }

    // ---- tank movements, quality, distribution and vessels ----

    private function opening(CarbonImmutable $month): void
    {
        $this->at($month->subHours(6), function (): void {
            foreach (self::TANKS as $code => [, , $capacity]) {
                $this->movement('tank-measurements', $code, $this->number($capacity * $this->near(.32, .03)), [], 'قياس افتتاحي');
            }
        });
    }

    private function movements(CarbonImmutable $month, bool $current): void
    {
        $days = $month->daysInMonth;
        $this->crude($month, $current);
        $slots = [5, 10, 15, 20, 25, $days];
        foreach ($slots as $index => $last) {
            $from = $index === 0 ? $month : $month->addDays($slots[$index - 1]);
            $end = $month->addDays($last - 1);
            $quantity = fn (string $product, CarbonImmutable $since): float => array_sum(array_map(fn (string $day) => $this->produced($product, CarbonImmutable::parse($day, 'UTC')), array_keys($this->between($since, $end->addDay()))));
            $even = $index % 2 === 1;
            $this->product('DIESEL', $even ? 'TK_4_4' : 'TK_4_3', 'CDU_1', $end, $quantity('DIESEL', $from), $even
                ? [[.65, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline'], [.35, 'other_region', 'ميناء مصراتة', 'sea']]
                : [[.5, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline'], [.5, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline']], $index === 2 && ! $current);
            $this->product('HEAVY_FUEL_OIL', $even ? 'TK_2_3' : 'TK_2_2', 'CDU_2', $end, $quantity('HEAVY_FUEL_OIL', $from), $even
                ? [[1, null, 'إيطاليا', 'sea']]
                : [[.55, 'other_region', 'ميناء الخمس', 'sea'], [.45, 'western_region', 'محطة كهرباء الزاوية', 'pipeline']]);
            $this->gasoline($end, $quantity('GASOLINE', $from), $index + 1);
            if (! $even) {
                continue;
            }
            $since = $index === 1 ? $month : $month->addDays($slots[$index - 2]);
            $this->product('UNPROCESSED_NAPHTHA', 'NAPHTHA', 'CDU_1', $end, $quantity('UNPROCESSED_NAPHTHA', $since), [[1, null, 'إيطاليا', 'sea']]);
            $this->product('KEROSENE', 'TK_3_6', 'CDU_2', $end, $quantity('KEROSENE', $since), [[.55, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline'], [.45, 'other_region', $index === 3 ? 'ميناء بنغازي' : 'ميناء مصراتة', 'sea']]);
            $this->product('LPG', 'LPG', 'CDU_1', $end, $quantity('LPG', $since), [[1, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline']]);
            $this->asphalt($end, $since);
        }
        $this->voyage('discharge_material', $month->addDays(7), 26, fn (string $id) => $this->movement('product-receipts', 'MTBE', $this->number($this->near(5900, 150)), ['product_id' => $this->ids['products']['MTBE'], 'source_kind' => 'import', 'supplier_name' => 'مورّد محسن البنزين (تجريبي)', 'transport_mode' => 'sea', 'vessel_call_id' => $id], 'بوليصة شحن'));
        // Barrels per tonne of the crude exported in 2020: Sharara 7.753, Wafa 8.167.
        foreach ([['SHARARA', 13, 78600, 7.753], ['WAFA', 21, 36000, 8.167]] as [$crude, $day, $tonnes, $barrels]) {
            $this->voyage('load_crude', $month->addDays($day), 40, function (string $id) use ($crude, $tonnes, $barrels): void {
                $quantity = round($this->near($tonnes, $tonnes * .03), 1);
                $this->approved('crude-shipments', ['facility_id' => $this->facility, 'origin_kind' => 'depot', 'depot_name' => 'مستودع أكاكوس', 'crude_id' => $this->ids['crudes'][$crude], 'occurred_at' => $this->iso(now()), 'quantity' => $this->number($quantity), 'quantity_bbl' => $this->number(round($quantity * $barrels)), 'owner_name' => $crude === 'WAFA' ? 'شركة مليتة' : 'شركة أكاكوس', 'destination_name' => 'إيطاليا', 'vessel_call_id' => $id, 'source_reference' => self::TAG.' — بوليصة شحن'], 'DISTRIBUTION_CONTROLLER', 'DISTRIBUTION_APPROVER');
            });
        }
        $storm = $month->addDays(17)->setTime(20, 0);
        $this->at($storm->addHours(19), fn () => $this->send('MARINE_CONTROLLER', 'berth-closures', ['berth_id' => $this->ids['berths']['BERTH_1'], 'reason_code' => 'weather', 'started_at' => $this->iso($storm), 'ended_at' => $this->iso($storm->addHours(18)), 'source_reference' => self::TAG.' — سجل العمليات البحرية']));
        foreach ([8, 18, 27] as $day) {
            $this->at($month->addDays($day - 1)->setTime(16, 0), function (): void {
                foreach (array_keys(self::TANKS) as $code) {
                    $this->movement('tank-measurements', $code, $this->number(max(0, (float) $this->balance($code) * $this->near(1, .0015))), [], 'قياس دوري');
                }
            });
        }
    }

    private function crude(CarbonImmutable $month, bool $current): void
    {
        $minor = $current ? 'MESLA_SARIR' : 'HAMADA';
        $minorTank = $current ? 'CR_4' : 'CR_3';
        $share = $this->minorShare($minor);
        if ($current) {
            // Mesla and Sarir come from the eastern fields by sea.
            $this->voyage('discharge_crude', $month->addDays(3), 30, fn (string $id) => $this->crudeIn($minorTank, $minor, 19000, 'ميناء مرسى الحريقة', $id));
        }
        for ($number = 1, $batch = 0; $number <= $month->daysInMonth; $number += 3, $batch++) {
            $start = $month->addDays($number - 1);
            $feed = $this->between($start, min($start->addDays(3), $month->addMonth()));
            $units = ['CDU_1' => array_sum(array_column($feed, 'CDU_1')), 'CDU_2' => array_sum(array_column($feed, 'CDU_2'))];
            $tank = $batch % 2 ? 'CR_2' : 'CR_1';
            $this->at($start->setTime(2, 0), function () use ($units, $share, $tank, $minor, $minorTank, $current): void {
                $this->crudeIn($tank, 'SHARARA', array_sum($units) * (1 - $share), 'مستودع أكاكوس');
                if (! $current) {
                    $this->crudeIn($minorTank, $minor, array_sum($units) * $share, 'حقل الحمادة');
                }
            });
            $this->at($start->setTime(5, 0), function () use ($units, $share, $tank, $minorTank): void {
                foreach ($units as $unit => $quantity) {
                    foreach ([$tank => 1 - $share, $minorTank => $share] as $from => $part) {
                        $this->movement('tank-transfers', $from, $this->number($quantity * $part), ['destination_kind' => 'unit', 'destination_unit_id' => $this->ids['units'][$unit]], 'أمر توزيع الخام', 'OPERATIONS_CONTROLLER');
                    }
                }
            });
        }
    }

    private function crudeIn(string $tank, string $crude, float $quantity, string $source, ?string $vessel = null): void
    {
        $this->movement('crude-receipts', $tank, $this->number($quantity), ['crude_id' => $this->ids['crudes'][$crude], 'source_name' => $source, 'transport_mode' => $vessel ? 'sea' : 'pipeline', 'carrier_name' => $vessel ? 'ناقلة خام' : 'خط الأنابيب', 'carrier_quantity' => $this->number($quantity * $this->near(1.001, .0008)), 'vessel_call_id' => $vessel], 'إيصال استلام خام');
    }

    /**
     * One batch: into the tank, tested, released, then shipped in the given shares.
     *
     * @param  list<array{float, ?string, string, string}>  $shipments  share, region (null = export), destination, transport
     */
    private function product(string $product, string $tank, string $unit, CarbonImmutable $day, float $quantity, array $shipments, bool $failsFirst = false): void
    {
        $this->at($day->setTime(19, 0), fn () => $this->movement('product-receipts', $tank, $this->number($quantity), ['product_id' => $this->ids['products'][$product], 'source_kind' => 'production', 'source_unit_id' => $this->ids['units'][$unit]], 'تحويل من الوحدة'));
        $test = $day->addDay()->setTime(7, 0);
        if ($failsFirst) {
            // One batch fails its first flash point test and is released only after a second sample.
            $this->at($test->subHour(), fn () => $this->sample($product, $tank, null, ['FLASH_POINT' => 56]));
        }
        $this->at($test->addHours($failsFirst ? 4 : 0), fn () => $this->sample($product, $tank));
        $boilers = $product === 'HEAVY_FUEL_OIL' ? .03 : 0;
        $this->dispatch($tank, $test->addHours(5), $quantity * (1 - $boilers), $shipments);
        if ($boilers) {
            $this->at($test->addHours(6), fn () => $this->movement('tank-transfers', $tank, $this->number($quantity * $boilers), ['destination_kind' => 'utility', 'utility_name' => 'الغلايات'], 'أمر صرف وقود', 'OPERATIONS_CONTROLLER'));
        }
    }

    /** @param list<array{float, ?string, string, string}> $shipments */
    private function dispatch(string $tank, CarbonImmutable $release, float $quantity, array $shipments, ?Closure $batch = null): void
    {
        $released = null;
        $this->at($release, function () use (&$released, $tank, $quantity, $batch): void {
            $released = $this->movement('quality-releases', $tank, $this->number($quantity), ['blend_batch_id' => $batch ? $batch() : null], 'طلب اعتماد جودة', 'LAB_ENGINEER', 'PROCESS_ENGINEER');
        });
        $allocated = [];
        foreach ($shipments as $index => [$share, $region, $destination, $transport]) {
            // The part is rounded down so the shares never exceed the release.
            $part = $this->number(floor($quantity * $share * 10) / 10);
            if ($region === null) {
                $this->at($release->addHours(4), function () use (&$allocated, &$released, $tank, $part, $destination, $index): void {
                    $allocated[$index] = $this->movement('export-allocations', $tank, $part, ['release_id' => $released['id'], 'buyer_name' => $destination], 'إفراج للتصدير', 'DISTRIBUTION_CONTROLLER', 'DISTRIBUTION_APPROVER');
                });
            }
            $ship = function (?string $vessel = null) use (&$allocated, $part, &$released, $tank, $region, $destination, $transport, $index): void {
                $this->movement('product-shipments', $tank, $part, ['release_id' => $released['id'], 'allocation_id' => $allocated[$index]['id'] ?? null, 'destination_kind' => $region ? 'local' : 'export', 'region' => $region, 'destination_name' => $destination, 'transport_mode' => $transport, 'vessel_call_id' => $vessel], 'إذن شحن', 'DISTRIBUTION_CONTROLLER', 'DISTRIBUTION_APPROVER');
            };
            $transport === 'sea' ? $this->voyage('load_product', $release->addHours(8), 34, $ship) : $this->at($release->addHours(18 + 20 * $index), $ship);
        }
    }

    /** Reformate and light naphtha are blended with 11% imported MTBE, the 2025 average by weight. */
    private function gasoline(CarbonImmutable $day, float $quantity, int $number): void
    {
        $parts = ['REFORMATE' => round($quantity * .9, 1), 'LIGHT_NAPHTHA' => round($quantity * .1, 1)];
        $parts['MTBE'] = round(array_sum($parts) * .11 / .89, 1);
        $total = array_sum($parts);
        $batch = null;
        $this->at($day->setTime(19, 0), function () use ($parts): void {
            foreach (['REFORMATE' => 'REFORMING', 'LIGHT_NAPHTHA' => 'REFORMING'] as $product => $unit) {
                $this->movement('product-receipts', $product, $this->number($parts[$product]), ['product_id' => $this->ids['products'][$product], 'source_kind' => 'production', 'source_unit_id' => $this->ids['units'][$unit]], 'تحويل من الوحدة');
            }
        });
        $this->at($day->addDay()->setTime(6, 0), function () use (&$batch, $parts, $total, $day, $number): void {
            $local = now()->setTimezone('Africa/Tripoli');
            $components = array_map(fn (string $code, float $value) => ['product_id' => $this->ids['products'][$code], 'tank_id' => $this->ids['tanks'][$code], 'quantity' => $this->number($value), 'unit_code' => 't'], array_keys($parts), $parts);
            $batch = $this->approved('blend-batches', ['facility_id' => $this->facility, 'period_month' => $local->format('Y-m'), 'business_date' => $local->format(self::DAY), 'unit_code' => 't', 'batch_code' => 'GB95-'.$day->format('ym').'-0'.$number, 'product_id' => $this->ids['products']['GASOLINE_95'], 'tank_id' => $this->ids['tanks']['GASOLINE_95'], 'occurred_at' => $this->iso(now()), 'quantity' => $this->number($total), 'components' => $components, 'source_reference' => self::TAG.' — أمر خلط'], 'LAB_ENGINEER', 'PROCESS_ENGINEER');
        });
        $this->at($day->addDay()->setTime(10, 0), function () use (&$batch): void {
            $this->sample('GASOLINE_95', 'GASOLINE_95', $batch['id']);
        });
        $this->dispatch('GASOLINE_95', $day->addDay()->setTime(14, 0), $total, [[.5, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline'], [.5, 'western_region', 'مستودع البريقة بالزاوية', 'pipeline']], function () use (&$batch): string {
            return $batch['id'];
        });
    }

    private function asphalt(CarbonImmutable $end, CarbonImmutable $since): void
    {
        [$stopped] = self::ASPHALT_STOPS[$end->month] ?? [0];
        $running = max(0, $end->day - max($stopped, $since->day - 1));
        if ($running === 0) {
            return;
        }
        $feed = $running * self::ASPHALT_FEED;
        $this->at($end->setTime(4, 0), fn () => $this->movement('product-receipts', 'TK_142', $this->number($feed), ['product_id' => $this->ids['products']['TOPPED_CRUDE'], 'source_kind' => 'production', 'source_unit_id' => $this->ids['units']['CDU_1']], 'تحويل من الوحدة'));
        $this->at($end->setTime(18, 0), fn () => $this->movement('tank-transfers', 'TK_142', $this->number($feed), ['destination_kind' => 'unit', 'destination_unit_id' => $this->ids['units']['ASPHALT_ZAWIYA']], 'أمر تغذية', 'OPERATIONS_CONTROLLER'));
        $this->product('ASPHALT', 'TK_147', 'ASPHALT_ZAWIYA', $end, $feed * .5888, [[1, 'western_region', 'شركات الطرق', 'road']]);
    }

    /** @param array<string, float> $forced */
    private function sample(string $product, string $tank, ?string $batch = null, array $forced = []): void
    {
        $local = now()->setTimezone('Africa/Tripoli');
        foreach (self::SPECS[$product] as [$parameter, , $unit, $min, $max, $usual, $spread]) {
            if ($forced !== [] && ! isset($forced[$parameter])) {
                continue;
            }
            $value = $forced[$parameter] ?? round($this->near($usual, $spread), 2);
            $this->approved('quality-samples', ['facility_id' => $this->facility, 'period_month' => $local->format('Y-m'), 'business_date' => $local->format(self::DAY), 'unit_code' => $unit, 'quantity' => (string) $value, 'product_id' => $this->ids['products'][$product], 'tank_id' => $this->ids['tanks'][$tank], 'blend_batch_id' => $batch, 'parameter_code' => $parameter, 'spec_min' => $min, 'spec_max' => $max, 'spec_version' => '1', 'source_reference' => self::TAG.' — نتيجة مختبر'], 'LAB_ENGINEER', 'PROCESS_ENGINEER');
        }
    }

    /** The vessel waits for a free berth; the movement is recorded when the operation ends. */
    private function voyage(string $purpose, CarbonImmutable $arrival, int $hours, Closure $complete): void
    {
        $order = $purpose === 'load_crude' || $purpose === 'discharge_crude' ? ['BERTH_1', 'BERTH_2', 'BERTH_3'] : ['BERTH_3', 'BERTH_2', 'BERTH_1'];
        for ($berthing = $arrival->addHours(4); ; $berthing = $berthing->addHours(3)) {
            $from = $berthing->getTimestamp();
            $until = $from + ($hours + 6) * 3600;
            $berth = collect($order)->first(fn (string $code) => collect($this->berths[$code])->every(fn (array $taken) => $taken[1] < $from || $taken[0] > $until));
            if ($berth !== null) {
                break;
            }
        }
        $this->berths[$berth][] = [$from, $until];
        $name = 'ناقلة تجريبية '.sprintf('%02d', ++$this->voyages);
        $call = [];
        $this->at($arrival->subDays(3), function () use (&$call, $purpose, $name, $arrival, $berth): void {
            $call = $this->send('MARINE_CONTROLLER', 'vessel-calls', ['facility_id' => $this->facility, 'vessel_name' => $name, 'purpose' => $purpose, 'berth_id' => $this->ids['berths'][$berth], 'expected_at' => $this->iso($arrival), 'source_reference' => self::TAG.' — برنامج السفن']);
        });
        $step = function (string $action, array $extra = []) use (&$call): void {
            $call = $this->send('MARINE_CONTROLLER', 'vessel-calls/'.$call['id'].'/'.$action, ['lock_version' => $call['lock_version'], 'at' => $this->iso(now())] + $extra);
        };
        $this->at($arrival, fn () => $step('arrive'));
        $this->at($berthing, fn () => $step('berth', ['berth_id' => $this->ids['berths'][$berth]]));
        $this->at($berthing->addHours(3), fn () => $step('start'));
        $this->at($berthing->addHours(3 + $hours), function () use (&$call, $complete): void {
            $complete($call['id']);
        });
        $this->at($berthing->addHours(5 + $hours), fn () => $step('depart'));
    }

    /** Laboratory readings copied from the photographed daily form of 23 December 2026. */
    private function dailyForm(): void
    {
        $this->at(CarbonImmutable::parse('2026-12-23 14:00', 'UTC'), function (): void {
            foreach ([['CDU_1', 'KEROSENE', 'FLASH_POINT', 'degC', '44'], ['CDU_2', 'KEROSENE', 'FLASH_POINT', 'degC', '46'], ['CDU_1', 'DIESEL', 'VISCOSITY_37_8', 'cSt', '4.20'], ['CDU_2', 'DIESEL', 'VISCOSITY_37_8', 'cSt', '4'], ['CDU_1', 'HEAVY_FUEL_OIL', 'VISCOSITY_82_2', 'cSt', '16'], ['CDU_2', 'HEAVY_FUEL_OIL', 'VISCOSITY_82_2', 'cSt', '15.80'], ['ASPHALT_ZAWIYA', 'ASPHALT', 'PENETRATION', 'dmm', '67']] as [$unit, $product, $parameter, $measure, $value]) {
                $this->approved('quality-samples', ['facility_id' => $this->facility, 'unit_id' => $this->ids['units'][$unit], 'period_month' => '2026-12', 'business_date' => '2026-12-23', 'unit_code' => $measure, 'quantity' => $value, 'product_id' => $this->ids['products'][$product], 'parameter_code' => $parameter, 'source_reference' => 'نموذج القراءات اليومية TEC/TEM/053 بتاريخ 2026-12-23'], 'LAB_ENGINEER', 'PROCESS_ENGINEER');
            }
        });
    }

    /** A few records wait for a decision, so approval can be tried straight away. */
    private function openWork(): void
    {
        $this->submitted('tank-measurements', $this->move('CR_1', $this->number(max(0, (float) $this->balance('CR_1'))), [], 'قياس دوري'), 'MOVEMENT_CONTROLLER');
        $this->submitted('crude-receipts', $this->move('CR_2', '13250', ['crude_id' => $this->ids['crudes']['SHARARA'], 'source_name' => 'مستودع أكاكوس', 'transport_mode' => 'pipeline', 'carrier_name' => 'خط الأنابيب', 'carrier_quantity' => '13262'], 'إيصال استلام خام'), 'MOVEMENT_CONTROLLER');
        $this->submitted('tank-transfers', $this->move('TK_2_2', '120', ['destination_kind' => 'utility', 'utility_name' => 'الغلايات'], 'أمر صرف وقود'), 'OPERATIONS_CONTROLLER');
        $local = now()->setTimezone('Africa/Tripoli');
        $this->submitted('quality-samples', ['facility_id' => $this->facility, 'period_month' => $local->format('Y-m'), 'business_date' => $local->format(self::DAY), 'unit_code' => 'degC', 'quantity' => '43', 'product_id' => $this->ids['products']['KEROSENE'], 'tank_id' => $this->ids['tanks']['TK_3_6'], 'parameter_code' => 'FLASH_POINT', 'spec_min' => '38', 'source_reference' => self::TAG.' — نتيجة مختبر'], 'LAB_ENGINEER');
    }

    // ---- helpers ----

    private function minorShare(string $crude): float
    {
        return $crude === 'HAMADA' ? .1172 : .04;
    }

    private function produced(string $product, CarbonImmutable $day): float
    {
        // Seeded by product and day, so every caller sees the same quantity.
        $noise = 1 + ((crc32($product.$day->format(self::DAY)) % 2001) - 1000) / 1000 * .02;

        return round(array_sum($this->feed[$day->format(self::DAY)]) * self::YIELDS[$product] * $noise, 1);
    }

    /** @return array<string, array<string, float>> */
    private function between(CarbonImmutable $from, CarbonImmutable $until): array
    {
        return array_filter($this->feed, fn (string $day) => $day >= $from->format(self::DAY) && $day < $until->format(self::DAY), ARRAY_FILTER_USE_KEY);
    }

    private function near(float $value, float $spread): float
    {
        return $value + $spread * (mt_rand(-1000, 1000) / 1000);
    }

    private function number(float|int|string $value): string
    {
        return is_string($value) ? $value : number_format($value, 1, '.', '');
    }

    private function balance(string $tank): ?string
    {
        return TankLedger::balance(DB::table('tanks')->where('id', $this->ids['tanks'][$tank])->first(), now('UTC')->format('Y-m-d H:i:s.u'))['balance'];
    }

    private function iso(\DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function at(CarbonImmutable $time, Closure $action): void
    {
        $this->timeline[] = [$time->getTimestamp(), count($this->timeline), $action];
    }

    private function play(): void
    {
        sort($this->timeline);
        foreach ($this->timeline as [$time, , $action]) {
            if ($time > $this->end->getTimestamp()) {
                break;
            }
            $this->clock(CarbonImmutable::createFromTimestampUTC($time));
            $action();
        }
    }

    private function clock(CarbonImmutable $time): void
    {
        CarbonImmutable::setTestNow($time);
        Carbon::setTestNow($time);
    }

    /** @param array<string, mixed> $data */
    private function measured(string $resource, string $period, array $data, string $source): void
    {
        $this->approved($resource, $data + ['facility_id' => $this->facility, 'period_month' => $period, 'unit_code' => 't', 'source_reference' => self::TAG.' — '.$source], 'PRODUCTION_ENGINEER', 'PROCESS_ENGINEER');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function move(string $tank, string $quantity, array $extra, string $source): array
    {
        return $extra + ['facility_id' => $this->facility, 'tank_id' => $this->ids['tanks'][$tank], 'occurred_at' => $this->iso(now()), 'quantity' => $quantity, 'source_reference' => self::TAG.' — '.$source];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function movement(string $resource, string $tank, string $quantity, array $extra, string $source, string $writer = 'MOVEMENT_CONTROLLER', string $approver = 'MOVEMENT_APPROVER'): array
    {
        return $this->approved($resource, $this->move($tank, $quantity, $extra, $source), $writer, $approver);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function approved(string $resource, array $data, string $writer, string $approver): array
    {
        $row = $this->submitted($resource, $data, $writer);

        return $this->send($approver, $resource.'/'.$row['id'].'/approve', ['reason' => 'مراجعة تجريبية']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function submitted(string $resource, array $data, string $writer): array
    {
        $row = $this->send($writer, $resource, $data + ['available_at' => $this->iso(now())]);
        $this->send($writer, $resource.'/'.$row['id'].'/submit', []);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $role, string $path, array $data, string $method = 'POST'): array
    {
        $request = Request::create('/api/v1/'.$path, $method, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$role], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: json_encode($data, JSON_THROW_ON_ERROR));
        $response = app(Kernel::class)->handle($request);
        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException($role.' '.$path.' at '.now().': '.$response->getStatusCode().' '.Str::limit((string) $response->getContent(), 600).' '.json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
    }
}
