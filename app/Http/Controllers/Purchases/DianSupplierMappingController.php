<?php

namespace App\Http\Controllers\Purchases;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Sales\DianCustomerRuleController;
use App\Http\Controllers\Sales\DianProductMappingController;
use App\Models\Account;
use App\Models\DianInboxDocument;
use App\Models\DianSupplierMappingRule;
use App\Models\DianSupplierPaymentRule;
use App\Models\FixedAsset;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Services\Dian\DianRuleTransferService;
use App\Services\Purchases\PurchaseInbox;
use App\Support\CurrentCompany;
use App\Support\SupplierIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DianSupplierMappingController extends Controller
{
    public function index(Request $request): Response
    {
        $canViewPurchases = $request->user()->can('compras.ver');
        $canViewSales = $request->user()->can('ventas.ver');
        abort_unless($canViewPurchases || $canViewSales, 403);
        $salesReady = Schema::hasTable('dian_sales_inbox_line_items') && Schema::hasTable('dian_sales_product_mappings');
        $customerRulesReady = $salesReady && Schema::hasTable('dian_sales_customer_rules') && Schema::hasTable('dian_sales_customer_payments');
        $transferReady = Schema::hasTable('dian_sales_product_mappings')
            && Schema::hasTable('dian_sales_customer_rules')
            && Schema::hasTable('dian_sales_customer_payments')
            && Schema::hasColumn('dian_supplier_mapping_rules', 'import_metadata');
        if ($transferReady) {
            app(DianRuleTransferService::class)->reconcilePending(CurrentCompany::id());
        }
        $direction = $request->input('direccion', $canViewPurchases ? 'compras' : 'ventas');
        abort_unless(in_array($direction, ['compras', 'ventas'], true), 404);
        abort_unless($direction === 'compras' ? $canViewPurchases : $canViewSales, 403);
        $filters = ['supplier_nit' => SupplierIdentifier::normalize($request->input('supplier_nit'))];
        $mappingFilters = [
            'item' => $request->input('item', ''),
            'origen' => $request->input('origen', ''),
            'estado' => $request->input('estado', ''),
        ];
        $paymentFilters = [
            'payment_q' => $request->input('payment_q', ''),
            'payment_estado' => $request->input('payment_estado', ''),
        ];
        $rules = $canViewPurchases && $direction === 'compras'
            ? $this->mappingRowsQuery([...$filters, ...$mappingFilters])
                ->paginate($this->pageSize($request, 'rules_per_page'), ['*'], 'rules_page')->withQueryString()
            : new LengthAwarePaginator([], 0, 20);
        $rules->getCollection()->transform(fn ($rule) => $this->presentMappingRow($rule));
        $payments = $canViewPurchases && $direction === 'compras'
            ? $this->paymentRowsQuery([...$filters, ...$paymentFilters])
                ->paginate($this->pageSize($request, 'payments_per_page'), ['*'], 'payments_page')->withQueryString()
            : new LengthAwarePaginator([], 0, 20);
        $payments->getCollection()->transform(fn ($payment) => $this->presentPaymentRow($payment));
        $supplierName = $canViewPurchases && $direction === 'compras' && $filters['supplier_nit'] !== '' ? $this->supplierName($filters['supplier_nit']) : null;
        $salesRows = $direction === 'ventas' && $customerRulesReady ? app(DianCustomerRuleController::class)->rows($request) : null;
        $customerInput = $request->input('customer');
        $customerFilter = is_string($customerInput) ? SupplierIdentifier::normalize($customerInput) : '';
        $customerName = $direction === 'ventas' && $customerRulesReady && $customerFilter !== ''
            ? DB::table('dian_sales_inbox_documents')
                ->where('company_id', CurrentCompany::id())
                ->where('customer_identification', $customerFilter)
                ->orderByDesc('id')
                ->value('customer_name')
            : null;

        return Inertia::render('Purchases/DianRules', [
            'rules' => $rules, 'payments' => $payments,
            'filters' => $filters, 'mappingFilters' => $mappingFilters, 'paymentFilters' => $paymentFilters,
            'selectedSupplier' => $supplierName ? [
                'id' => $filters['supplier_nit'], 'name' => $supplierName,
                'label' => trim($filters['supplier_nit'].' - '.$supplierName),
            ] : null,
            'origins' => ['usuario' => 'Usuario', 'ia' => 'IA'],
            'canTransferRules' => $transferReady && $canViewPurchases && $canViewSales
                && $request->user()->can('compras.crear') && $request->user()->can('ventas.crear'),
            'canManage' => $canViewPurchases && $request->user()->can('compras.crear'),
            'canViewPurchases' => $canViewPurchases, 'canViewSales' => $canViewSales,
            'canManageSales' => $canViewSales && $request->user()->can('ventas.crear'),
            'canCreateProduct' => $canViewSales && $request->user()->can('ventas.crear') && $request->user()->can('inventario.crear'),
            'salesProducts' => $canViewSales && $salesReady ? app(DianProductMappingController::class)->rows($request) : null,
            'salesUnavailable' => $canViewSales && ! $salesReady,
            'customerRulesUnavailable' => $direction === 'ventas' && ! $customerRulesReady,
            'salesRules' => $salesRows['rules'] ?? null, 'salesPayments' => $salesRows['payments'] ?? null,
            'direction' => $direction, 'customerFilter' => $customerFilter, 'customerName' => $customerName,
            'productFilters' => [
                'product_q' => $request->input('product_q', ''),
                'product_estado' => $request->input('product_estado', ''),
            ],
            'initialList' => match ($request->input('lista')) {
                'pagos' => 'payments',
                'reglas' => 'mapping',
                default => $direction === 'ventas' ? 'products' : 'mapping',
            },
        ]);
    }

    private function pageSize(Request $request, string $parameter): int
    {
        $size = $request->integer($parameter, $request->integer('per_page', 20));

        return in_array($size, [10, 20, 50, 100], true) ? $size : 20;
    }

    private function mappingRowsQuery(array $filters)
    {
        $companyId = CurrentCompany::id();
        $term = trim($filters['item']);
        $status = $filters['estado'];
        $rules = DB::table('dian_supplier_mapping_rules as r')
            ->where('r.company_id', $companyId)
            ->when($filters['supplier_nit'] !== '', fn ($q) => $q->where('r.supplier_nit', $filters['supplier_nit']))
            ->when($filters['origen'] !== '', fn ($q) => $q->where('r.origin', $filters['origen']))
            ->when($status === 'activa', fn ($q) => $q->where('r.active', true)->where('r.source_missing', false)->where('r.target_missing', false))
            ->when($status === 'inactiva', fn ($q) => $q->where('r.active', false)->where('r.source_missing', false)->where('r.target_missing', false))
            ->when($status === 'pendiente', fn ($q) => $q->where(fn ($w) => $w->where('r.source_missing', true)->orWhere('r.target_missing', true)))
            ->when($status === 'origen_inexistente', fn ($q) => $q->where('r.source_missing', true))
            ->when($status === 'destino_inexistente', fn ($q) => $q->where(fn ($w) => $w->where('r.target_missing', true)
                ->orWhere(fn ($missing) => $missing->where('r.target_type', 'Producto')->whereNull('r.product_id'))
                ->orWhere(fn ($missing) => $missing->where('r.target_type', 'Cuenta contable')->whereNull('r.account_id'))
                ->orWhere(fn ($missing) => $missing->where('r.target_type', 'Activo fijo')->whereNull('r.fixed_asset_id'))))
            ->when($term !== '', fn ($q) => $q->where(function ($where) use ($term) {
                $like = '%'.$term.'%';
                $where->where('r.source_code', 'like', $like)
                    ->orWhere('r.source_description', 'like', $like)
                    ->orWhereExists(fn ($target) => $target->selectRaw('1')->from('products as p')
                        ->whereColumn('p.id', 'r.product_id')->where('p.company_id', CurrentCompany::id())
                        ->where(fn ($search) => $search->where('p.code', 'like', $like)->orWhere('p.name', 'like', $like)))
                    ->orWhereExists(fn ($target) => $target->selectRaw('1')->from('accounts as a')
                        ->whereColumn('a.id', 'r.account_id')->where('a.company_id', CurrentCompany::id())
                        ->where(fn ($search) => $search->where('a.code', 'like', $like)->orWhere('a.name', 'like', $like)))
                    ->orWhereExists(fn ($target) => $target->selectRaw('1')->from('fixed_assets as fa')
                        ->whereColumn('fa.id', 'r.fixed_asset_id')->where('fa.company_id', CurrentCompany::id())
                        ->where(fn ($search) => $search->where('fa.code', 'like', $like)->orWhere('fa.name', 'like', $like)));
            }))
            ->selectRaw("r.id, r.supplier_nit, r.supplier_name, r.source_key, r.source_code, r.source_description,
                r.target_type, r.product_id, r.account_id, r.fixed_asset_id, r.active, r.origin,
                r.source_missing, r.target_missing, r.validation_message, r.import_metadata, 'regla' as row_type");

        if (in_array($status, ['', 'pendiente'], true) && $filters['origen'] === '' && $term === '') {
            $pending = DB::table('dian_inbox_documents as d')
                ->where('d.company_id', $companyId)->where('d.status', 'Pendiente')->where('d.mass_excluded', false)->whereNotNull('d.supplier_nit')
                ->when($filters['supplier_nit'] !== '', fn ($q) => $q->where('d.supplier_nit', $filters['supplier_nit']))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dian_supplier_mapping_rules as existing')
                    ->whereColumn('existing.supplier_nit', 'd.supplier_nit')->where('existing.company_id', $companyId)
                    ->where('existing.source_key', 'default'))
                ->selectRaw("0 as id, d.supplier_nit, MAX(d.supplier_name) as supplier_name, 'default' as source_key,
                    NULL as source_code, NULL as source_description, NULL as target_type, NULL as product_id,
                    NULL as account_id, NULL as fixed_asset_id, 0 as active, NULL as origin,
                    0 as source_missing, 0 as target_missing, NULL as validation_message, NULL as import_metadata, 'pendiente' as row_type")
                ->groupBy('d.supplier_nit');

            $rules = $rules->unionAll($pending);
        }

        return DB::query()->fromSub($rules, 'mapping_rows')
            ->orderBy('supplier_name')
            ->orderByRaw("CASE WHEN source_key = 'default' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN source_key = 'default' THEN 1 ELSE active END DESC")
            ->orderByRaw('COALESCE(source_description, source_code)');
    }

    private function presentMappingRow(object $row): array
    {
        if ($row->row_type === 'pendiente') {
            return [
                'id' => 'pending-'.$row->supplier_nit, 'pending' => true,
                'supplier_nit' => $row->supplier_nit, 'supplier_name' => $row->supplier_name,
                'source_key' => 'default', 'source_code' => null, 'source_description' => null,
                'scope_label' => 'Regla predeterminada del tercero', 'target_type' => null, 'target_label' => 'Pendiente',
                'origin' => null, 'active' => false, 'source_missing' => false, 'target_missing' => false,
                'validation_message' => null,
            ];
        }

        $target = match ($row->target_type) {
            'Producto' => Product::query()->find($row->product_id),
            'Cuenta contable' => Account::query()->find($row->account_id),
            'Activo fijo' => FixedAsset::query()->find($row->fixed_asset_id),
            default => null,
        };

        $metadata = is_array($row->import_metadata ?? null) ? $row->import_metadata : (json_decode((string) ($row->import_metadata ?? ''), true) ?: []);
        $targetLabel = $target ? trim(($target->code ?? '').' '.$target->name) : ($metadata['target']['name'] ?? 'Destino no disponible');

        return [
            'id' => $row->id, 'pending' => false, 'supplier_nit' => $row->supplier_nit, 'supplier_name' => $row->supplier_name,
            'source_key' => $row->source_key, 'source_code' => $row->source_code, 'source_description' => $row->source_description,
            'scope_label' => $row->source_key === 'default'
                ? 'Regla predeterminada del tercero'
                : trim(($row->source_code ? $row->source_code.' · ' : '').($row->source_description ?? 'Ítem específico')),
            'target_type' => $row->target_type,
            'target_label' => $targetLabel,
            'origin' => $row->origin, 'active' => (bool) $row->active,
            'product_id' => $row->product_id, 'account_id' => $row->account_id, 'fixed_asset_id' => $row->fixed_asset_id,
            'source_missing' => (bool) $row->source_missing, 'target_missing' => (bool) $row->target_missing,
            'validation_message' => $row->validation_message ?: (! $target ? 'El destino no está disponible en esta empresa.' : null),
        ];
    }

    private function paymentRowsQuery(array $filters)
    {
        $companyId = CurrentCompany::id();
        $status = $filters['payment_estado'];
        $term = trim($filters['payment_q']);
        $payments = DB::table('dian_supplier_payment_rules as r')
            ->leftJoin('payment_methods as pm', function ($join) use ($companyId) {
                $join->on('pm.id', '=', 'r.payment_method_id')->where('pm.company_id', $companyId);
            })
            ->where('r.company_id', $companyId)
            ->when($filters['supplier_nit'] !== '', fn ($q) => $q->where('r.supplier_nit', $filters['supplier_nit']))
            ->when($term !== '', fn ($q) => $q->where('pm.name', 'like', '%'.$term.'%'))
            ->when($status === 'activa', fn ($q) => $q->where('r.active', true)->where('r.source_missing', false)
                ->where('r.target_missing', false)->where('pm.active', true)->where('pm.document_types', 'like', '%"FC"%'))
            ->when($status === 'inactiva', fn ($q) => $q->where(fn ($w) => $w->where('r.active', false)->orWhere('pm.active', false))
                ->where('r.source_missing', false)->where('r.target_missing', false))
            ->when($status === 'pendiente', fn ($q) => $q->where(fn ($w) => $w
                ->where('r.source_missing', true)->orWhere('r.target_missing', true)->orWhereNull('pm.id')
                ->orWhere(fn ($invalid) => $invalid->where('pm.active', true)
                    ->where(fn ($types) => $types->whereNull('pm.document_types')->orWhere('pm.document_types', 'not like', '%"FC"%')))))
            ->when($status === 'origen_inexistente', fn ($q) => $q->where('r.source_missing', true))
            ->when($status === 'destino_inexistente', fn ($q) => $q->where(fn ($w) => $w->where('r.target_missing', true)->orWhereNull('pm.id')))
            ->selectRaw("r.id, r.supplier_nit, r.supplier_name, r.payment_method_id, pm.name as payment_method,
                r.source_missing, r.target_missing, r.validation_message, r.import_metadata,
                CASE WHEN r.source_missing = 1 OR r.target_missing = 1 THEN 'pendiente'
                    WHEN r.active = 0 THEN 'inactiva'
                    WHEN pm.id IS NULL THEN 'pendiente'
                    WHEN pm.active = 0 THEN 'inactiva'
                    WHEN COALESCE(pm.document_types, '') LIKE '%\"FC\"%' THEN 'activa'
                    ELSE 'pendiente' END as row_status,
                'pago' as row_type");

        if (in_array($status, ['', 'pendiente'], true) && $term === '') {
            $pending = DB::table('dian_inbox_documents as d')
                ->where('d.company_id', $companyId)->where('d.status', 'Pendiente')->where('d.mass_excluded', false)->whereNotNull('d.supplier_nit')
                ->when($filters['supplier_nit'] !== '', fn ($q) => $q->where('d.supplier_nit', $filters['supplier_nit']))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dian_supplier_payment_rules as existing')
                    ->whereColumn('existing.supplier_nit', 'd.supplier_nit')->where('existing.company_id', $companyId))
                ->selectRaw("0 as id, d.supplier_nit, MAX(d.supplier_name) as supplier_name, NULL as payment_method_id,
                    NULL as payment_method, 0 as source_missing, 0 as target_missing, NULL as validation_message,
                    NULL as import_metadata, 'pendiente' as row_status, 'pendiente' as row_type")
                ->groupBy('d.supplier_nit');

            if ($status === 'pendiente' || $status === '') {
                $payments = $payments->unionAll($pending);
            }
        }

        return DB::query()->fromSub($payments, 'payment_rows')->orderBy('supplier_name');
    }

    private function presentPaymentRow(object $row): array
    {
        $metadata = is_array($row->import_metadata ?? null) ? $row->import_metadata : (json_decode((string) ($row->import_metadata ?? ''), true) ?: []);

        return [
            'id' => $row->id, 'supplier_nit' => $row->supplier_nit, 'supplier_name' => $row->supplier_name,
            'payment_method_id' => $row->payment_method_id,
            'payment_method' => $row->payment_method ?? ($metadata['target']['name'] ?? null),
            'row_status' => $row->row_status, 'row_type' => $row->row_type,
            'source_missing' => (bool) ($row->source_missing ?? false),
            'target_missing' => (bool) ($row->target_missing ?? false),
            'validation_message' => $row->validation_message ?? null,
        ];
    }

    private function supplierName(string $nit): ?string
    {
        return DianInboxDocument::query()->where('supplier_nit', $nit)->value('supplier_name')
            ?? DianSupplierMappingRule::query()->where('supplier_nit', $nit)->value('supplier_name')
            ?? DianSupplierPaymentRule::query()->where('supplier_nit', $nit)->value('supplier_name')
            ?? $this->pendingSupplierCandidates()->firstWhere('supplier_nit', $nit)['supplier_name'] ?? null;
    }

    private function pendingSupplierCandidates(): Collection
    {
        $rows = DB::table('dian_inbox_documents')
            ->where('company_id', CurrentCompany::id())->where('status', 'Pendiente')->where('mass_excluded', false)->whereNotNull('supplier_nit')
            ->selectRaw('supplier_nit, MAX(supplier_name) as supplier_name')->groupBy('supplier_nit')->get();

        return $this->normalizeCandidateRows($rows);
    }

    private function pendingMappingCandidates(string $sourceKey): Collection
    {
        $rows = DB::table('dian_inbox_documents as d')
            ->when($sourceKey !== 'default', fn ($query) => $query->join('dian_inbox_line_items as l', 'l.dian_inbox_document_id', '=', 'd.id'))
            ->where('d.company_id', CurrentCompany::id())->where('d.status', 'Pendiente')->where('d.mass_excluded', false)->whereNotNull('d.supplier_nit')
            ->when($sourceKey !== 'default', fn ($query) => $query->where('l.company_id', CurrentCompany::id())->where('l.source_key', $sourceKey))
            ->selectRaw('d.supplier_nit, MAX(d.supplier_name) as supplier_name')->groupBy('d.supplier_nit')->get();

        return $this->normalizeCandidateRows($rows);
    }

    private function cachePendingLineItems(): void
    {
        $documents = DianInboxDocument::query()->where('status', 'Pendiente')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('dian_inbox_line_items as lines')
                ->whereColumn('lines.dian_inbox_document_id', 'dian_inbox_documents.id'))
            ->get();
        $inbox = app(PurchaseInbox::class);
        foreach ($documents as $document) {
            $inbox->cacheLineItems($document, $inbox->parse($document)['lines']);
        }
    }

    private function normalizeCandidateRows(iterable $rows): Collection
    {
        return collect($rows)->map(function ($row) {
            $rawNit = (string) $row->supplier_nit;

            return [
                'supplier_nit' => SupplierIdentifier::normalize($rawNit),
                'supplier_name' => $row->supplier_name,
                'document_nits' => [$rawNit],
            ];
        })->filter(fn ($row) => $row['supplier_nit'] !== '')
            ->groupBy('supplier_nit')
            ->map(fn ($group, $nit) => [
                'supplier_nit' => (string) $nit,
                'supplier_name' => $group->first()['supplier_name'],
                'document_nits' => $group->flatMap(fn ($row) => $row['document_nits'])->unique()->values()->all(),
            ])->values();
    }

    private function challengeKey(string $kind): string
    {
        return "dian_supplier_rules.bulk_challenge.$kind";
    }

    private function verifyMassAssignmentChallenge(Request $request, string $kind, ?string $confirmation): void
    {
        $key = $this->challengeKey($kind);
        $challenge = $request->session()->get($key);
        $provided = strtoupper(trim((string) $confirmation));
        if (! is_array($challenge) || ($challenge['expires_at'] ?? 0) < now()->timestamp
            || ($challenge['user_id'] ?? null) !== $request->user()->id
            || ($challenge['company_id'] ?? null) !== CurrentCompany::id()
            || ! is_string($challenge['code'] ?? null) || ! hash_equals($challenge['code'], $provided)) {
            throw ValidationException::withMessages([
                'bulk_confirmation' => 'La confirmación masiva no es válida o venció. Desactiva y vuelve a activar la opción para generar un código nuevo.',
            ]);
        }
        $request->session()->forget($key);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $term = trim((string) $request->input('q'));
        $pending = DB::table('dian_inbox_documents')->where('company_id', CurrentCompany::id())->where('status', 'Pendiente')
            ->whereNotNull('supplier_nit')->selectRaw('supplier_nit as id, MAX(supplier_name) as name');
        $rules = DB::table('dian_supplier_mapping_rules')->where('company_id', CurrentCompany::id())
            ->selectRaw('supplier_nit as id, MAX(supplier_name) as name')->groupBy('supplier_nit');
        $payments = DB::table('dian_supplier_payment_rules')->where('company_id', CurrentCompany::id())
            ->selectRaw('supplier_nit as id, MAX(supplier_name) as name')->groupBy('supplier_nit');
        $union = $pending->groupBy('supplier_nit')->unionAll($rules)->unionAll($payments);

        $rows = DB::query()->fromSub($union, 's')->selectRaw('id, MAX(name) as name')
            ->groupBy('id')->orderBy('name')->get()
            ->filter(fn ($row) => SupplierIdentifier::normalize($row->id) !== '')
            ->groupBy(fn ($row) => SupplierIdentifier::normalize($row->id))
            ->map(fn ($group, $id) => ['id' => $id, 'name' => $group->first()->name])
            ->filter(fn ($row) => $term === ''
                || str_starts_with($row['id'], SupplierIdentifier::normalize($term))
                || stripos((string) $row['name'], $term) !== false)
            ->sortBy('name')->take(min(max($request->integer('limite', 20), 1), 50))
            ->map(fn ($row) => [
                'id' => $row['id'], 'name' => $row['name'],
                'label' => trim($row['id'].' - '.($row['name'] ?? 'Proveedor')),
            ])->values();

        return response()->json($rows);
    }

    public function items(Request $request): JsonResponse
    {
        $supplierNit = SupplierIdentifier::normalize($request->input('supplier_nit'));
        abort_unless($supplierNit && $this->supplierAvailable($supplierNit), 404);

        $documentNits = $this->pendingSupplierCandidates()->firstWhere('supplier_nit', $supplierNit)['document_nits'] ?? [];
        $docs = DianInboxDocument::query()->where('status', 'Pendiente')->where('mass_excluded', false)->whereIn('supplier_nit', $documentNits)->get();
        $inbox = app(PurchaseInbox::class);
        foreach ($docs as $doc) {
            if (! DB::table('dian_inbox_line_items')->where('dian_inbox_document_id', $doc->id)->exists()) {
                $inbox->cacheLineItems($doc, $inbox->parse($doc)['lines']);
            }
        }

        $term = trim((string) $request->input('q'));
        $items = DB::table('dian_inbox_line_items as l')->join('dian_inbox_documents as d', 'd.id', '=', 'l.dian_inbox_document_id')
            ->where('l.company_id', CurrentCompany::id())->whereIn('d.supplier_nit', $documentNits)
            ->where('d.status', 'Pendiente')->where('d.mass_excluded', false)
            ->select('l.source_key', 'l.source_code', 'l.description')->distinct()->get();
        $existing = DianSupplierMappingRule::query()->where('supplier_nit', $supplierNit)->where('source_key', '!=', 'default')
            ->get(['source_key', 'source_code', 'source_description']);
        $result = $items->concat($existing)->unique('source_key')
            ->filter(fn ($row) => $term === '' || stripos((string) ($row->source_code ?? ''), $term) !== false
                || stripos((string) ($row->description ?? ''), $term) !== false || stripos((string) ($row->source_description ?? ''), $term) !== false)
            ->take(min(max($request->integer('limite', 20), 1), 50))
            ->map(fn ($row) => [
                'id' => $row->source_key,
                'source_code' => $row->source_code ?? '',
                'description' => $row->description ?? $row->source_description ?? '',
                'label' => trim(($row->source_code ? $row->source_code.' - ' : '').($row->description ?? $row->source_description ?? 'Ítem')),
            ])->values();

        return response()->json($result);
    }

    public function paymentMethods(Request $request): JsonResponse
    {
        $term = trim((string) $request->input('q'));
        $methods = PaymentMethod::query()->where('active', true)->with('account:id,code,name')
            ->get(['id', 'name', 'type', 'due_date', 'document_types', 'account_id'])
            ->filter(fn (PaymentMethod $method) => in_array('FC', (array) $method->document_types, true))
            ->filter(fn (PaymentMethod $method) => $term === '' || stripos($method->name, $term) !== false)
            ->sortBy('name')->take(min(max($request->integer('limite', 20), 1), 50))
            ->map(fn (PaymentMethod $method) => [
                'id' => $method->id, 'name' => $method->name,
                'label' => trim($method->name.($method->account ? " - {$method->account->code} {$method->account->name}" : '')),
            ])->values();

        return response()->json($methods);
    }

    public function massAssignmentChallenge(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['mapping', 'payment'])]]);
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $request->session()->put($this->challengeKey($data['kind']), [
            'code' => $code, 'expires_at' => now()->addMinutes(10)->timestamp,
            'user_id' => $request->user()->id, 'company_id' => CurrentCompany::id(),
        ]);

        return response()->json(['code' => $code]);
    }

    public function savePayment(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'supplier_nit' => ['required', 'string', 'max:20'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'payment_method_id' => ['required', 'integer'],
            'mass_assign' => ['sometimes', 'boolean'],
            'bulk_confirmation' => ['nullable', 'string', 'size:6'],
        ]);
        $data['supplier_nit'] = SupplierIdentifier::normalize($data['supplier_nit']);
        if (! $this->supplierAvailable($data['supplier_nit'])) {
            throw ValidationException::withMessages(['supplier_nit' => 'El tercero no tiene documentos pendientes ni reglas en esta empresa.']);
        }
        $method = PaymentMethod::query()->where('active', true)->find($data['payment_method_id']);
        if (! $method) {
            throw ValidationException::withMessages(['payment_method_id' => 'Selecciona una forma de pago activa.']);
        }
        if (! in_array('FC', (array) $method->document_types, true)) {
            throw ValidationException::withMessages(['payment_method_id' => 'La forma de pago no está habilitada para compras.']);
        }
        $massAssign = (bool) ($data['mass_assign'] ?? false);
        if ($massAssign) {
            $this->verifyMassAssignmentChallenge($request, 'payment', $data['bulk_confirmation'] ?? null);
        }
        $supplierName = $data['supplier_name'] ?: $this->supplierName($data['supplier_nit']);
        $affectedSuppliers = DB::transaction(function () use ($data, $method, $request, $massAssign, $supplierName) {
            DianSupplierPaymentRule::query()->updateOrCreate(
                ['supplier_nit' => $data['supplier_nit']],
                [
                    'supplier_name' => $supplierName,
                    'payment_method_id' => $method->id, 'active' => true, 'source_missing' => false,
                    'target_missing' => false, 'validation_message' => null, 'import_metadata' => null,
                    'updated_by' => $request->user()->id,
                ]
            );
            $affected = [$data['supplier_nit']];
            if ($massAssign) {
                $candidates = $this->pendingSupplierCandidates();
                $existingRules = DianSupplierPaymentRule::query()->with('paymentMethod')
                    ->whereIn('supplier_nit', $candidates->pluck('supplier_nit')->all())->get()->keyBy('supplier_nit');
                $pending = $candidates->filter(function ($candidate) use ($existingRules) {
                    $existingRule = $existingRules->get($candidate['supplier_nit']);
                    $existingMethod = $existingRule?->paymentMethod;

                    return ! $existingRule?->active || $existingRule?->source_missing || $existingRule?->target_missing
                        || ! $existingMethod?->active || ! in_array('FC', (array) $existingMethod?->document_types, true);
                })->reject(fn ($candidate) => $candidate['supplier_nit'] === $data['supplier_nit'])->values();
                $now = now();
                $missingRules = $pending->reject(fn ($candidate) => $existingRules->has($candidate['supplier_nit']));
                $rows = $missingRules->map(fn ($candidate) => [
                    'company_id' => CurrentCompany::id(),
                    'supplier_nit' => $candidate['supplier_nit'],
                    'supplier_name' => $candidate['supplier_name'] ?: $supplierName,
                    'payment_method_id' => $method->id,
                    'active' => true, 'source_missing' => false, 'target_missing' => false,
                    'validation_message' => null, 'import_metadata' => null,
                    'updated_by' => $request->user()->id,
                    'created_at' => $now, 'updated_at' => $now,
                ])->all();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('dian_supplier_payment_rules')->insertOrIgnore($chunk);
                }
                $pendingNits = $pending->pluck('supplier_nit')->all();
                if ($pendingNits !== []) {
                    $validMethodIds = PaymentMethod::query()->where('active', true)
                        ->where('document_types', 'like', '%"FC"%')->select('id');
                    DianSupplierPaymentRule::query()->whereIn('supplier_nit', $pendingNits)
                        ->where(fn ($query) => $query->whereNull('payment_method_id')
                            ->orWhereNotIn('payment_method_id', $validMethodIds)
                            ->orWhere('active', false)->orWhere('source_missing', true)->orWhere('target_missing', true))
                        ->update([
                            'payment_method_id' => $method->id,
                            'active' => true, 'source_missing' => false, 'target_missing' => false,
                            'validation_message' => null, 'import_metadata' => null,
                            'updated_by' => $request->user()->id,
                            'updated_at' => $now,
                        ]);
                }
                $affected = array_merge($affected, $pending->pluck('supplier_nit')->all());
                $rawNits = $pending->flatMap(fn ($candidate) => $candidate['document_nits'])->unique()->values()->all();
                $this->invalidateReadyByDocumentNits($rawNits);
            }
            $this->invalidateReady($data['supplier_nit']);

            return array_values(array_unique($affected));
        });

        return back()->with('success', $massAssign
            ? 'Se asignó la forma de pago a '.count($affectedSuppliers).' terceros con documentos pendientes.'
            : 'Se guardó la forma de pago del proveedor.');
    }

    public function saveRule(Request $request, ?int $id = null): RedirectResponse
    {
        $rule = $id ? DianSupplierMappingRule::query()->findOrFail($id) : null;
        $data = $request->validate([
            'supplier_nit' => ['required', 'string', 'max:20'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'source_key' => ['nullable', 'string', 'max:72'],
            'source_code' => ['nullable', 'string', 'max:100'],
            'source_description' => ['nullable', 'string', 'max:2000'],
            'target_type' => ['required', Rule::in(['Producto', 'Cuenta contable', 'Activo fijo'])],
            'target_id' => ['required', 'integer'],
            'active' => ['sometimes', 'boolean'],
            'mass_assign' => ['sometimes', 'boolean'],
            'bulk_confirmation' => ['nullable', 'string', 'size:6'],
        ]);
        $data['supplier_nit'] = SupplierIdentifier::normalize($data['supplier_nit']);
        if (! $this->supplierAvailable($data['supplier_nit'])) {
            throw ValidationException::withMessages(['supplier_nit' => 'El tercero no tiene documentos pendientes ni reglas en esta empresa.']);
        }
        $sourceKey = $data['source_key'] ?: 'default';
        $massAssign = (bool) ($data['mass_assign'] ?? false);
        if ($massAssign && $sourceKey !== 'default') {
            throw ValidationException::withMessages([
                'mass_assign' => 'La asignación masiva solo está disponible para la regla predeterminada del tercero.',
            ]);
        }
        if ($sourceKey !== 'default' && ! $this->sourceAvailable($data['supplier_nit'], $sourceKey)) {
            throw ValidationException::withMessages(['source_key' => 'El ítem no pertenece a los documentos pendientes ni a reglas de este proveedor.']);
        }
        $targetId = (int) $data['target_id'];
        $target = match ($data['target_type']) {
            'Producto' => Product::query()->where('active', true)->find($targetId),
            'Cuenta contable' => Account::query()->where('active', true)->where('transactional', true)->find($targetId),
            'Activo fijo' => FixedAsset::query()->where('active', true)->find($targetId),
        };
        if (! $target) {
            throw ValidationException::withMessages(['target_id' => 'Selecciona un destino activo y válido para esta empresa.']);
        }

        $existing = DianSupplierMappingRule::query()
            ->where('supplier_nit', $data['supplier_nit'])->where('source_key', $sourceKey)->first() ?? $rule;
        if ($massAssign) {
            $this->verifyMassAssignmentChallenge($request, 'mapping', $data['bulk_confirmation'] ?? null);
            if ($sourceKey !== 'default') {
                $this->cachePendingLineItems();
            }
        }
        $attributes = [
            'supplier_name' => $data['supplier_name'] ?: $this->supplierName($data['supplier_nit']),
            'source_key' => $sourceKey, 'source_code' => $data['source_code'] ?? null,
            'source_description' => $data['source_description'] ?? null, 'target_type' => $data['target_type'],
            'product_id' => $data['target_type'] === 'Producto' ? $targetId : null,
            'account_id' => $data['target_type'] === 'Cuenta contable' ? $targetId : null,
            'fixed_asset_id' => $data['target_type'] === 'Activo fijo' ? $targetId : null,
            'source_missing' => false, 'target_missing' => false, 'validation_message' => null, 'import_metadata' => null,
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : ($existing?->active ?? true),
            'origin' => $existing?->origin ?? 'usuario',
            'created_by' => $existing?->created_by ?? $request->user()->id, 'updated_by' => $request->user()->id,
        ];
        $affectedSuppliers = DB::transaction(function () use ($existing, $attributes, $data, $massAssign, $request) {
            if ($existing) {
                $existing->update($attributes);
            } else {
                DianSupplierMappingRule::query()->create(['supplier_nit' => $data['supplier_nit'], ...$attributes]);
            }
            $affected = [$data['supplier_nit']];
            if ($massAssign) {
                $candidates = $this->pendingMappingCandidates($attributes['source_key']);
                $existingNits = DianSupplierMappingRule::query()->where('source_key', $attributes['source_key'])
                    ->pluck('supplier_nit')->flip();
                $pending = $candidates->reject(fn ($candidate) => isset($existingNits[$candidate['supplier_nit']])
                    || $candidate['supplier_nit'] === $data['supplier_nit'])->values();
                $now = now();
                $rows = $pending->map(fn ($candidate) => [
                    'company_id' => CurrentCompany::id(),
                    'supplier_nit' => $candidate['supplier_nit'],
                    'supplier_name' => $candidate['supplier_name'],
                    'source_key' => $attributes['source_key'],
                    'source_code' => $attributes['source_code'],
                    'source_description' => $attributes['source_description'],
                    'target_type' => $attributes['target_type'],
                    'product_id' => $attributes['product_id'],
                    'account_id' => $attributes['account_id'],
                    'fixed_asset_id' => $attributes['fixed_asset_id'],
                    'active' => $attributes['active'],
                    'source_missing' => false, 'target_missing' => false, 'validation_message' => null, 'import_metadata' => null,
                    'origin' => 'usuario',
                    'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
                    'created_at' => $now, 'updated_at' => $now,
                ])->all();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('dian_supplier_mapping_rules')->insertOrIgnore($chunk);
                }
                $affected = array_merge($affected, $pending->pluck('supplier_nit')->all());
                $rawNits = $pending->flatMap(fn ($candidate) => $candidate['document_nits'])->unique()->values()->all();
                $this->invalidateReadyByDocumentNits($rawNits);
            }
            $this->invalidateReady($data['supplier_nit']);

            return array_values(array_unique($affected));
        });

        return back()->with('success', $massAssign
            ? 'Se asignó la regla a '.count($affectedSuppliers).' terceros que tenían pendiente ese mapeo.'
            : 'Se guardó la regla de mapeo.');
    }

    public function deleteRule(int $id): RedirectResponse
    {
        $rule = DianSupplierMappingRule::query()->findOrFail($id);
        $supplierNit = $rule->supplier_nit;
        $rule->delete();
        $this->invalidateReady($supplierNit);

        return back()->with('success', 'Se eliminó la regla de mapeo.');
    }

    public function deletePayment(int $id): RedirectResponse
    {
        $rule = DianSupplierPaymentRule::query()->findOrFail($id);
        $supplierNit = $rule->supplier_nit;
        $rule->delete();
        $this->invalidateReady($supplierNit);

        return back()->with('success', 'Se eliminó la forma de pago del proveedor.');
    }

    private function supplierAvailable(string $nit): bool
    {
        return $this->pendingSupplierCandidates()->contains(fn ($candidate) => $candidate['supplier_nit'] === $nit)
            || DianSupplierMappingRule::query()->where('supplier_nit', $nit)->exists()
            || DianSupplierPaymentRule::query()->where('supplier_nit', $nit)->exists();
    }

    private function sourceAvailable(string $nit, string $key): bool
    {
        if (DianSupplierMappingRule::query()->where('supplier_nit', $nit)->where('source_key', $key)->exists()) {
            return true;
        }
        $documentNits = $this->pendingSupplierCandidates()->firstWhere('supplier_nit', $nit)['document_nits'] ?? [];

        return $documentNits !== [] && DB::table('dian_inbox_line_items as l')
            ->join('dian_inbox_documents as d', 'd.id', '=', 'l.dian_inbox_document_id')
            ->where('l.company_id', CurrentCompany::id())->where('d.status', 'Pendiente')
            ->whereIn('d.supplier_nit', $documentNits)->where('l.source_key', $key)->exists();
    }

    private function invalidateReady(string $nit): void
    {
        $documentIds = DianInboxDocument::query()->where('status', 'Pendiente')->whereNotNull('mass_ready_at')
            ->get(['id', 'supplier_nit'])
            ->filter(fn (DianInboxDocument $document) => SupplierIdentifier::normalize($document->supplier_nit) === $nit)
            ->pluck('id')->all();
        foreach (array_chunk($documentIds, 500) as $chunk) {
            DianInboxDocument::query()->whereIn('id', $chunk)->update(['mass_ready_at' => null]);
        }
    }

    private function invalidateReadyByDocumentNits(array $nits): void
    {
        foreach (array_chunk($nits, 500) as $chunk) {
            DianInboxDocument::query()->where('status', 'Pendiente')->whereIn('supplier_nit', $chunk)->update(['mass_ready_at' => null]);
        }
    }
}
