<?php

namespace Tests\Feature;

use App\Models\DianInboxDocument;
use App\Services\Purchases\InvoiceProductMatcher;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PurchaseInboxUnreferencedNoteTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_unreferenced_credit_and_adjustment_notes_can_be_imported_and_caused(): void
    {
        $companyId = $this->createCompany();
        CurrentCompany::set($companyId);
        Storage::fake('local');
        $this->createSupplier($companyId);
        $inbox = $this->inbox();

        foreach (['91', '95'] as $index => $typeCode) {
            $document = $inbox->ingest($this->xml("NOTE-{$index}", str_repeat((string) ($index + 1), 96), $typeCode), 'listado');

            $this->assertNotNull($document);
            $this->assertNull($document->related_cufe);
            $this->assertTrue($inbox->canCause($document));
            $this->assertNull($inbox->initial($document)['related_id']);
        }
    }

    public function test_a_note_with_a_reference_waits_until_its_base_is_caused(): void
    {
        $companyId = $this->createCompany();
        CurrentCompany::set($companyId);
        Storage::fake('local');
        $contactId = $this->createSupplier($companyId);
        $inbox = $this->inbox();
        $baseCufe = str_repeat('a', 96);
        $base = DianInboxDocument::query()->create([
            'cufe' => $baseCufe, 'kind' => 'Documento soporte', 'document_class' => 'DS',
            'number' => 'DS-1', 'status' => 'Pendiente', 'xml_path' => 'base.xml', 'source' => 'listado',
        ]);
        $note = $inbox->ingest($this->xml('NA-1', str_repeat('b', 96), '95', $baseCufe), 'listado');

        $this->assertFalse($inbox->canCause($note));

        $purchaseId = DB::table('purchase_documents')->insertGetId([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'DS', 'number' => 1,
            'name' => 'DS-1', 'date' => '2026-12-01', 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $base->update(['status' => 'Causada', 'purchase_document_id' => $purchaseId]);

        $this->assertTrue($inbox->canCause($note));
    }

    public function test_reimport_keeps_an_unreferenced_note_that_was_already_caused(): void
    {
        $companyId = $this->createCompany();
        CurrentCompany::set($companyId);
        Storage::fake('local');
        $contactId = $this->createSupplier($companyId);
        $inbox = $this->inbox();
        $xml = $this->xml('NA-2', str_repeat('c', 96), '95');
        $note = $inbox->ingest($xml, 'listado');
        $purchaseId = DB::table('purchase_documents')->insertGetId([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'NA', 'number' => 2,
            'name' => 'NA-2', 'date' => '2026-12-01', 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $note->update(['status' => 'Causada', 'purchase_document_id' => $purchaseId]);

        $inbox->ingest($xml, 'listado');

        $this->assertSame('Causada', $note->fresh()->status);
        $this->assertSame($purchaseId, $note->fresh()->purchase_document_id);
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

    private function createSupplier(int $companyId): int
    {
        return DB::table('contacts')->insertGetId([
            'company_id' => $companyId, 'identification' => '1000000001', 'name' => 'Proveedor de prueba',
            'is_supplier' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function xml(string $number, string $cufe, string $typeCode, ?string $relatedCufe = null): string
    {
        $reference = $relatedCufe
            ? "<cac:BillingReference><cac:InvoiceDocumentReference><cbc:UUID>{$relatedCufe}</cbc:UUID></cac:InvoiceDocumentReference></cac:BillingReference>"
            : '';

        return <<<XML
<CreditNote xmlns="urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
  <cbc:ID>{$number}</cbc:ID>
  <cbc:UUID schemeName="CUDE-SHA384">{$cufe}</cbc:UUID>
  <cbc:IssueDate>2026-12-01</cbc:IssueDate>
  <cbc:CreditNoteTypeCode>{$typeCode}</cbc:CreditNoteTypeCode>
  {$reference}
  <cac:AccountingSupplierParty>
    <cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>Proveedor de prueba</cbc:RegistrationName><cbc:CompanyID>1000000001</cbc:CompanyID></cac:PartyTaxScheme></cac:Party>
  </cac:AccountingSupplierParty>
  <cac:AccountingCustomerParty>
    <cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>Empresa de prueba</cbc:RegistrationName><cbc:CompanyID>900000001</cbc:CompanyID></cac:PartyTaxScheme></cac:Party>
  </cac:AccountingCustomerParty>
  <cac:LegalMonetaryTotal><cbc:PayableAmount currencyID="COP">1000.00</cbc:PayableAmount></cac:LegalMonetaryTotal>
</CreditNote>
XML;
    }
}
