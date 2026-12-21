<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\DianSalesProductMapping;
use App\Models\Product;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DianProductMappingController extends Controller
{
    public function rows(Request $request)
    {
        $companyId = CurrentCompany::id();
        $status = $request->input('product_estado', '');
        $latest = DB::table('dian_sales_inbox_line_items')->where('company_id', $companyId)
            ->selectRaw('source_key, MAX(id) as latest_id, COUNT(*) as occurrences')->groupBy('source_key');
        $size = $request->integer('products_per_page', 20);
        $size = in_array($size, [10, 20, 50, 100], true) ? $size : 20;

        $lines = DB::table('dian_sales_inbox_line_items as l')
            ->joinSub($latest, 'latest', fn ($join) => $join->on('latest.latest_id', '=', 'l.id'))
            ->leftJoin('dian_sales_product_mappings as m', fn ($join) => $join
                ->on('m.source_key', '=', 'l.source_key')->where('m.company_id', $companyId))
            ->leftJoin('products as p', fn ($join) => $join
                ->on('p.id', '=', 'm.product_id')->where('p.company_id', $companyId))
            ->where('l.company_id', $companyId)
            ->when(trim((string) $request->input('product_q')), fn ($q, $term) => $q
                ->where(fn ($w) => $w->where('l.source_code', 'like', "%$term%")->orWhere('l.description', 'like', "%$term%")))
            ->when($status === 'activa', fn ($q) => $q->where('m.active', true)->where('m.source_missing', false)->where('m.target_missing', false)->where('p.active', true))
            ->when($status === 'inactiva', fn ($q) => $q->where('m.active', false)->where('m.source_missing', false)->where('m.target_missing', false))
            ->when($status === 'pendiente', fn ($q) => $q->where(fn ($w) => $w->whereNull('m.id')->orWhere('m.source_missing', true)->orWhere('m.target_missing', true)))
            ->when($status === 'origen_inexistente', fn ($q) => $q->where('m.source_missing', true))
            ->when($status === 'destino_inexistente', fn ($q) => $q->where(fn ($w) => $w->where('m.target_missing', true)->orWhere(fn ($missing) => $missing->whereNotNull('m.id')->whereNull('m.product_id'))))
            ->selectRaw('l.id as id, l.id as line_id, l.source_key, l.source_code, l.description, l.price, l.tax_scheme, l.tax_percent,
                latest.occurrences, m.id as mapping_id, p.id as product_id, p.code as product_code, p.name as product_name,
                p.active as product_active, m.active as mapping_active, m.source_missing, m.target_missing, m.validation_message, m.import_metadata');
        $orphanMappings = DB::table('dian_sales_product_mappings as m')
            ->leftJoin('products as p', fn ($join) => $join->on('p.id', '=', 'm.product_id')->where('p.company_id', $companyId))
            ->where('m.company_id', $companyId)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dian_sales_inbox_line_items as known')
                ->where('known.company_id', $companyId)->whereColumn('known.source_key', 'm.source_key'))
            ->when(trim((string) $request->input('product_q')) !== '', fn ($q) => $q->where('m.import_metadata', 'like', '%'.trim((string) $request->input('product_q')).'%'))
            ->when($status === 'activa', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($status === 'inactiva', fn ($q) => $q->where('m.active', false)->where('m.source_missing', false)->where('m.target_missing', false))
            ->when($status === 'pendiente', fn ($q) => $q->where(fn ($w) => $w->where('m.source_missing', true)->orWhere('m.target_missing', true)))
            ->when($status === 'origen_inexistente', fn ($q) => $q->where('m.source_missing', true))
            ->when($status === 'destino_inexistente', fn ($q) => $q->where(fn ($w) => $w->where('m.target_missing', true)->orWhereNull('m.product_id')))
            ->selectRaw('0 as id, NULL as line_id, m.source_key, NULL as source_code, NULL as description, 0 as price,
                NULL as tax_scheme, 0 as tax_percent, 0 as occurrences, m.id as mapping_id, p.id as product_id,
                p.code as product_code, p.name as product_name, p.active as product_active, m.active as mapping_active,
                m.source_missing, m.target_missing, m.validation_message, m.import_metadata');

        return DB::query()->fromSub($lines->unionAll($orphanMappings), 'mapping_rows')
            ->orderBy('description')->orderBy('source_key')
            ->paginate($size, ['*'], 'products_page')->withQueryString()->appends(['lista' => 'productos'])
            ->through(function ($row) {
                $metadata = is_array($row->import_metadata) ? $row->import_metadata : (json_decode((string) $row->import_metadata, true) ?: []);
                $source = $metadata['source'] ?? [];
                $sourceCode = $row->source_code ?? $source['code'] ?? null;
                $description = $row->description ?? $source['description'] ?? 'Origen pendiente';
                $candidates = Product::query()->where('active', true)
                    ->where(function ($q) use ($row) {
                        $metadata = is_array($row->import_metadata) ? $row->import_metadata : (json_decode((string) $row->import_metadata, true) ?: []);
                        $source = $metadata['source'] ?? [];
                        $sourceCode = $row->source_code ?? $source['code'] ?? null;
                        $description = $row->description ?? $source['description'] ?? '';
                        if ($sourceCode !== null && trim($sourceCode) !== '') {
                            $q->where('code', trim($sourceCode))->orWhere('name', trim($description));
                        } else {
                            $q->where('name', trim($description));
                        }
                    })->limit(2)->get(['id', 'code', 'name']);
                $candidate = $candidates->count() === 1 ? $candidates->first() : null;

                return [
                    'id' => (int) $row->id, 'line_id' => $row->line_id ? (int) $row->line_id : null,
                    'source_key' => $row->source_key, 'source_code' => $sourceCode, 'description' => $description,
                    'price' => (float) $row->price, 'tax_scheme' => $row->tax_scheme, 'tax_percent' => (float) $row->tax_percent,
                    'occurrences' => (int) $row->occurrences, 'mapping_id' => $row->mapping_id,
                    'product_id' => $row->product_id, 'product_label' => $row->product_id ? "{$row->product_code} - {$row->product_name}" : ($metadata['target']['name'] ?? ''),
                    'product_active' => (bool) $row->product_active,
                    'suggestion' => $candidate ? ['id' => $candidate->id, 'label' => "{$candidate->code} - {$candidate->name}"] : null,
                    'ambiguous' => $candidates->count() > 1,
                    'active' => (bool) $row->mapping_active, 'source_missing' => (bool) $row->source_missing,
                    'target_missing' => (bool) $row->target_missing, 'validation_message' => $row->validation_message,
                ];
            });
    }

    public function save(Request $request): RedirectResponse
    {
        $companyId = CurrentCompany::id();
        $data = $request->validate([
            'line_id' => ['required', 'integer', Rule::exists('dian_sales_inbox_line_items', 'id')->where('company_id', $companyId)],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $companyId)->where('active', true)],
        ]);
        DB::transaction(function () use ($companyId, $data, $request) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            $line = DB::table('dian_sales_inbox_line_items')->where('company_id', $companyId)->find($data['line_id']);
            abort_unless($line, 404);
            $mapping = DianSalesProductMapping::query()->where('source_key', $line->source_key)->lockForUpdate()->first();
            if ($mapping) {
                $mapping->update([
                    'product_id' => $data['product_id'], 'active' => true, 'source_missing' => false,
                    'target_missing' => false, 'validation_message' => null, 'import_metadata' => null,
                    'updated_by' => $request->user()->id,
                ]);
            } else {
                DianSalesProductMapping::create([
                    'source_key' => $line->source_key, 'product_id' => $data['product_id'],
                    'active' => true, 'source_missing' => false, 'target_missing' => false,
                    'updated_by' => $request->user()->id,
                ]);
            }
        });

        return back()->with('success', 'Se guardó el mapeo general de producto.');
    }

    public function destroy(int $id): RedirectResponse
    {
        DB::transaction(function () use ($id) {
            DB::table('companies')->where('id', CurrentCompany::id())->lockForUpdate()->first();
            DianSalesProductMapping::query()->findOrFail($id)->delete();
        });

        return back()->with('success', 'Se eliminó el mapeo general de producto.');
    }
}
