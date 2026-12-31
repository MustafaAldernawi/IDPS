<?php

namespace App\Http\Controllers;

use App\Services\Governance;
use App\Services\TankMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CatalogController extends Controller
{
    private const TABLES = ['facilities' => 'facilities', 'units' => 'refinery_units', 'products' => 'product_catalog', 'crudes' => 'crude_catalog', 'measurement-units' => 'measurement_units', 'tanks' => 'tanks', 'berths' => 'berths'];

    private const TANK_RULES = [
        'facility_id' => 'uuid|exists:facilities,id',
        'content_kind' => 'in:crude,product',
        'capacity' => ['regex:/^\d{1,14}(\.\d{1,6})?$/', 'numeric', 'gt:0'],
        'unit_code' => 'exists:measurement_units,code',
        'active' => 'boolean',
    ];

    public function index(Request $request, string $catalog)
    {
        $table = self::TABLES[$catalog] ?? abort(404);
        $scopes = DB::table('user_roles as ur')->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->leftJoin('refinery_units as u', 'u.id', '=', 'ur.unit_id')
            ->where('ur.user_id', $request->user()->id)->where('p.code', 'catalogs.read')
            ->select('ur.facility_id', 'ur.unit_id', 'u.facility_id as unit_facility_id')->get();
        abort_if($scopes->isEmpty(), 403);
        $global = $scopes->contains(fn ($s) => $s->facility_id === null && $s->unit_id === null);
        $facilityScopes = $scopes->filter(fn ($s) => $s->facility_id !== null && $s->unit_id === null)->pluck('facility_id')->all();
        $unitScopes = $scopes->filter(fn ($s) => $s->unit_id !== null && $s->unit_facility_id !== null && ($s->facility_id === null || $s->facility_id === $s->unit_facility_id));
        $unitIds = $unitScopes->pluck('unit_id')->all();
        $facilityIds = array_values(array_unique(array_merge($facilityScopes, $unitScopes->pluck('unit_facility_id')->all())));
        $query = DB::table($table);
        if (! $global && in_array($catalog, ['tanks', 'berths'], true)) {
            $query->whereIn('facility_id', $facilityScopes);
        }
        if (! $global && $catalog === 'facilities') {
            $query->whereIn('id', $facilityIds);
        } elseif (! $global && $catalog === 'units') {
            $query->where(fn ($q) => $q->whereIn('facility_id', $facilityScopes)->orWhereIn('id', $unitIds));
        }

        return response()->json(['data' => $query->orderBy('code')->get()]);
    }

    public function store(Request $request, string $catalog)
    {
        Governance::authorize($request, 'catalogs.manage');
        $table = self::TABLES[$catalog] ?? abort(404);
        $rules = ['code' => 'required|string|max:64|regex:/^[A-Za-z0-9_%-]+$/|unique:'.$table.',code'];
        if ($catalog === 'measurement-units') {
            $rules += ['dimension' => 'required|in:mass,volume,energy,time,ratio,quality', 'display_symbol' => 'required|string|max:32'];
        } else {
            $rules += ['name_ar' => 'required|string|max:255'];
        }if (in_array($catalog, ['units', 'berths'], true)) {
            $rules['facility_id'] = 'required|uuid|exists:facilities,id';
        }if ($catalog === 'products') {
            $rules['stage'] = 'required|in:pending_review,intermediate_stream,final_product,blend_additive,fuel,byproduct,waste,other';
        }
        if ($catalog === 'tanks') {
            $rules += $this->tankRules('required');
            $request->mergeIfMissing(['content_kind' => 'crude']);
        }
        $data = $request->validate($rules);
        if ($catalog === 'tanks') {
            $this->checkTank($data);
        }
        if ($catalog !== 'measurement-units') {
            $data['id'] = (string) Str::uuid();
        }DB::transaction(function () use ($request, $table, $data) {
            DB::table($table)->insert($data);
            Governance::audit($request, 'created', $table, $data['id'] ?? $data['code'], null, $data);
        });

        return response()->json(['data' => $data], 201);
    }

    public function update(Request $request, string $catalog, string $id)
    {
        Governance::authorize($request, 'catalogs.manage');
        $table = self::TABLES[$catalog] ?? abort(404);
        $keyColumn = $catalog === 'measurement-units' ? 'code' : 'id';
        $existing = DB::table($table)->where($keyColumn, $id)->first();
        abort_unless($existing, 404, 'Catalog item not found.');

        $rules = [];
        if ($catalog === 'measurement-units') {
            $rules = [
                'dimension' => 'sometimes|in:mass,volume,energy,time,ratio,quality',
                'display_symbol' => 'sometimes|string|max:32',
            ];
        } else {
            $rules = [
                'name_ar' => 'sometimes|string|max:255',
            ];
            if ($catalog === 'units') {
                $rules['facility_id'] = 'sometimes|uuid|exists:facilities,id';
            }
            if ($catalog === 'berths') {
                $rules += ['active' => 'sometimes|boolean', 'code' => ['sometimes', Rule::in([$existing->code])], 'facility_id' => ['sometimes', Rule::in([$existing->facility_id])]];
            }
            if ($catalog === 'tanks') {
                $rules += $this->tankRules('sometimes') + ['code' => ['sometimes', Rule::in([$existing->code])]];
            }
            if ($catalog === 'products') {
                $rules['stage'] = 'sometimes|in:pending_review,intermediate_stream,final_product,blend_additive,fuel,byproduct,waste,other';
            }
        }
        $data = $request->validate($rules);
        abort_if(empty($data), 422, 'No fields to update.');

        if ($catalog === 'tanks') {
            $this->checkTank($data + (array) $existing);
        }

        DB::transaction(function () use ($request, $catalog, $table, $keyColumn, $id, $data) {
            $existing = DB::table($table)->where($keyColumn, $id)->lockForUpdate()->first();
            if ($catalog === 'tanks' && TankMovement::tankInUse($id)) {
                foreach (['facility_id', 'content_kind', 'crude_id', 'product_id', 'unit_code'] as $fixed) {
                    abort_if(array_key_exists($fixed, $data) && $data[$fixed] !== $existing->{$fixed}, 409, 'للخزان سجلات. لا يمكن تغيير المرفق أو المحتوى أو وحدة القياس.');
                }
            }
            DB::table($table)->where($keyColumn, $id)->update($data);
            Governance::audit($request, 'updated', $table, $id, (array) $existing, array_merge((array) $existing, $data));
        });

        $updated = DB::table($table)->where($keyColumn, $id)->first();

        return response()->json(['data' => $updated]);
    }

    /** @return array<string, list<mixed>> */
    private function tankRules(string $presence): array
    {
        return array_map(fn ($rule) => [$presence, ...(array) (is_string($rule) ? explode('|', $rule) : $rule)], self::TANK_RULES)
            + ['crude_id' => 'nullable|uuid|exists:crude_catalog,id', 'product_id' => 'nullable|uuid|exists:product_catalog,id'];
    }

    /** @param array<string, mixed> $data */
    private function checkTank(array $data): void
    {
        abort_unless(empty($data['crude_id']) === ($data['content_kind'] === 'product') && empty($data['product_id']) === ($data['content_kind'] === 'crude'), 422, 'اختر نوع خام لخزان الخام، أو منتجًا لخزان المنتج.');
        abort_unless(in_array(DB::table('measurement_units')->where('code', $data['unit_code'])->value('dimension'), ['mass', 'volume'], true), 422, 'وحدة الخزان يجب أن تكون وحدة وزن أو حجم.');
    }

    public function audit(Request $request)
    {
        Governance::authorize($request, 'audit.read');

        return response()->json(DB::table('audit_logs')->orderByDesc('created_at')->paginate(50));
    }
}
