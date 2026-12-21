<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessDianSalesMassDocument;
use App\Models\DianSalesInboxDocument;
use App\Models\DianSalesMassRun;
use App\Models\DianSalesMassRunDocument;
use App\Services\Dian\SalesInboxQuery;
use App\Services\Dian\SalesCausation;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class DianSalesMassController extends Controller
{
    public function preprocess(Request $request, SalesInboxQuery $query): RedirectResponse
    {
        abort_unless(SalesCausation::available(), 503, 'La causación de ventas requiere ejecutar las migraciones pendientes.');
        $filters = $this->filters($request);
        abort_unless(in_array($filters['estado'] ?? 'Pendiente', ['Pendiente', 'Manual'], true), 422);
        $documents = $query->filtered([...$filters, 'estado' => 'Manual'])->get(['id']);

        return $this->dispatch($request, 'preprocesamiento', $documents);
    }

    public function cause(Request $request, SalesInboxQuery $query): RedirectResponse
    {
        abort_unless(SalesCausation::available(), 503, 'La causación de ventas requiere ejecutar las migraciones pendientes.');
        $filters = $this->filters($request);
        abort_unless(($filters['estado'] ?? '') === 'Listo', 422);
        $documents = $query->filtered($filters)->get(['id']);

        return $this->dispatch($request, 'causacion', $documents);
    }

    public function exclude(Request $request, int $id): RedirectResponse
    {
        abort_unless(SalesCausation::available(), 503, 'La causación de ventas requiere ejecutar las migraciones pendientes.');
        $data = $request->validate(['excluded' => ['required', 'boolean']]);
        DB::transaction(function () use ($id, $data) {
            $document = DianSalesInboxDocument::query()->where('status', 'Pendiente')->lockForUpdate()->findOrFail($id);
            $document->update([
                'mass_excluded' => (bool) $data['excluded'], 'mass_ready_at' => null,
                'mass_message' => $data['excluded'] ? 'Excluido de causación masiva.' : null,
            ]);
        });

        return back()->with('success', $data['excluded']
            ? 'Se excluyó el documento de la causación masiva.'
            : 'Se incluyó el documento. Vuelve a preprocesarlo.');
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'estado' => ['nullable', 'string', 'in:Pendiente,Manual,Listo'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
    }

    private function dispatch(Request $request, string $kind, $documents): RedirectResponse
    {
        $companyId = (int) CurrentCompany::id();
        $run = DB::transaction(function () use ($request, $companyId, $kind, $documents) {
            $run = DianSalesMassRun::create([
                'company_id' => $companyId, 'user_id' => $request->user()->id,
                'kind' => $kind, 'total' => $documents->count(),
                'status' => $documents->isEmpty() ? 'Completada' : 'En cola',
                'completed_at' => $documents->isEmpty() ? now() : null,
                'observations' => $documents->isEmpty() ? 'No hay documentos con estos filtros.' : null,
            ]);
            if ($documents->isNotEmpty()) {
                foreach ($documents->chunk(500) as $chunk) {
                    DianSalesMassRunDocument::query()->insert($chunk->map(fn ($doc) => [
                        'company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $doc->id,
                        'status' => 'En cola', 'created_at' => now(), 'updated_at' => now(),
                    ])->all());
                }
            }

            return $run;
        });
        if ($documents->isEmpty()) {
            return back()->with('success', 'No hay documentos que coincidan con los filtros.');
        }
        try {
            $jobs = $run->documents()->orderBy('id')->get(['id'])->map(
                fn ($item) => new ProcessDianSalesMassDocument($companyId, $run->id, $item->id)
            )->all();
            Bus::batch($jobs)->name("Causación ventas DIAN {$kind} {$run->id}")->allowFailures()->dispatch();
        } catch (Throwable $e) {
            report($e);
            $run->update(['status' => 'Fallida', 'errors' => $run->total, 'completed_at' => now(), 'observations' => 'No fue posible encolar el proceso; revisa el registro de errores.']);

            return back()->with('error', 'No fue posible encolar el proceso de ventas.');
        }

        return back()->with('success', "Se inició el proceso de {$run->total} documentos de venta.");
    }
}
