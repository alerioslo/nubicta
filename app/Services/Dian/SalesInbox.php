<?php

namespace App\Services\Dian;

use App\Models\Company;
use App\Models\DianSalesInboxDocument;
use App\Models\DianSupplierMappingRule;
use App\Models\SalesDocument;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use App\Support\SupplierIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class SalesInbox
{
    public function __construct(
        private readonly SupplierInvoiceParser $parser,
        private readonly InboxDirection $direction,
    ) {}

    public function ingest(string $xml, string $source): DianSalesInboxDocument
    {
        $data = $this->parser->parse($xml);
        $companyNit = (string) Company::query()->findOrFail(CurrentCompany::id())->nit;
        if ($this->direction->classify($data, $companyNit) !== 'ventas') {
            throw new RuntimeException('El documento no corresponde a una venta emitida por esta empresa.');
        }
        $key = mb_strtolower(trim((string) $data['cufe']));
        if ($key === '') {
            throw new RuntimeException('El documento no tiene CUFE/CUDE.');
        }
        if (blank($data['number'])) {
            throw new RuntimeException('El documento no tiene número.');
        }
        if (SupplierIdentifier::normalize($data['customer']['nit']) === '') {
            throw new RuntimeException('El documento no identifica al cliente.');
        }

        $matches = SalesDocument::query()->whereRaw('LOWER(cufe) = ?', [$key])->get();
        if ($matches->count() > 1) {
            throw new RuntimeException('Hay varios documentos de venta con el mismo CUFE/CUDE; revisa los duplicados antes de importar.');
        }
        $sale = $matches->first();
        $type = $data['document_class'] === 'FC' ? 'FV' : $data['document_class'];
        if ($sale && ($sale->type !== $type || $sale->status === 'annulled'
            || SupplierIdentifier::normalize($sale->contact?->identification) !== SupplierIdentifier::normalize($data['customer']['nit']))) {
            throw new RuntimeException('El documento de venta con este CUFE/CUDE tiene un cliente, tipo o estado incompatible.');
        }

        $existing = DianSalesInboxDocument::query()->where('cufe', $key)->first();
        if ($existing) {
            $this->reconcile($existing, $type, $data, $sale);
            $this->cacheLines($existing, $data['lines']);

            return $existing;
        }

        $path = 'dian/emitidos/'.CurrentCompany::id().'/'.Str::uuid().'.xml';
        if (! Storage::disk('local')->put($path, $xml)) {
            throw new RuntimeException('No se pudo guardar el XML del documento emitido.');
        }
        try {
            return DB::transaction(function () use ($data, $key, $path, $sale, $source, $type) {
                $document = DianSalesInboxDocument::firstOrCreate(['cufe' => $key], [
                    'document_class' => $type,
                    'related_cufe' => filled($data['related_cufe']) ? mb_strtolower($data['related_cufe']) : null,
                    'number' => $data['number'], 'issue_date' => $data['date'] ?: null,
                    'customer_identification' => SupplierIdentifier::normalize($data['customer']['nit']), 'customer_name' => $data['customer']['name'],
                    'total' => $data['totals']['total'], 'status' => $sale ? 'Causada' : 'Pendiente',
                    'sales_document_id' => $sale?->id, 'xml_path' => $path, 'source' => $source,
                ]);
                if (! $document->wasRecentlyCreated) {
                    $this->reconcile($document, $type, $data, $sale);
                    Storage::disk('local')->delete($path);
                }
                $this->cacheLines($document, $data['lines']);

                return $document;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    private function reconcile(DianSalesInboxDocument $document, string $type, array $data, ?SalesDocument $sale): void
    {
        if ($document->document_class !== $type
            || $document->number !== $data['number']
            || SupplierIdentifier::normalize($document->customer_identification) !== SupplierIdentifier::normalize($data['customer']['nit'])
            || abs((float) $document->total - (float) $data['totals']['total']) > 0.001) {
            throw new RuntimeException('El CUFE/CUDE ya está registrado con datos diferentes; revisa el documento.');
        }
        if ($sale) {
            $document->update(['status' => 'Causada', 'sales_document_id' => $sale->id]);
        }
    }

    private function cacheLines(DianSalesInboxDocument $document, array $lines): void
    {
        $now = now();
        $rows = [];
        foreach ($lines as $index => $line) {
            $code = trim((string) ($line['code'] ?? ''));
            $description = trim((string) ($line['description'] ?? ''));
            if ($code === '' && $description === '') {
                continue;
            }
            $rows[] = [
                'company_id' => $document->company_id, 'dian_sales_inbox_document_id' => $document->id,
                'line_index' => (int) $index, 'source_key' => DianSupplierMappingRule::sourceKey($code, $description),
                'source_code' => $code ?: null, 'description' => $description ?: $code,
                'quantity' => (float) ($line['quantity'] ?? 0), 'price' => (float) ($line['price'] ?? 0),
                'tax_percent' => (float) ($line['tax_percent'] ?? 0), 'tax_scheme' => $line['tax_scheme'] ?? null,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        if ($rows) {
            DB::table('dian_sales_inbox_line_items')->insertOrIgnore($rows);
        }
        app(DianRuleTransferService::class)->reconcileSales(
            (string) $document->customer_identification,
            array_column($rows, 'source_key')
        );
    }
}
