<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\QrCode;
use App\Models\Table;
use App\Services\SeoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class QrCodeController extends Controller
{
    public function __construct(private readonly SeoService $seo) {}

    public function index(): JsonResponse
    {
        $codes = QrCode::where('tenant_id', app('tenant')->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json($codes);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in([QrCode::TYPE_MENU, QrCode::TYPE_ITEM, QrCode::TYPE_TABLE])],
            'target_url' => ['required_unless:type,table', 'nullable', 'url', 'max:2048'],
            'branch_id' => ['required_if:type,table', 'nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', app('tenant')->id)],
            'menu_category_id' => ['nullable', 'integer', Rule::exists('menu_categories', 'id')->where('tenant_id', app('tenant')->id)],
            'table_number' => ['required_if:type,table', 'nullable', 'string', 'max:50'],
        ]);

        $tenant = app('tenant');
        // target_url is a NOT NULL column but is unknowable for a table code
        // until its own row (and id) exists — placeholder here, patched below.
        $validated['target_url'] ??= '';
        $qrCode = QrCode::create([...$validated, 'tenant_id' => $tenant->id]);

        // A table code's target is always its own scan-and-order URL — it
        // can't be known until the row (and its id) exists, so patch it
        // in as a second step rather than requiring the caller to supply it.
        if ($qrCode->type === QrCode::TYPE_TABLE) {
            $qrCode->update([
                'target_url' => $this->seo->tenantBaseUrl($tenant).'?qr='.$qrCode->id,
            ]);
        }

        return response()->json($qrCode, 201);
    }

    /**
     * One table QR code for every table set up in Restaurant Setup that
     * doesn't have one yet, so nobody has to retype table numbers. The
     * code belongs to the table's hall branch (or the restaurant's main
     * branch when the hall has none).
     */
    public function storeFromTables(): JsonResponse
    {
        $tenant = app('tenant');
        $mainBranchId = Branch::where('tenant_id', $tenant->id)->orderBy('id')->value('id');

        $existing = QrCode::where('tenant_id', $tenant->id)
            ->where('type', QrCode::TYPE_TABLE)
            ->get(['branch_id', 'table_number'])
            ->map(fn (QrCode $code) => $code->branch_id.'|'.$code->table_number)
            ->flip();

        $created = Table::where('tenant_id', $tenant->id)
            ->with('hall:id,branch_id')
            ->orderBy('hall_id')
            ->orderBy('table_number')
            ->get()
            ->map(fn (Table $table) => [$table->hall?->branch_id ?? $mainBranchId, $table->table_number])
            ->unique(fn (array $pair) => $pair[0].'|'.$pair[1])
            ->reject(fn (array $pair) => $existing->has($pair[0].'|'.$pair[1]))
            ->map(function (array $pair) use ($tenant) {
                $qrCode = QrCode::create([
                    'tenant_id' => $tenant->id,
                    'type' => QrCode::TYPE_TABLE,
                    'branch_id' => $pair[0],
                    'table_number' => $pair[1],
                    'target_url' => '',
                ]);
                $qrCode->update(['target_url' => $this->seo->tenantBaseUrl($tenant).'?qr='.$qrCode->id]);

                return $qrCode;
            })
            ->values();

        return response()->json($created, 201);
    }

    public function destroy(QrCode $qrCode): JsonResponse
    {
        abort_if((int) $qrCode->tenant_id !== (int) app('tenant')->id, 403, 'Forbidden.');

        $qrCode->delete();

        return response()->json(['message' => 'QR code deleted.']);
    }
}
