<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The middle state of a product for export: agreed with a buyer and not shipped yet.
 * It takes its quantity out of what quality approved, so one tonne is never counted as both
 * ready and agreed. Callers hold the tank lock (TankMovement::lockTanks).
 */
class ExportAllocation
{
    public static function remaining(object $allocation, ?string $exceptShipment = null): string
    {
        $shipped = DB::table('product_shipments')->where('allocation_id', $allocation->id)->where('status', 'approved')
            ->when($exceptShipment, fn (Builder $q) => $q->where('id', '!=', $exceptShipment))->sum('quantity') ?: '0';

        return bcsub($allocation->quantity, (string) $shipped, 6);
    }

    /** Agreed for export from this quality approval and not shipped yet. */
    public static function outstanding(string $releaseId, ?string $except = null): string
    {
        return DB::table('export_allocations')->where('release_id', $releaseId)->where('status', 'approved')->when($except, fn (Builder $q) => $q->where('id', '!=', $except))->get()
            ->reduce(fn (string $sum, object $row) => bcadd($sum, self::remaining($row), 6), '0');
    }

    public static function ensureAvailable(object $allocation, ?object $original): void
    {
        abort_if($original && self::hasShipments($original->id), 409, 'سُجّلت شحنات على هذا الإفراج. ألغِ المتبقي منه وسجّل إفراجًا جديدًا.');
        $release = DB::table('quality_releases')->where('id', $allocation->release_id)->lockForUpdate()->first();
        QualityRelease::ensureCurrent($release, $allocation->occurred_at);
        abort_if(bccomp($allocation->quantity, QualityRelease::available($release, exceptAllocation: $original?->id), 6) > 0, 409, 'الكمية أكبر من الجاهز للتصدير في اعتماد الجودة.');
    }

    public static function ensureShippable(object $shipment, ?object $original): void
    {
        $allocation = DB::table('export_allocations')->where('id', $shipment->allocation_id)->lockForUpdate()->first();
        // After the rest was cancelled, a shipment of this release may still be corrected downwards.
        $reduced = $allocation->status === 'cancelled' && $original?->allocation_id === $allocation->id && bccomp($shipment->quantity, $original->quantity, 6) <= 0;
        abort_unless($allocation->status === 'approved' || $reduced, 409, 'الإفراج للتصدير غير معتمد أو أُلغي.');
        abort_if($shipment->occurred_at < $allocation->occurred_at, 409, 'وقت الشحنة أسبق من وقت الإفراج للتصدير.');
        abort_if(bccomp($shipment->quantity, self::remaining($allocation, $original?->id), 6) > 0, 409, 'الكمية أكبر من المتبقي في الإفراج للتصدير.');
    }

    /** What was shipped stays shipped; only the rest returns to the ready quantity. */
    public static function cancel(Request $request, object $allocation): void
    {
        $reason = $request->validate(['reason' => 'required|string|min:10|max:2000'])['reason'];
        abort_unless($allocation->status === 'approved', 409, 'يمكن إلغاء الإفراج المعتمد فقط.');
        abort_if(bccomp(self::remaining($allocation), '0', 6) <= 0, 409, 'شُحنت كمية الإفراج كلها، ولم يبق ما يُلغى.');
        $changes = ['status' => 'cancelled', 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
        DB::table('export_allocations')->where('id', $allocation->id)->update($changes);
        Governance::audit($request, 'cancel', 'export-allocations', $allocation->id, (array) $allocation, array_merge((array) $allocation, $changes), $reason);
    }

    private static function hasShipments(string $id): bool
    {
        return DB::table('product_shipments')->where('allocation_id', $id)->whereIn('status', ['draft', 'submitted', 'approved'])->lockForUpdate()->first(['id']) !== null;
    }
}
