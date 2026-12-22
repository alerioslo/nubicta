<?php

namespace App\Http\Controllers\Purchases;

use App\Http\Controllers\Controller;
use App\Jobs\CauseDianMassDocument;
use App\Jobs\ImportDianInboxKey;
use App\Jobs\PreprocessDianMassDocument;
use App\Models\DianInboxDocument;
use App\Models\DianInboxSync;
use App\Models\DianMassCausationRun;
use App\Models\DianMassCausationRunDocument;
use App\Models\DianSalesInboxDocument;
use App\Models\DianSalesMassRun;
use App\Models\PurchaseDocument;
use App\Models\SalesDocument;
use App\Services\Documents\DocumentLocator;
use App\Services\Dian\InboxImporter;
use App\Services\Dian\SalesInboxQuery;
use App\Services\Dian\SalesCausation;
use App\Services\Purchases\DianKeyListParser;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use App\Support\SupplierIdentifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Bandeja DIAN > Causacion automatica DIAN: facturas recibidas de proveedores pendientes de causar. */
class DianInboxController extends Controller
{
    public const STATUSES = [
        'Pendiente' => 'Pendientes por causar', 'Manual' => 'Pendientes causación manual',
        'PendienteNoExcluido' => 'Pendientes no excluidos de masiva',
        'Listo' => 'Listos para causación masiva',
        'Excluido' => 'Excluidos de masiva',
        'Causada' => 'Causada', 'CausadaMasiva' => 'Causada/Masiva',
    ];

