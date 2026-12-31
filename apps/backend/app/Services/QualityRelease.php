<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A quality approval (quality_releases) states that a quantity in a tank meets every approved
 * specification of its product. Shipments must cite one, so nothing is recorded as distributed before that decision.
 * Callers hold the tank lock (TankMovement::lockTanks), which serializes releases and shipments.
 */
class QualityRelease
{
    public static function remaining(object $release, ?string $exceptShipment = null): string
    {
        $shipped = DB::table('product_shipments')->where('release_id', $release->id)->where('status', 'approved')
            ->when($exceptShipment, fn (Builder $q) => $q->where('id', '!=', $exceptShipment))->sum('quantity') ?: '0';

        return bcsub($release->quantity, (string) $shipped, 6);
    }

    /** What is still ready: neither shipped nor agreed for export. */
    public static function available(object $release, ?string $exceptShipment = null, ?string $exceptAllocation = null): string
    {
        return bcsub(self::remaining($release, $exceptShipment), ExportAllocation::outstanding($release->id, $exceptAllocation), 6);
    }

    /** Every approved specification needs a conforming approved sample of this batch, or of this tank since its last inflow. */
    public static function ensureConforms(object $release): void
    {
        $specs = DB::table('quality_specifications')->where('facility_id', $release->facility_id)->where('product_id', $release->product_id)->where('status', 'approved')
            ->where('effective_from', '<=', $release->business_date)->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $release->business_date))->get();
        abort_if($specs->isEmpty(), 409, 'لا توجد مواصفة جودة معتمدة لهذا المنتج. اعتمد المواصفة أولًا.');
        $samples = DB::table('laboratory_samples')->where('status', 'approved')->where('product_id', $release->product_id)->whereNotNull('quantity')->whereNotNull('business_date')->where('business_date', '<=', $release->business_date);
        if ($release->blend_batch_id !== null) {
            $samples->whereIn('blend_batch_id', self::batchVersions($release->blend_batch_id));
        } else {
            $since = TankLedger::lastInflowAt($release->tank_id, $release->occurred_at);
            $samples->where('tank_id', $release->tank_id)->when($since, fn (Builder $q) => $q->where('business_date', '>=', TankMovement::localDate($since)));
        }
        $samples = $samples->orderByDesc('business_date')->orderByDesc('approved_at')->get();
        $problems = [];
        foreach ($specs->groupBy('parameter_code') as $parameter => $versions) {
            $spec = $versions->first();
            $sample = $samples->first(fn (object $row) => $row->parameter_code === $parameter && $row->unit_code === $spec->unit_code);
            $problem = match (true) {
                $versions->count() > 1 => 'أكثر من مواصفة سارية',
                $sample === null => 'لا توجد عينة معتمدة صالحة',
                ($spec->spec_min !== null && bccomp($sample->quantity, $spec->spec_min, 6) < 0) || ($spec->spec_max !== null && bccomp($sample->quantity, $spec->spec_max, 6) > 0) => 'خارج المواصفة',
                default => null,
            };
            if ($problem !== null) {
                $problems[] = $parameter.': '.$problem;
            }
        }
        abort_if($problems !== [], 409, 'لا يمكن اعتماد الجودة. '.implode('، ', $problems).'.');
    }

    /** Released but unshipped quantities can never exceed what the tank, or the batch, holds. */
    public static function ensureAvailable(object $release, ?object $original): void
    {
        abort_if($original && self::inUse($original->id), 409, 'سُجّلت شحنات أو إفراجات للتصدير على هذا الاعتماد. لا يمكن استبداله.');
        $others = DB::table('quality_releases')->where('status', 'approved')->when($original, fn (Builder $q) => $q->where('id', '!=', $original->id));
        $outstanding = (clone $others)->where('tank_id', $release->tank_id)->get()->reduce(fn (string $sum, object $row) => bcadd($sum, self::remaining($row), 6), '0');
        $balance = TankLedger::balance(DB::table('tanks')->where('id', $release->tank_id)->first(), now('UTC')->format('Y-m-d H:i:s.u'))['balance'];
        abort_if($balance === null, 409, 'رصيد الخزان غير معروف. سجّل قياسًا معتمدًا أولًا.');
        abort_if(bccomp(bcadd($outstanding, $release->quantity, 6), $balance, 6) > 0, 409, 'الكمية أكبر من رصيد الخزان بعد خصم الكميات المعتمدة التي لم تُشحن.');
        if ($release->blend_batch_id !== null) {
            $batch = DB::table('blend_batches')->where('id', $release->blend_batch_id)->first();
            abort_unless($batch->status === 'approved', 409, 'دفعة الخلط غير معتمدة أو لها إصدار أحدث.');
            $released = (string) ((clone $others)->whereIn('blend_batch_id', self::batchVersions($batch->id))->sum('quantity') ?: '0');
            abort_if(bccomp(bcadd($released, $release->quantity, 6), $batch->quantity, 6) > 0, 409, 'الكمية أكبر من المتبقي في دفعة الخلط.');
        }
    }

    public static function ensureShippable(object $shipment, ?object $original): void
    {
        $release = DB::table('quality_releases')->where('id', $shipment->release_id)->lockForUpdate()->first();
        self::ensureCurrent($release, $shipment->occurred_at);
        if ($shipment->allocation_id !== null) {
            ExportAllocation::ensureShippable($shipment, $original);

            return;
        }
        // Exports recorded before allocations existed may still be corrected without one.
        abort_if($shipment->destination_kind === 'export' && ($original?->destination_kind !== 'export' || $original->allocation_id !== null), 409, 'اختر الإفراج للتصدير الخاص بهذه الشحنة.');
        abort_if(bccomp($shipment->quantity, self::available($release, exceptShipment: $original !== null && $original->allocation_id === null ? $original->id : null), 6) > 0, 409, 'الكمية أكبر من الجاهز في اعتماد الجودة.');
    }

    /** Material that entered the tank after the approval was never tested. */
    public static function ensureCurrent(object $release, string $at): void
    {
        abort_unless($release->status === 'approved', 409, 'اعتماد الجودة غير ساري أو سُحب.');
        abort_if($at < $release->occurred_at, 409, 'الوقت أسبق من وقت اعتماد الجودة.');
        $inflow = TankLedger::lastInflowAt($release->tank_id, $at);
        abort_if($inflow !== null && $inflow > $release->occurred_at, 409, 'دخلت كمية جديدة إلى الخزان بعد اعتماد الجودة. يلزم فحص واعتماد جديدان.');
    }

    /** A corrected batch would change what an existing release certified. */
    public static function ensureBatchReplaceable(object $batch): void
    {
        abort_if(DB::table('quality_releases')->where('blend_batch_id', $batch->id)->where('status', 'approved')->lockForUpdate()->first(['id']) !== null, 409, 'لدفعة الخلط اعتماد جودة سارٍ. اسحبه قبل التصحيح.');
    }

    public static function withdraw(Request $request, object $release): void
    {
        $reason = $request->validate(['reason' => 'required|string|min:10|max:2000'])['reason'];
        abort_unless($release->status === 'approved', 409, 'يمكن سحب اعتماد الجودة الساري فقط.');
        abort_if(bccomp(ExportAllocation::outstanding($release->id), '0', 6) > 0, 409, 'على هذا الاعتماد إفراج للتصدير لم يُشحن. ألغِه أولًا.');
        $changes = ['status' => 'cancelled', 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
        DB::table('quality_releases')->where('id', $release->id)->update($changes);
        Governance::audit($request, 'cancel', 'quality-releases', $release->id, (array) $release, array_merge((array) $release, $changes), $reason);
    }

    private static function inUse(string $releaseId): bool
    {
        foreach (['product_shipments', 'export_allocations'] as $table) {
            if (DB::table($table)->where('release_id', $releaseId)->whereIn('status', ['draft', 'submitted', 'approved'])->lockForUpdate()->first(['id']) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the batch and the versions it corrected, which its samples may still cite */
    private static function batchVersions(string $id): array
    {
        $ids = [];
        while ($id && ! in_array($id, $ids, true)) {
            $ids[] = $id;
            $id = DB::table('blend_batches')->where('id', $id)->value('replaces_id');
        }

        return $ids;
    }
}
