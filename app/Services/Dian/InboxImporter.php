<?php

namespace App\Services\Dian;

use App\Models\Company;
use App\Models\DianInboxDocument;
use App\Models\DianSalesInboxDocument;
use App\Models\User;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class InboxImporter
{
    public function __construct(
        private readonly SupplierInvoiceParser $parser,
        private readonly InboxDirection $direction,
        private readonly SalesInbox $sales,
        private readonly PurchaseInbox $purchases,
    ) {}

    public function ingest(string $xml, string $source, User $user, ?string $expectedKey = null): DianInboxDocument|DianSalesInboxDocument|null
    {
        $companyId = CurrentCompany::id();
        if (! $companyId || (! $user->isSuperadmin() && ! $user->belongsToCompany($companyId))) {
            throw new RuntimeException('El usuario ya no tiene acceso a la empresa.');
        }
        $root = @simplexml_load_string(trim($xml), 'SimpleXMLElement', LIBXML_NONET);
        if ($source === 'archivo' && $root !== false && $root->getName() === 'ApplicationResponse') {
            return null;
        }
        $data = $this->parser->parse($xml);
        if ($expectedKey !== null && strcasecmp(trim((string) $data['cufe']), trim($expectedKey)) !== 0) {
            throw new RuntimeException('El CUFE/CUDE del XML no coincide con el solicitado a la DIAN.');
        }
        $company = Company::query()->findOrFail($companyId);
        $direction = $this->direction->classify($data, (string) $company->nit);
        if (! $user->can($direction.'.crear')) {
            throw new RuntimeException("No tienes permiso para importar documentos de {$direction}.");
        }
        if ($direction === 'ventas' && (! Schema::hasTable('dian_sales_inbox_documents') || ! Schema::hasTable('dian_sales_inbox_line_items'))) {
            throw new RuntimeException('La importación de ventas requiere ejecutar las migraciones pendientes.');
        }

        return $direction === 'ventas'
            ? $this->sales->ingest($xml, $source)
            : $this->purchases->ingest($xml, $source);
    }
}