    public function index(Request $request): Response
    {
        $tab = $request->input('pestana', $request->user()->can('compras.ver') ? 'compras' : 'ventas');
        abort_unless(in_array($tab, ['compras', 'ventas'], true), 404);
        if ($tab === 'ventas') {
            abort_unless($request->user()->can('ventas.ver'), 403);

            return $this->salesIndex($request);
        }
        abort_unless($request->user()->can('compras.ver'), 403);
        $status = $request->input('estado', 'Pendiente');
        if ($status === null || $status === '') {
            $status = 'Todos';
        }
        $filters = [
            'q' => $request->input('q', ''), 'estado' => $status,
            'desde' => $request->input('desde', ''), 'hasta' => $request->input('hasta', ''),
        ];
        $docs = $this->filteredDocuments($filters)
            ->orderByDesc('issue_date')->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 10))->withQueryString();
        $purchases = PurchaseDocument::query()->whereIn('id', $docs->pluck('purchase_document_id')->filter())->get()->keyBy('id');
        $syncs = DianInboxSync::query()->latest('id')->limit(50)->get();
        $inbox = app(PurchaseInbox::class);

        return Inertia::render('Purchases/DianInbox', [
            'tab' => 'compras', 'canViewPurchases' => true, 'canViewSales' => $request->user()->can('ventas.ver'),
            'canUploadList' => $request->user()->can('compras.crear') || $request->user()->can('ventas.crear'),
            'docs' => $docs->through(fn (DianInboxDocument $d) => [
                'id' => $d->id, 'date' => $d->issue_date?->translatedFormat('j M Y'), 'number' => $d->number, 'kind' => $d->kind,
                'supplier' => $d->supplier_name, 'nit' => $d->supplier_nit, 'total' => (float) $d->total,
                'status' => $this->statusLabel($d), 'causada' => $d->status === 'Causada',
                'purchase' => ($p = $purchases[$d->purchase_document_id] ?? null) ? ['name' => $p->name, 'url' => DocumentLocator::url($p)] : null,
                'cufe' => $d->cufe,
                'canCause' => $canCause = $inbox->canCause($d),
                'massExcluded' => $d->mass_excluded, 'massReady' => (bool) $d->mass_ready_at,
                'massExclusionReason' => $d->mass_exclusion_reason,
                'causeUrl' => $d->document_class === 'FC'
                    ? '/compras/importar-xml?bandeja='.$d->id
                    : (PurchaseInbox::formPath($d) ? PurchaseInbox::formPath($d).'?bandeja='.$d->id : null),
                'waitingForBase' => $d->status === 'Pendiente'
                    && in_array($d->document_class, ['NC', 'ND', 'NA'], true) && ! $canCause,
            ]),
            'filters' => $filters,
            'statuses' => self::STATUSES,
            'massRuns' => DianMassCausationRun::query()->latest('id')->limit(5)->get()->map(fn (DianMassCausationRun $run) => [
                'id' => $run->id, 'kind' => $run->kind, 'status' => $run->status, 'total' => $run->total,
                'processed' => $run->processed, 'ready' => $run->ready, 'caused' => $run->caused,
                'excluded' => $run->excluded, 'errors' => $run->errors, 'observations' => $run->observations,
            ]),
            'canManage' => $request->user()->can('compras.crear'),
            'uploadResults' => $request->session()->get('dian_upload_results', []),
            'syncs' => $syncs->map(fn (DianInboxSync $s) => [
                'date' => $s->created_at->setTimezone('America/Bogota')->format('d/m/Y h:i a'), 'status' => $s->status,
                'received' => $s->received, 'total' => $s->total, 'processed' => $s->processed, 'errors' => $s->errors,
                'observations' => $s->observations,
            ]),
            'lastSync' => $syncs->first() ? ['status' => $s = $syncs->first()->status, 'date' => $syncs->first()->created_at->setTimezone('America/Bogota')->format('d/m/Y h:i a')] : null,
        ]);
    }

    private function salesIndex(Request $request): Response
    {
        abort_unless(Schema::hasTable('dian_sales_inbox_documents'), 503, 'La bandeja de ventas requiere ejecutar las migraciones pendientes.');
        $ready = SalesCausation::available();
        $status = $request->input('estado', 'Pendiente') ?: 'Todos';
        if (! $ready && ! in_array($status, ['Pendiente', 'Causada', 'Todos'], true)) {
            $status = 'Pendiente';
        }
        $filters = [
            'q' => $request->input('q', ''), 'estado' => $status,
            'desde' => $request->input('desde', ''), 'hasta' => $request->input('hasta', ''),
        ];
        $docs = ($ready
            ? app(SalesInboxQuery::class)->filtered($filters)
            : DianSalesInboxDocument::query()
                ->when($filters['q'], fn ($q, $term) => $q->where(fn ($w) => $w
                    ->where('customer_name', 'like', "%$term%")->orWhere('customer_identification', 'like', "$term%")
                    ->orWhere('cufe', 'like', "%$term%")->orWhere('number', 'like', "%$term%")))
                ->when($filters['desde'], fn ($q, $date) => $q->whereDate('issue_date', '>=', $date))
                ->when($filters['hasta'], fn ($q, $date) => $q->whereDate('issue_date', '<=', $date))
                ->when(in_array($status, ['Pendiente', 'Causada'], true), fn ($q) => $q->where('status', $status)))
            ->orderByDesc('issue_date')->orderByDesc('number')->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 10))->withQueryString();
        $sales = SalesDocument::query()->whereIn('id', $docs->pluck('sales_document_id')->filter())->get()->keyBy('id');
        $syncs = DianInboxSync::query()
            ->when(! $request->user()->can('compras.ver'), fn ($q) => $q->where('user_id', $request->user()->id))
            ->latest('id')->limit(50)->get();

        return Inertia::render('Purchases/DianInbox', [
            'tab' => 'ventas', 'canViewPurchases' => $request->user()->can('compras.ver'), 'canViewSales' => true,
            'docs' => $docs->through(fn (DianSalesInboxDocument $d) => [
                'id' => $d->id, 'date' => $d->issue_date?->translatedFormat('j M Y'), 'number' => $d->number,
                'kind' => SalesDocument::TYPES[$d->document_class] ?? $d->document_class,
                'supplier' => $d->customer_name, 'nit' => $d->customer_identification, 'total' => (float) $d->total,
                'status' => $d->status === 'Causada' ? ($ready && $d->causation_mode === 'masiva' ? 'Causada/Masiva' : 'Causada')
                    : ($ready && $d->mass_ready_at ? 'Listo para causación masiva' : 'Pendiente'),
                'causada' => $d->status === 'Causada',
                'purchase' => ($s = $sales[$d->sales_document_id] ?? null) ? ['name' => $s->name, 'url' => DocumentLocator::url($s)] : null,
                'cufe' => $d->cufe, 'canCause' => $ready && $d->status === 'Pendiente',
                'causeUrl' => "/bandeja-dian/ventas/{$d->id}/causar", 'waitingForBase' => false,
                'massExcluded' => $ready && $d->mass_excluded, 'massReady' => $ready && (bool) $d->mass_ready_at,
                'massExclusionReason' => $ready ? $d->mass_message : null,
                'massMessage' => $ready ? $d->mass_message : null,
            ]),
            'filters' => $filters, 'statuses' => $ready ? self::STATUSES : ['Pendiente' => 'Pendientes por causar', 'Causada' => 'Causada'],
            'massRuns' => $ready ? DianSalesMassRun::query()->latest('id')->limit(5)->get()->map(fn (DianSalesMassRun $run) => [
                'id' => $run->id, 'kind' => $run->kind, 'status' => $run->status, 'total' => $run->total,
                'processed' => $run->processed, 'ready' => $run->ready, 'caused' => $run->caused,
                'excluded' => $run->skipped, 'errors' => $run->errors, 'observations' => $run->observations,
            ]) : [],
            'canManage' => $request->user()->can('ventas.crear'), 'salesCausationReady' => $ready,
            'canUploadList' => $request->user()->can('compras.crear') || $request->user()->can('ventas.crear'),
            'uploadResults' => $request->session()->get('dian_upload_results', []),
            'syncs' => $syncs->map(fn (DianInboxSync $s) => [
                'date' => $s->created_at->setTimezone('America/Bogota')->format('d/m/Y h:i a'), 'status' => $s->status,
                'received' => $s->received, 'total' => $s->total, 'processed' => $s->processed, 'errors' => $s->errors,
                'observations' => $s->observations,
            ]),
            'lastSync' => $syncs->first() ? ['status' => $syncs->first()->status, 'date' => $syncs->first()->created_at->setTimezone('America/Bogota')->format('d/m/Y h:i a')] : null,
        ]);
    }

    public function preprocessMass(Request $request): RedirectResponse
    {
        $filters = $this->validatedFilters($request);
        abort_unless(in_array($filters['estado'] ?? 'Pendiente', ['Pendiente', 'Manual'], true), 422, 'Selecciona Pendientes por causar o Pendientes causación manual antes de preprocesar.');
        $documents = $this->filteredDocuments([...$filters, 'estado' => 'Manual'])->get(['id', 'mass_excluded']);

        return $this->dispatchMassRun('preprocesamiento', $filters, $documents);
    }

    public function causeMass(Request $request): RedirectResponse
    {
        $filters = $this->validatedFilters($request);
        abort_unless(($filters['estado'] ?? '') === 'Listo', 422, 'Selecciona Listos para causación masiva antes de iniciar la causación.');
        $documents = $this->filteredDocuments($filters)->whereNotNull('mass_ready_at')->where('mass_excluded', false)->get(['id']);

        return $this->dispatchMassRun('causacion', $filters, $documents);
    }

    public function excludeFromMass(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'excluded' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $excluded = (bool) $data['excluded'];
        DB::transaction(function () use ($id, $excluded, $data) {
            $document = DianInboxDocument::query()->where('status', 'Pendiente')->lockForUpdate()->findOrFail($id);
            $supplierNit = SupplierIdentifier::normalize($document->supplier_nit);
            if ($supplierNit === '') {
                throw ValidationException::withMessages([
                    'excluded' => 'No es posible identificar al proveedor del documento para actualizar sus documentos.',
                ]);
            }

            $documentIds = DianInboxDocument::query()
                ->where('company_id', $document->company_id)->where('status', 'Pendiente')
                ->where('mass_excluded', ! $excluded)->whereNotNull('supplier_nit')
                ->get(['id', 'supplier_nit'])
                ->filter(fn (DianInboxDocument $candidate) => SupplierIdentifier::normalize($candidate->supplier_nit) === $supplierNit)
                ->pluck('id');
            foreach ($documentIds->chunk(500) as $ids) {
                DianInboxDocument::query()->where('company_id', $document->company_id)
                    ->where('status', 'Pendiente')->where('mass_excluded', ! $excluded)
                    ->whereKey($ids->all())->update([
                        'mass_excluded' => $excluded,
                        'mass_exclusion_reason' => $excluded ? ($data['reason'] ?? null) : null,
                        'mass_excluded_by' => $excluded ? Auth::id() : null,
                        'mass_excluded_at' => $excluded ? now() : null,
                        'mass_ready_at' => null,
                    ]);
            }
        });

        return back()->with('success', $excluded
            ? 'Se excluyeron de la causación masiva los documentos pendientes del proveedor.'
            : 'Se incluyeron los documentos pendientes del proveedor. Vuelve a preprocesarlos para habilitar la causación masiva.');
    }

    private function dispatchMassRun(string $kind, array $filters, $documents): RedirectResponse
    {
        $companyId = (int) CurrentCompany::id();
        $userId = Auth::id();
        $run = DB::transaction(function () use ($kind, $filters, $documents, $companyId, $userId) {
            $run = DianMassCausationRun::query()->create([
                'company_id' => $companyId, 'user_id' => $userId, 'kind' => $kind, 'status' => 'En cola',
                'filters' => $filters, 'total' => $documents->count(),
            ]);
            if ($documents->isNotEmpty()) {
                DianMassCausationRunDocument::query()->insert($documents->map(fn ($doc) => [
                    'company_id' => $companyId, 'run_id' => $run->id, 'dian_inbox_document_id' => $doc->id,
                    'status' => 'En cola', 'created_at' => now(), 'updated_at' => now(),
                ])->all());
            } else {
                $run->update(['status' => 'Completada', 'completed_at' => now(), 'observations' => 'No hay documentos que coincidan con los filtros.']);
            }

            return $run;
        });

        if ($documents->isEmpty()) {
            return back()->with('success', 'No hay documentos que coincidan con los filtros seleccionados.');
        }

        try {
            $runDocs = $run->documents()->orderBy('id')->get(['id', 'dian_inbox_document_id'])->keyBy('dian_inbox_document_id');
            $jobs = $documents->map(fn ($doc) => $kind === 'preprocesamiento'
                ? new PreprocessDianMassDocument($companyId, $run->id, $runDocs[$doc->id]->id, (int) $doc->id, $userId)
                : new CauseDianMassDocument($companyId, $run->id, $runDocs[$doc->id]->id, (int) $doc->id, $userId))->all();
            Bus::batch($jobs)->name("Causación DIAN {$kind} {$run->id}")->allowFailures()->dispatch();
        } catch (Throwable $e) {
            report($e);
            $run->update(['status' => 'Fallida', 'completed_at' => now(), 'errors' => $run->total, 'observations' => mb_substr($e->getMessage(), 0, 1000)]);

            return back()->with('error', 'No fue posible encolar el proceso de causación masiva.');
        }

        return back()->with('success', $kind === 'preprocesamiento'
            ? "Se inició el preprocesamiento de {$run->total} documentos."
            : "Se inició la causación masiva de {$run->total} documentos listos.");
    }

    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'estado' => ['nullable', 'string', 'in:Pendiente,Manual,PendienteNoExcluido,Listo,Excluido,Causada,CausadaMasiva'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
    }

    private function filteredDocuments(array $filters)
    {
        $status = $filters['estado'] ?? 'Pendiente';

        return DianInboxDocument::query()
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('supplier_name', 'like', "%$term%")->orWhere('supplier_nit', 'like', "$term%")
                ->orWhere('cufe', 'like', "%$term%")->orWhere('number', 'like', "%$term%")))
            ->when($filters['desde'] ?? null, fn ($q, $date) => $q->whereDate('issue_date', '>=', $date))
            ->when($filters['hasta'] ?? null, fn ($q, $date) => $q->whereDate('issue_date', '<=', $date))
            ->when($status === 'Pendiente', fn ($q) => $q->where('status', 'Pendiente'))
            ->when($status === 'PendienteNoExcluido', fn ($q) => $q->where('status', 'Pendiente')->where('mass_excluded', false))
            ->when($status === 'Manual', fn ($q) => $q->where('status', 'Pendiente')->whereNull('mass_ready_at'))
            ->when($status === 'Listo', fn ($q) => $q->where('status', 'Pendiente')->whereNotNull('mass_ready_at')->where('mass_excluded', false))
            ->when($status === 'Excluido', fn ($q) => $q->where('status', 'Pendiente')->where('mass_excluded', true))
            ->when($status === 'Causada', fn ($q) => $q->where('status', 'Causada')->where(fn ($w) => $w->whereNull('causation_mode')->orWhere('causation_mode', 'manual')))
            ->when($status === 'CausadaMasiva', fn ($q) => $q->where('status', 'Causada')->where('causation_mode', 'masiva'));
    }

    private function statusLabel(DianInboxDocument $document): string
    {
        if ($document->status === 'Causada') {
            return $document->causation_mode === 'masiva' ? 'Causada/Masiva' : 'Causada';
        }

        return $document->mass_ready_at ? self::STATUSES['Listo'] : (self::STATUSES[$document->status] ?? $document->status);
    }

    public function uploadList(Request $request, DianKeyListParser $parser): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:xls,xlsx']], [
            'file.required' => 'Selecciona el archivo Excel de la DIAN.',
            'file.max' => 'El archivo Excel no puede superar 10 MB.',
            'file.mimes' => 'El archivo debe ser un Excel .xls o .xlsx.',
        ]);
        try {
            $keys = $parser->parse($request->file('file')->getRealPath());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $sync = DianInboxSync::create([
            'user_id' => Auth::id(), 'status' => 'En cola', 'total' => count($keys), 'observations' => 'El listado se procesará en segundo plano.',
        ]);
        $sync->items()->createMany(array_map(fn (string $key) => ['company_id' => $sync->company_id, 'cufe' => $key], $keys));
        $items = $sync->items()->get(['id']);

        try {
            Bus::batch($items->map(fn ($item) => new ImportDianInboxKey((int) $sync->company_id, (int) $item->id))->all())
                ->name("Importación DIAN {$sync->id}")
                ->allowFailures()
                ->dispatch();
        } catch (Throwable $e) {
            report($e);
            $sync->update(['status' => 'Fallida', 'errors' => count($keys), 'processed' => count($keys), 'observations' => 'No fue posible encolar el listado: '.mb_substr($e->getMessage(), 0, 850)]);

            return back()->with('error', 'No fue posible encolar el listado para su procesamiento.');
        }

        return back()->with('success', 'Se cargó el listado. Se consultarán '.count($keys).' CUFE/CUDE en segundo plano.');
    }

    public function uploadDocument(Request $request, SupplierInvoiceParser $parser, InboxImporter $importer): RedirectResponse
    {
        abort_unless($request->user()->can('compras.crear') || $request->user()->can('ventas.crear'), 403);
        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:xml,zip']], [
            'file.required' => 'Selecciona un archivo XML o ZIP.',
            'file.max' => 'El archivo no puede superar 10 MB.',
            'file.mimes' => 'El archivo debe ser un XML o ZIP.',
        ]);
        $file = $request->file('file');
        $binary = $file->get();
        try {
            $xmls = strtolower($file->getClientOriginalExtension()) === 'zip'
                ? $parser->xmlsFromZip($binary)
                : [$binary];
            if ($xmls === []) {
                throw new \RuntimeException('El ZIP no contiene archivos XML.');
            }
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $results = [];
        foreach ($xmls as $index => $xml) {
            try {
                $document = $importer->ingest($xml, 'archivo', $request->user());
                $results[] = [
                    'item' => $index + 1,
                    'message' => $document
                        ? ($document instanceof DianSalesInboxDocument ? 'Ventas: ' : 'Compras: ').$document->number.' procesado.'
                        : 'Documento omitido: ya estaba registrado o no es aplicable.',
                    'error' => false,
                ];
            } catch (Throwable $e) {
                report($e);
                $message = $e instanceof \RuntimeException && ! $e instanceof \Illuminate\Database\QueryException
                    ? mb_substr($e->getMessage(), 0, 500)
                    : 'No fue posible procesar este XML; revisa el registro de errores.';
                $results[] = ['item' => $index + 1, 'message' => $message, 'error' => true];
            }
        }

        return back()->with('dian_upload_results', $results);
    }

    public function sync(Request $request, PurchaseInbox $inbox, DianKeyListParser $parser): RedirectResponse
    {
        if ($request->hasFile('file') || $request->files->has('file')) {
            abort_unless($request->user()->can('compras.crear') || $request->user()->can('ventas.crear'), 403);

            return $this->uploadList($request, $parser);
        }
        abort_unless($request->user()->can('compras.crear'), 403);
        $log = $inbox->sync();

        return $log->status === 'Exitosa'
            ? back()->with('success', $log->received ? "Se recibieron {$log->received} documentos nuevos." : 'No hay documentos nuevos en el buzón de recepción.')
            : back()->with('error', 'Sincronización fallida: '.$log->observations);
    }

    public function xml(int $id): StreamedResponse
    {
        $doc = DianInboxDocument::query()->findOrFail($id);

        return Storage::disk('local')->download($doc->xml_path, "{$doc->number}.xml");
    }

    public function salesXml(int $id): StreamedResponse
    {
        $doc = DianSalesInboxDocument::query()->findOrFail($id);

        return Storage::disk('local')->download($doc->xml_path, "{$doc->number}.xml");
    }
}
