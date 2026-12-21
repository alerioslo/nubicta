<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\DianSalesCustomerPayment;
use App\Models\DianSalesCustomerRule;
use App\Models\DianSalesInboxDocument;
use App\Models\PaymentMethod;
use App\Support\CurrentCompany;
use App\Support\SupplierIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DianCustomerRuleController extends Controller
{
    public function rows(Request $request): array
    {
        $companyId = CurrentCompany::id();
        $customer = SupplierIdentifier::normalize($request->input('customer'));
        $ruleStatus = $request->input('estado', '');
        $rules = DB::table('dian_sales_customer_rules as r')
            ->leftJoin('products as p', fn ($j) => $j->on('p.id', '=', 'r.product_id')->where('p.company_id', $companyId))
            ->leftJoin('accounts as a', fn ($j) => $j->on('a.id', '=', 'r.account_id')->where('a.company_id', $companyId))
            ->where('r.company_id', $companyId)
            ->when($customer !== '', fn ($q) => $q->where('r.customer_identification', $customer))
            ->when($ruleStatus === 'activa', fn ($q) => $q->where('r.active', true)->where('r.source_missing', false)->where('r.target_missing', false))
            ->when($ruleStatus === 'inactiva', fn ($q) => $q->where('r.active', false)->where('r.source_missing', false)->where('r.target_missing', false))
            ->when($ruleStatus === 'pendiente', fn ($q) => $q->where(fn ($w) => $w->where('r.source_missing', true)->orWhere('r.target_missing', true)))
            ->when($ruleStatus === 'origen_inexistente', fn ($q) => $q->where('r.source_missing', true))
            ->when($ruleStatus === 'destino_inexistente', fn ($q) => $q->where(fn ($w) => $w->where('r.target_missing', true)
                ->orWhere(fn ($missing) => $missing->where('r.target_type', 'Producto')->whereNull('r.product_id'))
                ->orWhere(fn ($missing) => $missing->where('r.target_type', 'Cuenta contable')->whereNull('r.account_id'))))
            ->select('r.*', 'p.code as product_code', 'p.name as product_name', 'a.code as account_code', 'a.name as account_name')
            ->orderBy('r.customer_name')->orderBy('r.source_key')
            ->paginate(20, ['*'], 'sales_rules_page')->withQueryString()
            ->through(function ($r) {
                $metadata = is_array($r->import_metadata) ? $r->import_metadata : (json_decode((string) $r->import_metadata, true) ?: []);
                $source = $metadata['source'] ?? [];
                $target = $r->target_type === 'Producto'
                    ? trim(($r->product_code ?? '').' - '.($r->product_name ?? $metadata['target']['name'] ?? 'No disponible'))
                    : trim(($r->account_code ?? '').' - '.($r->account_name ?? $metadata['target']['name'] ?? 'No disponible'));
                $sourceLabel = match ($r->source_key) {
                    'default' => 'Regla predeterminada',
                    'charge' => 'Todos los cargos del documento',
                    'rounding' => 'Redondeo del documento',
                    default => trim((($r->source_code ?? $source['code'] ?? null) ? ($r->source_code ?? $source['code']).' - ' : '').($r->source_description ?? $source['description'] ?? '')),
                };

                return [
                    'id' => $r->id, 'customer' => $r->customer_identification, 'customer_name' => $r->customer_name,
                    'source' => $sourceLabel, 'target' => $target,
                    'target_type' => $r->target_type, 'active' => (bool) $r->active,
                    'source_missing' => (bool) $r->source_missing, 'target_missing' => (bool) $r->target_missing,
                    'validation_message' => $r->validation_message,
                ];
            });
        $paymentStatus = $request->input('payment_estado', '');
        $assignedPayments = DB::table('dian_sales_customer_payments as r')
            ->leftJoin('payment_methods as p', fn ($j) => $j->on('p.id', '=', 'r.payment_method_id')->where('p.company_id', $companyId))
            ->where('r.company_id', $companyId)
            ->when($customer !== '', fn ($q) => $q->where('r.customer_identification', $customer))
            ->when($paymentStatus === 'activa', fn ($q) => $q->where('r.active', true)->where('r.source_missing', false)
                ->where('r.target_missing', false)->where('p.active', true)->where('p.document_types', 'like', '%"FV"%'))
            ->when($paymentStatus === 'inactiva', fn ($q) => $q->where(fn ($w) => $w->where('r.active', false)->orWhere('p.active', false))
                ->where('r.source_missing', false)->where('r.target_missing', false))
            ->when($paymentStatus === 'pendiente', fn ($q) => $q->where(fn ($w) => $w->where('r.source_missing', true)->orWhere('r.target_missing', true)
                ->orWhereNull('p.id')->orWhere(fn ($invalid) => $invalid->where('p.active', true)
                ->where(fn ($types) => $types->whereNull('p.document_types')->orWhere('p.document_types', 'not like', '%"FV"%')))))
            ->when($paymentStatus === 'origen_inexistente', fn ($q) => $q->where('r.source_missing', true))
            ->when($paymentStatus === 'destino_inexistente', fn ($q) => $q->where(fn ($w) => $w->where('r.target_missing', true)->orWhereNull('p.id')))
            ->selectRaw("r.id, r.customer_identification, r.customer_name, r.payment_method_id, p.name as method, r.active,
                r.source_missing, r.target_missing, r.validation_message, r.import_metadata, 0 as pending,
                CASE WHEN r.source_missing = 1 OR r.target_missing = 1 THEN 'pendiente'
                    WHEN r.active = 0 THEN 'inactiva'
                    WHEN p.id IS NULL THEN 'pendiente'
                    WHEN p.active = 0 THEN 'inactiva'
                    WHEN COALESCE(p.document_types, '') LIKE '%\"FV\"%' THEN 'activa'
                    ELSE 'pendiente' END as row_status");
        $pendingCustomers = DB::table('dian_sales_inbox_documents as d')
            ->where('d.company_id', $companyId)->where('d.status', 'Pendiente')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('dian_sales_customer_payments as r')
                ->where('r.company_id', $companyId)
                ->whereColumn('r.customer_identification', 'd.customer_identification'))
            ->when($customer !== '', fn ($q) => $q->where('d.customer_identification', $customer))
            ->when($paymentStatus === 'activa', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($paymentStatus === 'inactiva', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($paymentStatus === 'origen_inexistente', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($paymentStatus === 'destino_inexistente', fn ($q) => $q->whereRaw('1 = 0'))
            ->selectRaw("NULL as id, d.customer_identification, MAX(d.customer_name) as customer_name, NULL as payment_method_id,
                NULL as method, 0 as active, 0 as source_missing, 0 as target_missing, NULL as validation_message,
                NULL as import_metadata, 1 as pending, 'pendiente' as row_status")
            ->groupBy('d.customer_identification');
        $payments = DB::query()->fromSub($assignedPayments->unionAll($pendingCustomers), 'sales_payments')
            ->orderBy('customer_name')->paginate(20, ['*'], 'sales_payments_page')->withQueryString()
            ->through(function ($row) {
                $metadata = is_array($row->import_metadata) ? $row->import_metadata : (json_decode((string) $row->import_metadata, true) ?: []);
                $row->method ??= $metadata['target']['name'] ?? null;
                $row->active = (bool) $row->active;
                $row->pending = (bool) $row->pending;
                $row->source_missing = (bool) $row->source_missing;
                $row->target_missing = (bool) $row->target_missing;

                return $row;
            });

        return ['rules' => $rules, 'payments' => $payments];
    }

    public function customers(Request $request): JsonResponse
    {
        $term = trim((string) $request->input('q'));
        $rows = DianSalesInboxDocument::query()->whereNotNull('customer_identification')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('customer_identification', 'like', '%'.SupplierIdentifier::normalize($term).'%')
                ->orWhere('customer_name', 'like', "%{$term}%")))
            ->selectRaw('customer_identification as customer_id, MAX(customer_name) as name')
            ->groupBy('customer_identification')->orderBy('name')->limit(50)->get()
            ->map(fn ($r) => ['id' => (string) $r->customer_id, 'name' => $r->name, 'label' => trim($r->customer_id.' - '.$r->name)]);

        return response()->json($rows);
    }

    public function items(Request $request): JsonResponse
    {
        $customer = SupplierIdentifier::normalize($request->input('customer'));
        abort_unless($customer !== '', 422);
        $term = trim((string) $request->input('q'));
        $rows = DB::table('dian_sales_inbox_line_items as l')
            ->join('dian_sales_inbox_documents as d', 'd.id', '=', 'l.dian_sales_inbox_document_id')
            ->where('l.company_id', CurrentCompany::id())->where('d.company_id', CurrentCompany::id())
            ->where('d.customer_identification', $customer)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('l.source_code', 'like', "%{$term}%")->orWhere('l.description', 'like', "%{$term}%")))
            ->selectRaw('l.source_key as id, MAX(l.source_code) as code, MAX(l.description) as description')
            ->groupBy('l.source_key')->orderBy('description')->limit(50)->get()
            ->map(fn ($r) => ['id' => $r->id, 'label' => trim(($r->code ? $r->code.' - ' : '').$r->description)]);

        return response()->json($rows);
    }

    public function paymentMethods(Request $request): JsonResponse
    {
        $term = trim((string) $request->input('q'));
        $rows = PaymentMethod::query()->where('active', true)
            ->when($term !== '', fn ($q) => $q->where('name', 'like', "%{$term}%"))
            ->orderBy('name')->get(['id', 'name', 'document_types'])
            ->filter(fn (PaymentMethod $p) => in_array('FV', (array) $p->document_types, true))
            ->take(50)->map(fn (PaymentMethod $p) => ['id' => $p->id, 'label' => $p->name])->values();

        return response()->json($rows);
    }

    public function saveRule(Request $request): RedirectResponse
    {
        $companyId = CurrentCompany::id();
        $data = $request->validate([
            'customer' => ['required', 'string', 'max:40'],
            'source_key' => ['required', 'string', 'max:72'],
            'target_type' => ['required', Rule::in(['Producto', 'Cuenta contable'])],
            'target_id' => ['required', 'integer'],
            'active' => ['required', 'boolean'],
        ]);
        $customer = SupplierIdentifier::normalize($data['customer']);
        $doc = DianSalesInboxDocument::query()->where('customer_identification', $customer)->latest('id')->first();
        if (! $doc) {
            throw ValidationException::withMessages(['customer' => 'Selecciona un cliente presente en las ventas importadas.']);
        }
        $source = null;
        if (in_array($data['source_key'], ['charge', 'rounding'], true) && $data['target_type'] !== 'Cuenta contable') {
            throw ValidationException::withMessages(['target_type' => 'Los cargos y redondeos requieren una cuenta contable.']);
        }
        if (! in_array($data['source_key'], ['default', 'charge', 'rounding'], true)) {
            $source = DB::table('dian_sales_inbox_line_items as l')
                ->join('dian_sales_inbox_documents as d', 'd.id', '=', 'l.dian_sales_inbox_document_id')
                ->where('l.company_id', $companyId)->where('d.company_id', $companyId)
                ->where('d.customer_identification', $customer)->where('l.source_key', $data['source_key'])
                ->select('l.source_code', 'l.description')->first();
            if (! $source) {
                throw ValidationException::withMessages(['source_key' => 'Selecciona un ítem importado de este cliente.']);
            }
        }
        $target = $data['target_type'] === 'Producto'
            ? DB::table('products')->where('company_id', $companyId)->where('active', true)
            : DB::table('accounts')->where('company_id', $companyId)->where('active', true)->where('transactional', true);
        if (! $target->where('id', $data['target_id'])->exists()) {
            throw ValidationException::withMessages(['target_id' => 'El destino debe estar activo y pertenecer a la empresa.']);
        }
        DB::transaction(function () use ($companyId, $customer, $doc, $source, $data, $request) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            $rule = DianSalesCustomerRule::query()->where('customer_identification', $customer)->where('source_key', $data['source_key'])->lockForUpdate()->first();
            $values = [
                'customer_name' => $doc->customer_name, 'source_code' => $source?->source_code,
                'source_description' => $source?->description, 'target_type' => $data['target_type'],
                'product_id' => $data['target_type'] === 'Producto' ? $data['target_id'] : null,
                'account_id' => $data['target_type'] === 'Cuenta contable' ? $data['target_id'] : null,
                'source_missing' => false, 'target_missing' => false, 'validation_message' => null, 'import_metadata' => null,
                'active' => $data['active'], 'updated_by' => $request->user()->id,
            ];
            if ($rule) {
                $rule->update($values);
            } else {
                DianSalesCustomerRule::create(['customer_identification' => $customer, 'source_key' => $data['source_key'], ...$values]);
            }
        });

        return back()->with('success', 'Se guardó la regla del cliente.');
    }

    public function deleteRule(int $id): RedirectResponse
    {
        DB::transaction(function () use ($id) {
            DB::table('companies')->where('id', CurrentCompany::id())->lockForUpdate()->first();
            DianSalesCustomerRule::query()->findOrFail($id)->delete();
        });

        return back()->with('success', 'Se eliminó la regla del cliente.');
    }

    public function savePayment(Request $request): RedirectResponse
    {
        $data = $request->validate(['customer' => ['required', 'string', 'max:40'], 'payment_method_id' => ['required', 'integer']]);
        $customer = SupplierIdentifier::normalize($data['customer']);
        $doc = DianSalesInboxDocument::query()->where('customer_identification', $customer)->latest('id')->first();
        if (! $doc) {
            throw ValidationException::withMessages(['customer' => 'Selecciona un cliente presente en las ventas importadas.']);
        }
        $method = PaymentMethod::query()->where('active', true)->find($data['payment_method_id']);
        if (! $method || ! in_array('FV', (array) $method->document_types, true)) {
            throw ValidationException::withMessages(['payment_method_id' => 'Selecciona una forma de pago activa para ventas.']);
        }
        DB::transaction(function () use ($customer, $doc, $method, $request) {
            DB::table('companies')->where('id', CurrentCompany::id())->lockForUpdate()->first();
            $payment = DianSalesCustomerPayment::query()->where('customer_identification', $customer)->lockForUpdate()->first();
            $values = [
                'customer_name' => $doc->customer_name, 'payment_method_id' => $method->id, 'active' => true,
                'source_missing' => false, 'target_missing' => false, 'validation_message' => null, 'import_metadata' => null,
                'updated_by' => $request->user()->id,
            ];
            if ($payment) {
                $payment->update($values);
            } else {
                DianSalesCustomerPayment::create(['customer_identification' => $customer, ...$values]);
            }
        });

        return back()->with('success', 'Se guardó la forma de pago del cliente.');
    }

    public function deletePayment(int $id): RedirectResponse
    {
        DB::transaction(function () use ($id) {
            DB::table('companies')->where('id', CurrentCompany::id())->lockForUpdate()->first();
            DianSalesCustomerPayment::query()->findOrFail($id)->delete();
        });

        return back()->with('success', 'Se eliminó la forma de pago del cliente.');
    }
}
