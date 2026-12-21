<?php

namespace Tests\Feature;

use App\Models\DianSalesCustomerPayment;
use App\Models\DianSalesCustomerRule;
use App\Models\DianSalesProductMapping;
use App\Models\DianSupplierMappingRule;
use App\Models\DianSupplierPaymentRule;
use App\Services\Dian\DianRuleTransferService;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DianRuleTransferTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_it_imports_all_rule_kinds_and_activates_them_when_their_sources_are_imported(): void
    {
        $companyId = $this->company();
        $productId = DB::table('products')->insertGetId([
            'company_id' => $companyId, 'code' => 'LOCAL-1', 'name' => 'Producto local',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $accountId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '510501', 'name' => 'Gastos de importación',
            'level' => 5, 'nature' => 'debito', 'transactional' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payment_methods')->insert([
            ['company_id' => $companyId, 'name' => 'Transferencia compra', 'type' => 'CarteraProveedor', 'document_types' => '["FC"]', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $companyId, 'name' => 'Tarjeta venta', 'type' => 'Cartera', 'document_types' => '["FV"]', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $purchaseKey = DianSupplierMappingRule::sourceKey('SKU-1', 'Ítem de compra');
        $salesKey = DianSupplierMappingRule::sourceKey('EXT-1', 'Ítem de venta');
        $payload = [
            'format' => 'dian-rule-map', 'version' => 1,
            'rules' => [
                ['kind' => 'purchase_mapping', 'party' => ['nit' => '900-1', 'name' => 'Proveedor'], 'source' => ['key' => $purchaseKey, 'code' => 'SKU-1', 'description' => 'Ítem de compra'], 'target' => ['type' => 'Producto', 'name' => ' PRODUCTO   LOCAL '], 'active' => true],
                ['kind' => 'purchase_payment', 'party' => ['nit' => '900-1', 'name' => 'Proveedor'], 'source' => null, 'target' => ['type' => 'Forma de pago', 'name' => 'Transferencia compra'], 'active' => true],
                ['kind' => 'sales_product_global', 'party' => null, 'source' => ['key' => $salesKey, 'code' => 'EXT-1', 'description' => 'Ítem de venta'], 'target' => ['type' => 'Producto', 'name' => 'Producto local'], 'active' => true],
                ['kind' => 'sales_customer_mapping', 'party' => ['nit' => '123-4', 'name' => 'Cliente'], 'source' => ['key' => 'default'], 'target' => ['type' => 'Cuenta contable', 'name' => 'Gastos de importación'], 'active' => true],
                ['kind' => 'sales_customer_payment', 'party' => ['nit' => '123-4', 'name' => 'Cliente'], 'source' => null, 'target' => ['type' => 'Forma de pago', 'name' => 'Tarjeta venta'], 'active' => true],
            ],
        ];
        $transfer = app(DianRuleTransferService::class);

        $result = $transfer->import($payload, $companyId);

        $this->assertSame(['created' => 5, 'pending_source' => 5, 'pending_target' => 0, 'preserved' => 0], $result);
        $this->assertSame(0, DianSupplierMappingRule::query()->where('active', true)->count());

        $purchaseDocumentId = DB::table('dian_inbox_documents')->insertGetId([
            'company_id' => $companyId, 'cufe' => 'purchase-cufe', 'kind' => 'Factura electrónica de venta',
            'document_class' => 'FC', 'number' => 'FC-1', 'supplier_nit' => '900-1', 'supplier_name' => 'Proveedor',
            'xml_path' => 'purchase.xml', 'source' => 'archivo', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dian_inbox_line_items')->insert([
            'company_id' => $companyId, 'dian_inbox_document_id' => $purchaseDocumentId, 'line_index' => 0,
            'source_key' => $purchaseKey, 'source_code' => 'SKU-1', 'description' => 'Ítem de compra',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $salesDocumentId = DB::table('dian_sales_inbox_documents')->insertGetId([
            'company_id' => $companyId, 'cufe' => 'sales-cufe', 'document_class' => 'FV', 'number' => 'FV-1',
            'customer_identification' => '1234', 'customer_name' => 'Cliente', 'xml_path' => 'sales.xml',
            'source' => 'archivo', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dian_sales_inbox_line_items')->insert([
            'company_id' => $companyId, 'dian_sales_inbox_document_id' => $salesDocumentId, 'line_index' => 0,
            'source_key' => $salesKey, 'source_code' => 'EXT-1', 'description' => 'Ítem de venta',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $transfer->reconcilePurchase('9001');
        $transfer->reconcileSales('1234', [$salesKey]);

        $this->assertTrue(DianSupplierMappingRule::query()->where('source_key', $purchaseKey)->firstOrFail()->active);
        $this->assertTrue(DianSupplierPaymentRule::query()->firstOrFail()->active);
        $this->assertTrue(DianSalesProductMapping::query()->firstOrFail()->active);
        $this->assertTrue(DianSalesCustomerRule::query()->firstOrFail()->active);
        $this->assertTrue(DianSalesCustomerPayment::query()->firstOrFail()->active);

        $export = $transfer->export($companyId);
        $this->assertSame(5, count($export['rules']));
        $this->assertSame('Producto local', $export['rules'][0]['target']['name']);
        $this->assertArrayNotHasKey('product_id', $export['rules'][0]);

        $payload['rules'][0]['target']['name'] = 'Otro destino';
        $duplicateImport = $transfer->import($payload, $companyId);
        $this->assertSame(5, $duplicateImport['preserved']);
        $this->assertSame($productId, DianSupplierMappingRule::query()->where('source_key', $purchaseKey)->value('product_id'));
        $this->assertSame($accountId, DianSalesCustomerRule::query()->value('account_id'));
    }

    public function test_a_missing_destination_stays_pending_until_a_unique_local_match_exists(): void
    {
        $companyId = $this->company();
        $sourceKey = DianSupplierMappingRule::sourceKey('FUTURE-1', 'Ítem futuro');
        $documentId = DB::table('dian_sales_inbox_documents')->insertGetId([
            'company_id' => $companyId, 'cufe' => 'sales-cufe', 'document_class' => 'FV', 'number' => 'FV-1',
            'customer_identification' => '1234', 'xml_path' => 'sales.xml', 'source' => 'archivo',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dian_sales_inbox_line_items')->insert([
            'company_id' => $companyId, 'dian_sales_inbox_document_id' => $documentId, 'line_index' => 0,
            'source_key' => $sourceKey, 'source_code' => 'FUTURE-1', 'description' => 'Ítem futuro',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $transfer = app(DianRuleTransferService::class);
        $result = $transfer->import([
            'format' => 'dian-rule-map', 'version' => 1,
            'rules' => [[
                'kind' => 'sales_product_global', 'party' => null,
                'source' => ['key' => $sourceKey, 'code' => 'FUTURE-1', 'description' => 'Ítem futuro'],
                'target' => ['type' => 'Producto', 'name' => 'Producto futuro'], 'active' => true,
            ]],
        ], $companyId);
        $rule = DianSalesProductMapping::query()->firstOrFail();

        $this->assertSame(1, $result['pending_target']);
        $this->assertFalse($rule->active);
        $this->assertTrue($rule->target_missing);
        $this->assertStringContainsString('Destino inexistente', $rule->validation_message);

        DB::table('products')->insert([
            ['company_id' => $companyId, 'code' => 'FUTURE-1', 'name' => 'Producto futuro', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $companyId, 'code' => 'FUTURE-2', 'name' => 'Producto futuro', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $transfer->reconcileSales('1234', [$sourceKey]);
        $rule->refresh();
        $this->assertFalse($rule->active);
        $this->assertStringContainsString('más de un destino', $rule->validation_message);

        DB::table('products')->where('company_id', $companyId)->where('code', 'FUTURE-2')->delete();
        $transfer->reconcileSales('1234', [$sourceKey]);

        $rule->refresh();
        $this->assertTrue($rule->active);
        $this->assertFalse($rule->target_missing);
        $this->assertNull($rule->validation_message);
        $this->assertSame('FUTURE-1', DB::table('products')->where('id', $rule->product_id)->value('code'));
    }

    private function company(): int
    {
        $companyId = DB::table('companies')->insertGetId([
            'nit' => '900000001', 'business_name' => 'Empresa de prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
        CurrentCompany::set($companyId);

        return $companyId;
    }
}
