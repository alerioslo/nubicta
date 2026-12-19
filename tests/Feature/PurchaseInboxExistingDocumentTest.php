<?php

namespace Tests\Feature;

use App\Services\Purchases\InvoiceProductMatcher;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PurchaseInboxExistingDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_import_matches_an_existing_support_document_by_its_cuds(): void
    {
        $companyId = $this->createCompany();
        CurrentCompany::set($companyId);
        Storage::fake('local');
        $cuds = str_repeat('a', 96);
        $purchaseId = $this->createSupportDocument($companyId, $cuds);

        $document = $this->inbox()->ingest($this->xml($cuds), 'listado');

        $this->assertSame('Causada', $document->status);
        $this->assertSame($purchaseId, $document->purchase_document_id);
    }

    public function test_reimport_links_a_previously_pending_entry_to_its_matching_support_document(): void
    {
        $companyId = $this->createCompany();
        CurrentCompany::set($companyId);
        Storage::fake('local');
        $cuds = str_repeat('b', 96);
        $inbox = $this->inbox();
        $xml = $this->xml($cuds);

        $document = $inbox->ingest($xml, 'listado');
        $this->assertSame('Pendiente', $document->status);

        $purchaseId = $this->createSupportDocument($companyId, $cuds);
        $inbox->ingest($xml, 'listado');

        $document->refresh();
        $this->assertSame('Causada', $document->status);
        $this->assertSame($purchaseId, $document->purchase_document_id);
    }

    private function inbox(): PurchaseInbox
    {
        return new PurchaseInbox(new SupplierInvoiceParser, new InvoiceProductMatcher);
    }

    private function createCompany(): int
    {
        return DB::table('companies')->insertGetId([
            'nit' => '900000001', 'business_name' => 'Empresa de prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createSupportDocument(int $companyId, string $cuds): int
    {
        $contactId = DB::table('contacts')->insertGetId([
            'company_id' => $companyId, 'identification' => '1000000001', 'name' => 'Proveedor de prueba',
            'is_supplier' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('purchase_documents')->insertGetId([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'DS', 'number' => 42,
            'name' => 'DS-42', 'date' => '2026-12-01', 'supplier_number' => 'OTRA-FACTURA',
            'cuds' => $cuds, 'status' => 'issued', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function xml(string $cuds): string
    {
        return <<<XML
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
  <cbc:ID>DS-999</cbc:ID>
  <cbc:UUID schemeName="CUDS-SHA384">{$cuds}</cbc:UUID>
  <cbc:IssueDate>2026-12-01</cbc:IssueDate>
  <cbc:InvoiceTypeCode>05</cbc:InvoiceTypeCode>
  <cac:AccountingSupplierParty>
    <cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>Proveedor de prueba</cbc:RegistrationName><cbc:CompanyID>1000000001</cbc:CompanyID></cac:PartyTaxScheme></cac:Party>
  </cac:AccountingSupplierParty>
  <cac:AccountingCustomerParty>
    <cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>Empresa de prueba</cbc:RegistrationName><cbc:CompanyID>900000001</cbc:CompanyID></cac:PartyTaxScheme></cac:Party>
  </cac:AccountingCustomerParty>
  <cac:LegalMonetaryTotal><cbc:PayableAmount currencyID="COP">1000.00</cbc:PayableAmount></cac:LegalMonetaryTotal>
</Invoice>
XML;
    }
}
