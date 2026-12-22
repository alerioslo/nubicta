<?php

namespace Tests\Feature;

use App\Http\Controllers\Purchases\DianInboxController;
use App\Http\Controllers\Purchases\DianSupplierMappingController;
use App\Http\Controllers\Inventory\ProductController;
use App\Http\Controllers\Sales\DianProductMappingController;
use App\Http\Controllers\Sales\DianCustomerRuleController;
use App\Models\User;
use App\Models\DianSalesCustomerPayment;
use App\Models\DianSalesCustomerRule;
use App\Models\DianSalesProductMapping;
use App\Models\DianSalesMassRun;
use App\Models\DianSalesMassRunDocument;
use App\Jobs\ProcessDianSalesMassDocument;
use App\Services\Dian\InboxDirection;
use App\Services\Dian\InboxImporter;
use App\Services\Dian\SalesInbox;
use App\Services\Dian\SalesInboxQuery;
use App\Services\Dian\SalesProductResolver;
use App\Services\Dian\SalesCausation;
use App\Services\Dian\SalesDocumentVerification;
use App\Services\Documents\Numbering;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class DianSalesInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_mass_run_migration_compiles_mysql_identifiers_within_the_limit(): void
    {
        $connection = new MySqlConnection(fn () => throw new RuntimeException('Unexpected database connection'), 'test');
        $connection->useDefaultSchemaGrammar();
        $statements = [];
        Schema::shouldReceive('create')->twice()->andReturnUsing(function ($table, $callback) use ($connection, &$statements) {
            $blueprint = new Blueprint($connection, $table);
            $blueprint->create();
            $callback($blueprint);
            array_push($statements, ...$blueprint->toSql());
        });

        $migration = require database_path('migrations/2026_12_19_130004_create_dian_sales_mass_runs.php');
        $migration->up();
        $sql = implode("\n", $statements);
        $this->assertStringContainsString('constraint `dian_sales_mass_run_inbox_fk` foreign key (`dian_sales_inbox_document_id`) references `dian_sales_inbox_documents` (`id`) on delete cascade', $sql);
        preg_match_all('/(?:constraint|(?:unique )?index) `([^`]+)`/i', $sql, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $identifier) {
            $this->assertLessThanOrEqual(64, strlen($identifier), $identifier);
        }
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_it_imports_emitted_invoices_only_once_and_caches_their_lines(): void
    {
        $this->company();
        Storage::fake('local');
        $inbox = app(SalesInbox::class);
        $xml = $this->invoice(str_repeat('a', 96));

        $first = $inbox->ingest($xml, 'listado');
        $again = $inbox->ingest($xml, 'archivo');

        $this->assertSame($first->id, $again->id);
        $this->assertSame('Pendiente', $first->status);
        $this->assertSame('FV', $first->document_class);
        $this->assertDatabaseCount('dian_sales_inbox_documents', 1);
        $this->assertDatabaseHas('dian_sales_inbox_line_items', [
            'dian_sales_inbox_document_id' => $first->id, 'source_code' => 'EXT-1', 'description' => 'Producto externo',
        ]);
        Storage::disk('local')->assertExists($first->xml_path);
    }

    public function test_reimport_links_a_previously_pending_entry_to_an_existing_sale_by_cufe(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $key = str_repeat('b', 96);
        $inbox = app(SalesInbox::class);
        $document = $inbox->ingest($this->invoice($key), 'listado');

        $contactId = DB::table('contacts')->insertGetId([
            'company_id' => $companyId, 'identification' => '123456789', 'name' => 'Cliente',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $saleId = DB::table('sales_documents')->insertGetId([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'FV', 'number' => 1,
            'name' => 'FV-1', 'date' => '2026-12-01', 'cufe' => strtoupper($key), 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $linked = $inbox->ingest($this->invoice($key), 'listado');
        $this->assertSame($document->id, $linked->id);
        $this->assertSame('Causada', $linked->status);
        $this->assertSame($saleId, $linked->sales_document_id);
        $this->assertNull(DB::table('sales_documents')->where('id', $saleId)->value('dian_status'));
    }

    public function test_existing_cufe_is_not_linked_to_a_different_customer(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $key = str_repeat('b', 96);
        $contactId = DB::table('contacts')->insertGetId([
            'company_id' => $companyId, 'identification' => '999999999', 'name' => 'Otro cliente',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sales_documents')->insert([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'FV', 'number' => 1,
            'name' => 'FV-1', 'date' => '2026-12-01', 'cufe' => $key, 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cliente, tipo o estado incompatible');
        app(SalesInbox::class)->ingest($this->invoice($key), 'archivo');
    }

    public function test_it_rejects_an_ambiguous_or_unrelated_document(): void
    {
        $direction = app(InboxDirection::class);
        $document = [
            'document_class' => 'FC', 'type_code' => '01',
            'supplier' => ['nit' => '900000001'], 'customer' => ['nit' => '900000001'],
        ];
        try {
            $direction->classify($document, '900000001');
            $this->fail('Una operación ambigua no debe clasificarse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No se puede determinar', $e->getMessage());
        }

        $document['supplier']['nit'] = '900000002';
        $document['customer']['nit'] = '900000003';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no corresponden a la empresa');
        $direction->classify($document, '900000001');
    }

    public function test_it_distinguishes_received_and_emitted_documents(): void
    {
        $direction = app(InboxDirection::class);
        $document = [
            'document_class' => 'FC', 'type_code' => '01',
            'supplier' => ['nit' => '900000001'], 'customer' => ['nit' => '123456789'],
        ];
        $this->assertSame('ventas', $direction->classify($document, '900000001'));
        $this->assertSame('compras', $direction->classify($document, '123456789'));
        $document['customer']['nit'] = 'AB123456';
        $this->assertSame('ventas', $direction->classify($document, '900000001'));
    }

    public function test_it_rejects_reuse_of_a_key_with_conflicting_data(): void
    {
        $this->company();
        Storage::fake('local');
        $inbox = app(SalesInbox::class);
        $xml = $this->invoice(str_repeat('c', 96));
        $inbox->ingest($xml, 'listado');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('datos diferentes');
        $inbox->ingest(str_replace('<cbc:ID>FE1</cbc:ID>', '<cbc:ID>FE2</cbc:ID>', $xml), 'archivo');
    }

    public function test_product_mapping_is_global_across_customers_and_suggestions_require_an_unambiguous_match(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $inbox = app(SalesInbox::class);
        $inbox->ingest($this->invoice(str_repeat('d', 96)), 'archivo');
        $second = str_replace(['123456789', 'Cliente'], ['987654321', 'Otro cliente'], $this->invoice(str_repeat('e', 96)));
        $inbox->ingest($second, 'archivo');
        $productId = DB::table('products')->insertGetId([
            'company_id' => $companyId, 'code' => 'EXT-1', 'name' => 'Producto local',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $controller = app(DianProductMappingController::class);
        $row = $controller->rows(Request::create('/bandeja-dian/reglas'))->items()[0];
        $this->assertSame(2, $row['occurrences']);
        $this->assertSame($productId, $row['suggestion']['id']);
        $this->assertNull($row['product_id']);

        DB::table('products')->insert([
            'company_id' => $companyId, 'code' => 'OTRO', 'name' => 'Producto externo',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = $controller->rows(Request::create('/bandeja-dian/reglas'))->items()[0];
        $this->assertTrue($row['ambiguous']);
        $this->assertNull($row['suggestion']);

        $userId = DB::table('users')->insertGetId([
            'name' => 'Usuario', 'email' => 'test@example.test', 'password' => 'unused',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $request = Request::create('/bandeja-dian/reglas/productos-venta', 'POST', ['line_id' => $row['id'], 'product_id' => $productId]);
        $request->setUserResolver(fn () => User::query()->findOrFail($userId));
        $controller->save($request);
        $mapped = $controller->rows(Request::create('/bandeja-dian/reglas'))->items()[0];
        $this->assertSame($productId, $mapped['product_id']);
        $this->assertDatabaseCount('dian_sales_product_mappings', 1);
    }

    public function test_debit_notes_without_an_optional_type_code_can_be_classified(): void
    {
        $this->assertSame('ND', SupplierInvoiceParser::documentClass('DebitNote', ''));
        $direction = app(InboxDirection::class);
        $this->assertSame('ventas', $direction->classify([
            'document_class' => 'ND', 'type_code' => '',
            'supplier' => ['nit' => '900000001'], 'customer' => ['nit' => '123456789'],
        ], '900000001'));
    }

    public function test_zip_upload_routes_each_invoice_and_reports_rejected_documents(): void
    {
        $this->company();
        Storage::fake('local');
        $userId = DB::table('users')->insertGetId([
            'name' => 'Administrador', 'email' => 'admin@example.test', 'password' => 'unused',
            'is_superadmin' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $user = User::query()->findOrFail($userId);
        $this->actingAs($user);
        $sales = $this->invoice(str_repeat('f', 96));
        $purchases = strtr($this->invoice(str_repeat('1', 96)), [
            '900000001' => '123456789', '123456789' => '900000001',
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'dian-test');
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($tmp, \ZipArchive::OVERWRITE));
            $zip->addFromString('venta.xml', $sales);
            $zip->addFromString('compra.xml', $purchases);
            $zip->addFromString('invalido.xml', '<invalido/>');
            $zip->close();
            $request = Request::create('/bandeja-dian/subir-archivo', 'POST');
            $request->files->set('file', UploadedFile::fake()->createWithContent('documentos.zip', file_get_contents($tmp)));
            $request->setUserResolver(fn () => $user);
            $request->setLaravelSession($this->app['session.store']);

            app(DianInboxController::class)->uploadDocument($request, app(SupplierInvoiceParser::class), app(InboxImporter::class));
            $results = $request->session()->get('dian_upload_results');
            $this->assertCount(3, $results);
            $this->assertStringContainsString('Ventas:', $results[0]['message']);
            $this->assertStringContainsString('Compras:', $results[1]['message']);
            $this->assertTrue($results[2]['error']);
            $this->assertDatabaseCount('dian_sales_inbox_documents', 1);
            $this->assertDatabaseCount('dian_inbox_documents', 1);
        } finally {
            unlink($tmp);
        }
    }

    public function test_zip_rejects_excessive_number_of_entries(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dian-test');
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($tmp, \ZipArchive::OVERWRITE));
            for ($i = 0; $i < 101; $i++) {
                $zip->addFromString("{$i}.xml", '<xml/>');
            }
            $zip->close();
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('más de 100 archivos');
            app(SupplierInvoiceParser::class)->xmlsFromZip(file_get_contents($tmp));
        } finally {
            unlink($tmp);
        }
    }

    public function test_import_requires_permission_for_the_document_direction(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Compras', 'email' => 'compras@example.test',
            'password' => 'unused', 'active' => true,
        ]);
        Gate::define('compras.crear', fn () => true);
        Gate::define('ventas.crear', fn () => false);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No tienes permiso para importar documentos de ventas');
        try {
            app(InboxImporter::class)->ingest($this->invoice(str_repeat('2', 96)), 'archivo', $user);
        } finally {
            $this->assertDatabaseCount('dian_sales_inbox_documents', 0);
        }
    }

    public function test_product_creation_prefills_invoice_data_and_creates_the_mapping(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        $this->actingAs($user);
        $invoice = app(SalesInbox::class)->ingest($this->invoice(str_repeat('3', 96)), 'archivo');
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $invoice->id)->first();
        DB::table('dian_sales_inbox_line_items')->where('id', $line->id)->update(['tax_scheme' => '01', 'tax_percent' => 19]);
        $taxId = DB::table('taxes')->insertGetId([
            'company_id' => $companyId, 'name' => 'IVA 19', 'type' => 'IVA', 'dian_code' => '01', 'percentage' => 19,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $priceId = DB::table('price_lists')->insertGetId([
            'company_id' => $companyId, 'name' => 'General', 'position' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupId = DB::table('account_groups')->insertGetId([
            'company_id' => $companyId, 'name' => 'General', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $controller = app(ProductController::class);
        $request = Request::create('/productos/crear', 'GET', ['dian_venta_item' => $line->id]);
        $request->headers->set('X-Inertia', 'true');
        $copy = $controller->create($request)->toResponse($request)->getData(true)['props']['copy'];
        $this->assertSame('EXT-1', $copy['code']);
        $this->assertSame('Producto externo', $copy['name']);
        $this->assertEquals([$taxId], $copy['tax_ids']);
        $this->assertEquals(1000, $copy['prices'][$priceId]);
        DB::table('taxes')->insert([
            'company_id' => $companyId, 'name' => 'Otro IVA 19', 'type' => 'IVA', 'dian_code' => '01', 'percentage' => 19,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ambiguous = $controller->create($request)->toResponse($request)->getData(true)['props']['copy'];
        $this->assertSame([], $ambiguous['tax_ids']);

        $request = Request::create('/productos', 'POST', [
            'type' => 'Product', 'code' => $copy['code'], 'name' => $copy['name'], 'unit_code' => '94',
            'account_group_id' => $groupId, 'tax_classification' => 'Taxed', 'tax_ids' => $copy['tax_ids'],
            'prices' => $copy['prices'], 'dian_sales_line_id' => $line->id,
        ]);
        $request->setUserResolver(fn () => $user);
        $controller->store($request);
        $productId = DB::table('products')->where('company_id', $companyId)->where('code', 'EXT-1')->value('id');
        $this->assertDatabaseHas('dian_sales_product_mappings', ['company_id' => $companyId, 'source_key' => $line->source_key, 'product_id' => $productId]);
    }

    public function test_purchase_rules_remain_available_before_sales_mapping_migration(): void
    {
        $companyId = $this->company();
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        Schema::drop('dian_sales_product_mappings');
        $request = Request::create('/bandeja-dian/reglas', 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => $user);
        $props = app(DianSupplierMappingController::class)->index($request)->toResponse($request)->getData(true)['props'];
        $this->assertTrue($props['salesUnavailable']);
        $this->assertNull($props['salesProducts']);
        $this->assertTrue($props['canViewPurchases']);
    }

    public function test_rules_default_to_product_mapping_only_in_sales(): void
    {
        $companyId = $this->company();
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        foreach ([
            [['direccion' => 'compras'], 'mapping'],
            [['direccion' => 'compras', 'lista' => 'productos'], 'mapping'],
            [['direccion' => 'ventas'], 'products'],
            [['direccion' => 'ventas', 'lista' => 'reglas'], 'mapping'],
            [['direccion' => 'ventas', 'lista' => 'pagos'], 'payments'],
        ] as [$query, $expected]) {
            $request = Request::create('/bandeja-dian/reglas', 'GET', $query);
            $request->headers->set('X-Inertia', 'true');
            $request->setUserResolver(fn () => $user);
            $props = app(DianSupplierMappingController::class)->index($request)->toResponse($request)->getData(true)['props'];
            $this->assertSame($expected, $props['initialList']);
        }
    }

    public function test_sales_rules_restore_customer_name_for_a_page_refresh(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        app(SalesInbox::class)->ingest($this->invoice(str_repeat('8', 96)), 'archivo');
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        $request = Request::create('/bandeja-dian/reglas', 'GET', [
            'direccion' => 'ventas', 'lista' => 'reglas', 'customer' => '123456789',
        ]);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => $user);

        $props = app(DianSupplierMappingController::class)->index($request)->toResponse($request)->getData(true)['props'];

        $this->assertSame('123456789', $props['customerFilter']);
        $this->assertSame('Cliente', $props['customerName']);
    }

    public function test_customer_rules_override_general_product_mapping_in_order(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $invoice = app(SalesInbox::class)->ingest($this->invoice(str_repeat('4', 96)), 'archivo');
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $invoice->id)->first();
        $ids = [];
        foreach (['GENERAL', 'DEFAULT', 'SPECIFIC'] as $code) {
            $ids[$code] = DB::table('products')->insertGetId([
                'company_id' => $companyId, 'code' => $code, 'name' => $code, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DianSalesProductMapping::create(['source_key' => $line->source_key, 'product_id' => $ids['GENERAL']]);
        $default = DianSalesCustomerRule::create([
            'customer_identification' => '123456789', 'source_key' => 'default', 'target_type' => 'Producto',
            'product_id' => $ids['DEFAULT'], 'active' => true,
        ]);
        $specific = DianSalesCustomerRule::create([
            'customer_identification' => '123456789', 'source_key' => $line->source_key, 'target_type' => 'Producto',
            'product_id' => $ids['SPECIFIC'], 'active' => true,
        ]);
        $resolver = app(SalesProductResolver::class);
        $this->assertSame($ids['SPECIFIC'], $resolver->resolve('123456789', $line->source_key)['id']);
        $specific->update(['active' => false]);
        $this->assertSame($ids['DEFAULT'], $resolver->resolve('123456789', $line->source_key)['id']);
        $default->update(['active' => false]);
        $this->assertSame($ids['GENERAL'], $resolver->resolve('123456789', $line->source_key)['id']);
        $this->assertSame($ids['GENERAL'], $resolver->resolve('987654321', $line->source_key)['id']);
        DB::table('products')->where('id', $ids['GENERAL'])->update(['active' => false]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mapeo general no está activo');
        $resolver->resolve('123456789', $line->source_key);
    }

    public function test_customer_rule_and_payment_can_be_configured_for_an_imported_customer(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        $invoice = app(SalesInbox::class)->ingest($this->invoice(str_repeat('5', 96)), 'archivo');
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $invoice->id)->first();
        $productId = DB::table('products')->insertGetId([
            'company_id' => $companyId, 'code' => 'LOCAL', 'name' => 'Local', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $paymentId = DB::table('payment_methods')->insertGetId([
            'company_id' => $companyId, 'name' => 'Crédito', 'type' => 'Cartera', 'document_types' => '["FV"]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $controller = app(DianCustomerRuleController::class);
        $customers = $controller->customers(Request::create('/bandeja-dian/reglas/clientes'))->getData(true);
        $this->assertSame('123456789', $customers[0]['id']);
        $rule = Request::create('/bandeja-dian/reglas/clientes', 'POST', [
            'customer' => $customers[0]['id'], 'source_key' => $line->source_key, 'target_type' => 'Producto',
            'target_id' => $productId, 'active' => true,
        ]);
        $rule->setUserResolver(fn () => $user);
        $controller->saveRule($rule);
        $payment = Request::create('/bandeja-dian/reglas/pagos-venta', 'POST', ['customer' => $customers[0]['id'], 'payment_method_id' => $paymentId]);
        $payment->setUserResolver(fn () => $user);
        $controller->savePayment($payment);
        $this->assertDatabaseHas('dian_sales_customer_rules', ['company_id' => $companyId, 'customer_identification' => '123456789', 'product_id' => $productId]);
        $this->assertDatabaseHas('dian_sales_customer_payments', ['company_id' => $companyId, 'customer_identification' => '123456789', 'payment_method_id' => $paymentId]);
        $rows = $controller->rows(Request::create('/bandeja-dian/reglas', 'GET', ['customer' => '123456789']));
        $this->assertCount(1, $rows['rules']->items());
        $this->assertCount(1, $rows['payments']->items());
        $this->assertSame($paymentId, $rows['payments']->items()[0]->payment_method_id);
        $this->assertFalse((bool) $rows['payments']->items()[0]->pending);
    }

    public function test_sales_payment_list_includes_only_customers_with_pending_documents_and_no_assignment(): void
    {
        $this->company();
        Storage::fake('local');
        $pending = app(SalesInbox::class)->ingest($this->invoice(str_repeat('9', 96)), 'archivo');
        $causedXml = str_replace('123456789', '987654321', $this->invoice(str_repeat('a', 96)));
        $caused = app(SalesInbox::class)->ingest($causedXml, 'archivo');
        $caused->update(['status' => 'Causada']);

        $rows = app(DianCustomerRuleController::class)->rows(Request::create('/bandeja-dian/reglas', 'GET'))['payments'];

        $this->assertCount(1, $rows->items());
        $this->assertNull($rows->items()[0]->id);
        $this->assertSame($pending->customer_identification, $rows->items()[0]->customer_identification);
        $this->assertSame($pending->customer_name, $rows->items()[0]->customer_name);
        $this->assertTrue((bool) $rows->items()[0]->pending);
        $this->assertNull($rows->items()[0]->payment_method_id);
    }

    public function test_sales_payment_mass_assignment_updates_only_customers_without_a_valid_payment(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        $inbox = app(SalesInbox::class);
        $inbox->ingest($this->invoice(str_repeat('1', 96)), 'archivo');
        $inbox->ingest(str_replace('123456789', '987654321', $this->invoice(str_repeat('2', 96))), 'archivo');
        $inbox->ingest(str_replace('123456789', '555555555', $this->invoice(str_repeat('3', 96))), 'archivo');
        $paymentId = DB::table('payment_methods')->insertGetId([
            'company_id' => $companyId, 'name' => 'Contado', 'type' => 'Otro', 'document_types' => '["FV"]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $existingPaymentId = DB::table('payment_methods')->insertGetId([
            'company_id' => $companyId, 'name' => 'Crédito', 'type' => 'Cartera', 'document_types' => '["FV"]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $invalidPaymentId = DB::table('payment_methods')->insertGetId([
            'company_id' => $companyId, 'name' => 'Inactivo', 'type' => 'Otro',
            'document_types' => '["FV"]', 'active' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DianSalesCustomerPayment::create([
            'customer_identification' => '123456789', 'payment_method_id' => $existingPaymentId,
        ]);
        DianSalesCustomerPayment::create([
            'customer_identification' => '987654321', 'payment_method_id' => $invalidPaymentId,
        ]);

        $session = app('session.store');
        $challengeRequest = Request::create('/bandeja-dian/reglas/pagos-venta/confirmacion-masiva', 'POST');
        $challengeRequest->setUserResolver(fn () => $user);
        $challengeRequest->setLaravelSession($session);
        $challenge = app(DianCustomerRuleController::class)->paymentMassAssignmentChallenge($challengeRequest)->getData(true)['code'];

        $saveRequest = Request::create('/bandeja-dian/reglas/pagos-venta', 'POST', [
            'customer' => '123456789',
            'payment_method_id' => $paymentId,
            'mass_assign' => true,
            'bulk_confirmation' => strtolower($challenge),
        ]);
        $saveRequest->setUserResolver(fn () => $user);
        $saveRequest->setLaravelSession($session);
        $response = app(DianCustomerRuleController::class)->savePayment($saveRequest);

        $this->assertSame('Se asignó la forma de pago a 2 clientes con documentos pendientes.', $response->getSession()->get('success'));
        $this->assertDatabaseHas('dian_sales_customer_payments', [
            'company_id' => $companyId, 'customer_identification' => '987654321',
            'payment_method_id' => $paymentId, 'active' => true,
        ]);
        $this->assertDatabaseHas('dian_sales_customer_payments', [
            'company_id' => $companyId, 'customer_identification' => '555555555',
            'payment_method_id' => $paymentId, 'active' => true,
        ]);
        $this->assertDatabaseHas('dian_sales_customer_payments', [
            'company_id' => $companyId, 'customer_identification' => '123456789',
            'payment_method_id' => $existingPaymentId, 'active' => true,
        ]);

        $reuseRequest = Request::create('/bandeja-dian/reglas/pagos-venta', 'POST', [
            'customer' => '123456789',
            'payment_method_id' => $paymentId,
            'mass_assign' => true,
            'bulk_confirmation' => $challenge,
        ]);
        $reuseRequest->setUserResolver(fn () => $user);
        $reuseRequest->setLaravelSession($session);
        try {
            app(DianCustomerRuleController::class)->savePayment($reuseRequest);
            $this->fail('El código de confirmación masiva debe ser de un solo uso.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('bulk_confirmation', $exception->errors());
        }
    }

    public function test_customer_search_preserves_leading_zeroes_and_letters(): void
    {
        $this->company();
        Storage::fake('local');
        foreach (['001234567', 'AB123456'] as $index => $identification) {
            $xml = str_replace('123456789', $identification, $this->invoice(str_repeat((string) ($index + 1), 96)));
            app(SalesInbox::class)->ingest($xml, 'archivo');
        }

        $customers = app(DianCustomerRuleController::class)->customers(Request::create('/bandeja-dian/reglas/clientes'))->getData(true);
        $this->assertEqualsCanonicalizing(['001234567', 'AB123456'], array_column($customers, 'id'));
        foreach ($customers as $customer) {
            $this->assertStringStartsWith($customer['id'].' - ', $customer['label']);
        }
    }

    public function test_historical_numbering_preserves_the_original_and_does_not_consume_a_range(): void
    {
        $companyId = $this->company();
        $typeId = DB::table('document_types')->insertGetId([
            'company_id' => $companyId, 'type' => 'FV', 'code' => 'H', 'name' => 'Histórico',
            'automatic_number' => false, 'electronic_type' => 'NoElectronic', 'consecutive' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $type = \App\Models\DocumentType::query()->findOrFail($typeId);
        $number = DB::transaction(fn () => app(Numbering::class)->takeHistoricalSale($type, 'FE-00042'));
        $this->assertSame([42, 'FE-00042'], $number);
        $this->assertEquals(10, $type->fresh()->consecutive);
        DB::table('document_types')->where('id', $typeId)->update(['automatic_number' => true]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        DB::transaction(fn () => app(Numbering::class)->takeHistoricalSale($type, 'FE-00043'));
    }

    public function test_historical_number_must_fit_the_ledger_document_column(): void
    {
        $numbering = app(Numbering::class);
        $this->assertSame(1, $numbering->historicalNumber(str_repeat('A', 29).'1'));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $numbering->historicalNumber(str_repeat('A', 30).'1');
    }

    public function test_causation_posts_the_historical_sale_only_after_dian_confirmation(): void
    {
        $companyId = $this->company();
        Storage::fake('local');
        $xml = $this->invoice(str_repeat('6', 96));
        $inbox = app(SalesInbox::class)->ingest($xml, 'archivo');
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $inbox->id)->first();
        $accounts = [];
        foreach (['11050501', '41350101'] as $code) {
            $accounts[$code] = DB::table('accounts')->insertGetId([
                'company_id' => $companyId, 'code' => $code, 'name' => $code, 'level' => 5, 'nature' => 'debito',
                'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $typeId = DB::table('document_types')->insertGetId([
            'company_id' => $companyId, 'type' => 'FV', 'code' => 'H', 'name' => 'Histórico',
            'automatic_number' => false, 'electronic_type' => 'NoElectronic', 'consecutive' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $paymentId = DB::table('payment_methods')->insertGetId([
            'company_id' => $companyId, 'name' => 'Contado', 'type' => 'Otro', 'document_types' => '["FV"]',
            'account_id' => $accounts['11050501'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        DianSalesCustomerRule::create([
            'customer_identification' => '123456789', 'source_key' => $line->source_key, 'target_type' => 'Cuenta contable',
            'account_id' => $accounts['41350101'], 'active' => true,
        ]);
        \App\Models\DianSalesCustomerPayment::create(['customer_identification' => '123456789', 'payment_method_id' => $paymentId]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->with($inbox->cufe)->andReturn([
            'xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Validado',
        ]);
        $this->app->instance(SalesDocumentVerification::class, $verification);

        $sale = app(SalesCausation::class)->cause($inbox);
        $this->assertSame('FE1', $sale->name);
        $this->assertSame('dian', $sale->source);
        $this->assertSame('Accepted', $sale->dian_status);
        $this->assertSame($inbox->cufe, $sale->cufe);
        $this->assertSame('Causada', $inbox->fresh()->status);
        $this->assertEquals($sale->id, $inbox->fresh()->sales_document_id);
        $this->assertDatabaseHas('sales_document_items', ['sales_document_id' => $sale->id, 'account_id' => $accounts['41350101']]);
        $this->assertEquals(1000, DB::table('ledger_lines')->where('company_id', $companyId)->where('document', 'FE1')->sum('debit'));
        $this->assertEquals(1000, DB::table('ledger_lines')->where('company_id', $companyId)->where('document', 'FE1')->sum('credit'));
        $this->assertEquals(1, DB::table('document_types')->where('id', $typeId)->value('consecutive'));
        Storage::disk('local')->assertExists($sale->xml_path);
        Storage::disk('local')->assertExists($sale->dian_response_path);
    }

    public function test_quantity_precision_loss_reconciles_the_line_with_a_six_decimal_unit_price(): void
    {
        [$companyId, , $document, $xml] = $this->precisionFixture('1.00005', '999.95', '1000.00', '1000.00');
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);

        $sale = app(SalesCausation::class)->cause($document);

        $this->assertDatabaseHas('sales_document_items', ['sales_document_id' => $sale->id, 'quantity' => 1.0001, 'price' => 999.90001]);
        $this->assertDatabaseCount('dian_sales_adjustments', 0);
        $this->assertEquals(1000, $sale->total);
    }

    public function test_price_precision_loss_uses_the_income_adjustment_account_for_a_positive_difference(): void
    {
        [$companyId, , $document, $xml] = $this->precisionFixture('1000000', '1.00000044', '1000000.44', '1000000.44');
        $incomeId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '42958101', 'name' => 'Ajuste al Peso - Ingresos',
            'category' => 'Ingresos', 'level' => 5, 'nature' => 'credito',
            'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);

        $sale = app(SalesCausation::class)->cause($document);

        $adjustment = DB::table('dian_sales_adjustments')->where('sales_document_id', $sale->id)->first();
        $this->assertSame('ajuste_peso', $adjustment->kind);
        $this->assertEquals(0.44, $adjustment->amount);
        $this->assertSame($incomeId, (int) $adjustment->account_id);
        $this->assertDatabaseHas('sales_document_items', ['sales_document_id' => $sale->id, 'price' => 1.0]);
        $this->assertEquals(1000000.44, $sale->total);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $incomeId, 'credit' => 0.44]);
    }

    public function test_remaining_negative_price_residual_uses_the_expense_adjustment_account(): void
    {
        [$companyId, , $document, $xml] = $this->precisionFixture('1000000', '1.00000056', '1000000.56', '1000000.56');
        $expenseId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '53958101', 'name' => 'Ajuste al Peso - Gastos',
            'category' => 'Gastos', 'level' => 5, 'nature' => 'debito',
            'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);

        $sale = app(SalesCausation::class)->cause($document);

        $adjustment = DB::table('dian_sales_adjustments')->where('sales_document_id', $sale->id)->first();
        $this->assertEquals(-0.44, $adjustment->amount);
        $this->assertSame($expenseId, (int) $adjustment->account_id);
        $this->assertDatabaseHas('sales_document_items', ['sales_document_id' => $sale->id, 'price' => 1.000001]);
        $this->assertEquals(1000000.56, $sale->total);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $expenseId, 'debit' => 0.44]);
    }

    public function test_quantity_precision_adjustment_preserves_the_tax_amount_from_the_dian_xml(): void
    {
        [$companyId, , $document, $xml] = $this->massFixture();
        $taxAccountId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '24080501', 'name' => 'IVA generado', 'level' => 5,
            'nature' => 'credito', 'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('taxes')->insert([
            'company_id' => $companyId, 'name' => 'IVA 19%', 'type' => 'IVA', 'dian_code' => '01', 'percentage' => 19,
            'sales_account_id' => $taxAccountId, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $taxes = '<cac:TaxTotal><cbc:TaxAmount>137643.03</cbc:TaxAmount>'
            .'<cac:TaxSubtotal><cbc:TaxableAmount>724436.97</cbc:TaxableAmount><cbc:TaxAmount>137643.03</cbc:TaxAmount>'
            .'<cac:TaxCategory><cbc:Percent>19.00</cbc:Percent><cac:TaxScheme><cbc:ID>01</cbc:ID><cbc:Name>IVA</cbc:Name></cac:TaxScheme></cac:TaxCategory>'
            .'</cac:TaxSubtotal></cac:TaxTotal>';
        $xml = str_replace(
            ['<cbc:InvoicedQuantity>1</cbc:InvoicedQuantity>', '<cbc:LineExtensionAmount>1000.00</cbc:LineExtensionAmount>', '<cbc:PayableAmount>1000.00</cbc:PayableAmount>', '<cbc:PriceAmount>1000.00</cbc:PriceAmount>', '<cac:Item>'],
            ['<cbc:InvoicedQuantity>239.466667</cbc:InvoicedQuantity>', '<cbc:LineExtensionAmount>724436.97</cbc:LineExtensionAmount>', '<cbc:PayableAmount>862080.00</cbc:PayableAmount>', '<cbc:PriceAmount>3025.21</cbc:PriceAmount>', $taxes.'<cac:Item>'],
            $xml,
        );
        Storage::disk('local')->put($document->xml_path, $xml);
        $document->update(['total' => 862080]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);

        $sale = app(SalesCausation::class)->cause($document);

        $this->assertEquals(137643.03, $sale->tax_total);
        $this->assertDatabaseHas('sales_document_items', ['sales_document_id' => $sale->id, 'quantity' => 239.4667, 'price' => 3025.209643]);
        $this->assertEquals(137643.03, $sale->items()->firstOrFail()->tax_total);
        $this->assertEquals(862080, $sale->total);
        $this->assertDatabaseCount('dian_sales_adjustments', 0);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $taxAccountId, 'credit' => 137643.03]);
    }

    public function test_precision_loss_reports_the_missing_adjustment_account_category(): void
    {
        [, , $document, $xml] = $this->precisionFixture('1000000', '1.00000056', '1000000.56', '1000000.56');
        $data = app(SupplierInvoiceParser::class)->parse($xml);

        try {
            app(SalesCausation::class)->prepare($document, $data);
            $this->fail('Se debe informar la cuenta faltante de Ajuste al Peso.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La cantidad o precio del ítem 1 no se puede registrar sin pérdida de precisión y no existe cuenta de Ajuste al Peso para Gastos',
                $exception->getMessage(),
            );
        }
    }

    public function test_mass_preprocess_and_causation_use_the_same_rules_and_preserve_the_session(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $this->actingAs($user);
        $preprocess = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'preprocesamiento', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $preprocess->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $preprocess->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Listo', $item->fresh()->status);
        $this->assertNotNull($document->fresh()->mass_ready_at);
        $this->assertSame('Completada', $preprocess->fresh()->status);
        $this->assertSame($user->id, auth()->id());
        $this->assertSame($companyId, CurrentCompany::id());

        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'causacion', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Causado', $item->fresh()->status);
        $this->assertSame('masiva', $document->fresh()->causation_mode);
        $this->assertSame('Completada', $run->fresh()->status);
        $this->assertEquals(1, $run->fresh()->caused);
    }

    public function test_manual_causation_endpoint_posts_the_reviewed_sale(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $document->id)->first();
        $accountId = DB::table('accounts')->where('company_id', $companyId)->where('code', '41350101')->value('id');
        $typeId = DB::table('document_types')->where('company_id', $companyId)->where('type', 'FV')->value('id');
        $paymentId = DB::table('payment_methods')->where('company_id', $companyId)->value('id');
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $this->actingAs($user)->withSession([CurrentCompany::SESSION_KEY => $companyId])
            ->post("/bandeja-dian/ventas/{$document->id}/causar", [
                'document_type' => $typeId, 'payment_method_id' => $paymentId,
                'targets' => [['source_key' => $line->source_key, 'type' => 'Cuenta contable', 'id' => $accountId]],
                'adjustment_accounts' => [],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Causada', $document->fresh()->status);
        $this->assertDatabaseHas('sales_documents', ['id' => $document->fresh()->sales_document_id, 'source' => 'dian', 'dian_status' => 'Accepted']);
    }

    public function test_manual_causation_endpoint_requires_sales_permissions(): void
    {
        [$companyId, $user, $document] = $this->massFixture();
        DB::table('roles')->insert(['name' => 'Administrador', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        $user->forceFill(['is_superadmin' => false])->save();
        $this->actingAs($user)->withSession([CurrentCompany::SESSION_KEY => $companyId])
            ->postJson("/bandeja-dian/ventas/{$document->id}/causar", [])
            ->assertForbidden();
        $this->assertDatabaseCount('sales_documents', 0);
    }

    public function test_mismatching_dian_xml_does_not_create_or_approve_a_sale(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn([
            'xml' => str_replace('Producto externo', 'Otro producto', $xml),
            'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado',
        ]);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        try {
            app(SalesCausation::class)->cause($document);
            $this->fail('No debe causarse un XML distinto del confirmado.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('difiere', $e->getMessage());
        }
        $this->assertDatabaseCount('sales_documents', 0);
        $this->assertDatabaseCount('ledger_lines', 0);
        $this->assertSame('Pendiente', $document->fresh()->status);
    }

    public function test_number_collision_rolls_back_and_removes_confirmed_xml_files(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $contactId = DB::table('contacts')->insertGetId([
            'company_id' => $companyId, 'identification' => '123456789', 'name' => 'Cliente',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sales_documents')->insert([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'FV', 'number' => 1,
            'name' => 'FE1', 'date' => '2026-12-01', 'status' => 'issued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        try {
            $this->app->make(SalesCausation::class)->cause($document);
            $this->fail('El número duplicado no debe registrarse.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('ya está usado', $e->errors()['document_type'][0]);
        }
        $this->assertDatabaseCount('sales_documents', 1);
        $this->assertDatabaseCount('ledger_lines', 0);
        $this->assertSame('Pendiente', $document->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles("dian/emitidos/{$companyId}/confirmados"));
    }

    public function test_mass_causation_reports_dian_rejection_without_posting(): void
    {
        [$companyId, $user, $document] = $this->massFixture();
        $document->update(['mass_ready_at' => now()]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andThrow(new RuntimeException('La DIAN no confirmó la aceptación.'));
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'causacion', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Fallido', $item->fresh()->status);
        $this->assertStringContainsString('no confirmó', $document->fresh()->mass_message);
        $this->assertNull($document->fresh()->mass_ready_at);
        $this->assertSame('Pendiente', $document->fresh()->status);
        $this->assertDatabaseCount('sales_documents', 0);
        $this->assertDatabaseCount('ledger_lines', 0);
    }

    public function test_sales_withholding_is_reconciled_and_posted_to_its_tax_account(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $accountId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '13551501', 'name' => 'Retención', 'level' => 5, 'nature' => 'debito',
            'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('taxes')->insert([
            'company_id' => $companyId, 'name' => 'Retefuente 2.5%', 'type' => 'Retefuente', 'dian_code' => '06',
            'percentage' => 2.5, 'sales_account_id' => $accountId, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $withholding = '<cac:WithholdingTaxTotal><cac:TaxSubtotal><cbc:TaxableAmount>1000.00</cbc:TaxableAmount><cbc:TaxAmount>25.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>2.5</cbc:Percent><cac:TaxScheme><cbc:ID>06</cbc:ID></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:WithholdingTaxTotal>';
        $xml = str_replace(
            [str_repeat('7', 96), '<cbc:PayableAmount>1000.00</cbc:PayableAmount>', '<cac:LegalMonetaryTotal>'],
            [str_repeat('6', 96), '<cbc:PayableAmount>975.00</cbc:PayableAmount>', $withholding.'<cac:LegalMonetaryTotal>'],
            $xml
        );
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $sale = $this->app->make(SalesCausation::class)->cause($document);
        $this->assertEquals(25, $sale->withholding_total);
        $this->assertEquals(975, $sale->total);
        $this->assertDatabaseHas('sales_document_retentions', ['sales_document_id' => $sale->id, 'base' => 1000, 'value' => 25]);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $accountId, 'debit' => 25]);
        $this->assertEquals(DB::table('ledger_lines')->where('document', $sale->name)->sum('debit'), DB::table('ledger_lines')->where('document', $sale->name)->sum('credit'));
        $differentBase = str_replace([str_repeat('6', 96), '<cbc:TaxableAmount>1000.00</cbc:TaxableAmount>'], [str_repeat('5', 96), '<cbc:TaxableAmount>900.00</cbc:TaxableAmount>'], $xml);
        $unsupported = app(SalesInbox::class)->ingest($differentBase, 'archivo');
        $service = $this->app->make(SalesCausation::class);
        try {
            $service->prepare($unsupported, $service->draft($unsupported)['document']);
            $this->fail('No debe cambiarse la base de la retención del XML.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('base o el valor de una retención', $e->getMessage());
        }
    }

    public function test_foreign_currency_uses_the_confirmed_xml_exchange_rate_for_the_ledger(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $exchange = '<cbc:DocumentCurrencyCode>USD</cbc:DocumentCurrencyCode><cac:PaymentExchangeRate><cbc:SourceCurrencyCode>USD</cbc:SourceCurrencyCode><cbc:SourceCurrencyBaseRate>1.00</cbc:SourceCurrencyBaseRate><cbc:TargetCurrencyCode>COP</cbc:TargetCurrencyCode><cbc:TargetCurrencyBaseRate>1.00</cbc:TargetCurrencyBaseRate><cbc:CalculationRate>4000.1234</cbc:CalculationRate></cac:PaymentExchangeRate>';
        $xml = str_replace([str_repeat('7', 96), '<cac:LegalMonetaryTotal>'], [str_repeat('6', 96), $exchange.'<cac:LegalMonetaryTotal>'], $xml);
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $sale = $this->app->make(SalesCausation::class)->cause($document);
        $this->assertSame('USD', $sale->currency);
        $this->assertEquals(4000.1234, $sale->exchange_rate);
        $this->assertEquals(1000, $sale->total);
        $this->assertEquals(4000123.4, DB::table('ledger_lines')->where('document', $sale->name)->sum('debit'));
        $this->assertEquals(4000123.4, DB::table('ledger_lines')->where('document', $sale->name)->sum('credit'));
    }

    public function test_foreign_currency_without_xml_rate_requires_manual_input(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $xml = str_replace([str_repeat('7', 96), '<cac:LegalMonetaryTotal>'], [str_repeat('6', 96), '<cbc:DocumentCurrencyCode>USD</cbc:DocumentCurrencyCode><cac:LegalMonetaryTotal>'], $xml);
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $service = app(SalesCausation::class);
        $draft = $service->draft($document);
        try {
            $service->prepare($document, $draft['document']);
            $this->fail('La tasa ausente no debe suponerse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('debes ingresarla', $e->getMessage());
        }
        $prepared = $service->prepare($document, $draft['document'], [], null, null, 4200.25);
        $this->assertSame(4200.25, $prepared['data']['exchange_rate']);
        $this->assertSame('USD', $prepared['data']['currency']);
    }

    public function test_credit_sale_preserves_the_due_date_and_posts_receivables(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $receivableId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '13050501', 'name' => 'Cartera', 'level' => 5, 'nature' => 'debito',
            'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payment_methods')->where('company_id', $companyId)->update(['account_id' => $receivableId, 'due_date' => true]);
        $payment = '<cbc:DueDate>2026-12-30</cbc:DueDate><cac:PaymentMeans><cbc:ID>2</cbc:ID></cac:PaymentMeans>';
        $xml = str_replace([str_repeat('7', 96), '<cac:LegalMonetaryTotal>'], [str_repeat('6', 96), $payment.'<cac:LegalMonetaryTotal>'], $xml);
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $sale = $this->app->make(SalesCausation::class)->cause($document);
        $this->assertEquals(1000, $sale->balance);
        $this->assertSame('2026-12-30', $sale->due_date->toDateString());
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $receivableId, 'debit' => 1000]);
    }

    public function test_credit_sale_rejects_a_payment_method_that_cannot_preserve_the_due_date(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $receivableId = DB::table('accounts')->insertGetId([
            'company_id' => $companyId, 'code' => '13050501', 'name' => 'Cartera', 'level' => 5, 'nature' => 'debito',
            'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payment_methods')->where('company_id', $companyId)->update(['account_id' => $receivableId, 'due_date' => false]);
        $payment = '<cbc:DueDate>2026-12-30</cbc:DueDate><cac:PaymentMeans><cbc:ID>2</cbc:ID></cac:PaymentMeans>';
        $xml = str_replace([str_repeat('7', 96), '<cac:LegalMonetaryTotal>'], [str_repeat('6', 96), $payment.'<cac:LegalMonetaryTotal>'], $xml);
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $service = app(SalesCausation::class);
        $draft = $service->draft($document);
        $this->expectExceptionMessage('La forma de pago debe permitir vencimiento');
        $service->prepare($document, $draft['document']);
    }

    public function test_sale_rejects_due_date_before_issue_date(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $xml = str_replace([str_repeat('7', 96), '<cac:LegalMonetaryTotal>'], [str_repeat('6', 96), '<cbc:DueDate>2026-11-30</cbc:DueDate><cac:LegalMonetaryTotal>'], $xml);
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $service = app(SalesCausation::class);
        $draft = $service->draft($document);
        $this->expectExceptionMessage('La fecha de vencimiento del XML es anterior');
        $service->prepare($document, $draft['document']);
    }

    public function test_multiple_line_taxes_are_posted_separately_and_preserved(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $accounts = [];
        foreach (['24080501' => ['IVA', '01', 19], '24950501' => ['Impoconsumo', '04', 4]] as $code => [$type, $scheme, $percent]) {
            $accounts[$scheme] = DB::table('accounts')->insertGetId([
                'company_id' => $companyId, 'code' => $code, 'name' => $type, 'level' => 5, 'nature' => 'credito',
                'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('taxes')->insert([
                'company_id' => $companyId, 'name' => $type, 'type' => $type, 'dian_code' => $scheme,
                'percentage' => $percent, 'sales_account_id' => $accounts[$scheme], 'active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $taxes = '<cac:TaxTotal><cbc:TaxAmount>230.00</cbc:TaxAmount>'
            .'<cac:TaxSubtotal><cbc:TaxableAmount>1000.00</cbc:TaxableAmount><cbc:TaxAmount>190.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>19</cbc:Percent><cac:TaxScheme><cbc:ID>01</cbc:ID></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal>'
            .'<cac:TaxSubtotal><cbc:TaxableAmount>1000.00</cbc:TaxableAmount><cbc:TaxAmount>40.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>4</cbc:Percent><cac:TaxScheme><cbc:ID>04</cbc:ID></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>';
        $xml = str_replace(
            [str_repeat('7', 96), '<cbc:PayableAmount>1000.00</cbc:PayableAmount>', '<cac:InvoiceLine>'],
            [str_repeat('6', 96), '<cbc:PayableAmount>1230.00</cbc:PayableAmount>', '<cac:InvoiceLine>'.$taxes],
            $xml
        );
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $sale = $this->app->make(SalesCausation::class)->cause($document);
        $this->assertEquals(230, $sale->tax_total);
        $this->assertEquals(1230, $sale->total);
        $this->assertEquals(230, $sale->items()->firstOrFail()->tax_total);
        $this->assertDatabaseCount('sales_document_item_taxes', 2);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $accounts['01'], 'credit' => 190]);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $accounts['04'], 'credit' => 40]);
        $differentBase = str_replace(
            [str_repeat('6', 96), '<cbc:TaxableAmount>1000.00</cbc:TaxableAmount><cbc:TaxAmount>40.00'],
            [str_repeat('5', 96), '<cbc:TaxableAmount>900.00</cbc:TaxableAmount><cbc:TaxAmount>40.00'],
            $xml
        );
        $unsupported = app(SalesInbox::class)->ingest($differentBase, 'archivo');
        $service = $this->app->make(SalesCausation::class);
        try {
            $service->prepare($unsupported, $service->draft($unsupported)['document']);
            $this->fail('No debe cambiarse la base del impuesto adicional del XML.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('impuesto adicional', $e->getMessage());
        }
    }

    public function test_charges_and_rounding_require_explicit_accounts_and_are_recorded_separately(): void
    {
        [$companyId, $user, $unused, $xml] = $this->massFixture();
        $accounts = [];
        foreach (['23659501', '53959501'] as $code) {
            $accounts[] = DB::table('accounts')->insertGetId([
                'company_id' => $companyId, 'code' => $code, 'name' => $code, 'level' => 5, 'nature' => 'credito',
                'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $charge = '<cac:AllowanceCharge><cbc:ChargeIndicator>1</cbc:ChargeIndicator><cbc:AllowanceChargeReason>Cargo externo</cbc:AllowanceChargeReason><cbc:Amount>10.00</cbc:Amount></cac:AllowanceCharge>';
        $xml = str_replace(
            [str_repeat('7', 96), '<cbc:PayableAmount>1000.00</cbc:PayableAmount>', '<cac:LegalMonetaryTotal>'],
            [str_repeat('6', 96), '<cbc:PayableAmount>1009.95</cbc:PayableAmount><cbc:PayableRoundingAmount>-0.05</cbc:PayableRoundingAmount>', $charge.'<cac:LegalMonetaryTotal>'],
            $xml
        );
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $service = app(SalesCausation::class);
        $draft = $service->draft($document);
        $this->assertCount(2, $draft['adjustments']);
        try {
            $service->prepare($document, $draft['document']);
            $this->fail('Debe exigir cuentas explícitas para los ajustes.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cuenta contable', $e->getMessage());
        }
        foreach (['charge', 'rounding'] as $index => $key) {
            $request = Request::create('/bandeja-dian/reglas/clientes', 'POST', [
                'customer' => '123456789', 'source_key' => $key, 'target_type' => 'Cuenta contable',
                'target_id' => $accounts[$index], 'active' => true,
            ]);
            $request->setUserResolver(fn () => $user);
            app(DianCustomerRuleController::class)->saveRule($request);
        }
        $this->assertSame($accounts, array_column($service->draft($document)['adjustments'], 'account_id'));
        $document->update(['mass_ready_at' => now()]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $sale = $this->app->make(SalesCausation::class)->cause($document, [], null, null, 'masiva');
        $this->assertEquals(1009.95, $sale->total);
        $this->assertDatabaseHas('dian_sales_adjustments', ['sales_document_id' => $sale->id, 'kind' => 'cargo', 'account_id' => $accounts[0], 'amount' => 10]);
        $this->assertDatabaseHas('dian_sales_adjustments', ['sales_document_id' => $sale->id, 'kind' => 'redondeo', 'account_id' => $accounts[1], 'amount' => -0.05]);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $accounts[0], 'credit' => 10]);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $accounts[1], 'debit' => 0.05]);
        $this->assertEquals(DB::table('ledger_lines')->where('document', $sale->name)->sum('debit'), DB::table('ledger_lines')->where('document', $sale->name)->sum('credit'));
        $detail = \App\Services\Documents\DocumentLocator::detail($sale);
        $this->assertSame(['Cargo externo', 'Redondeo del documento'], $detail['adjustments']->pluck('description')->all());
    }

    public function test_general_product_mapping_creates_the_inventory_and_cost_movements(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $incomeId = DB::table('accounts')->where('company_id', $companyId)->where('code', '41350101')->value('id');
        $ids = [];
        foreach (['14350501', '61350501'] as $code) {
            $ids[$code] = DB::table('accounts')->insertGetId([
                'company_id' => $companyId, 'code' => $code, 'name' => $code, 'level' => 5, 'nature' => 'debito',
                'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $group = DB::table('account_groups')->insertGetId([
            'company_id' => $companyId, 'name' => 'Productos', 'income_account_id' => $incomeId,
            'inventory_account_id' => $ids['14350501'], 'cost_account_id' => $ids['61350501'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $warehouse = DB::table('warehouses')->insertGetId([
            'company_id' => $companyId, 'name' => 'Principal', 'active' => true, 'is_default' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = DB::table('products')->insertGetId([
            'company_id' => $companyId, 'code' => 'P1', 'name' => 'Producto local', 'account_group_id' => $group,
            'stock_control' => true, 'stock' => 10, 'average_cost' => 200, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('warehouse_stock')->insert(['product_id' => $product, 'warehouse_id' => $warehouse, 'quantity' => 10]);
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $document->id)->first();
        DianSalesCustomerRule::query()->delete();
        DianSalesProductMapping::create(['source_key' => $line->source_key, 'product_id' => $product]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturn(['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $sale = $this->app->make(SalesCausation::class)->cause($document);
        $this->assertEquals(9, DB::table('products')->where('id', $product)->value('stock'));
        $this->assertEquals(9, DB::table('warehouse_stock')->where('product_id', $product)->where('warehouse_id', $warehouse)->value('quantity'));
        $this->assertDatabaseHas('inventory_movements', ['document' => $sale->name, 'product_id' => $product, 'quantity' => -1, 'total_cost' => -200]);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $ids['61350501'], 'debit' => 200]);
        $this->assertDatabaseHas('ledger_lines', ['document' => $sale->name, 'account_id' => $ids['14350501'], 'credit' => 200]);
    }

    public function test_mass_preprocess_reports_missing_mapping_and_is_idempotent(): void
    {
        [$companyId, $user, $document] = $this->massFixture();
        DianSalesCustomerRule::query()->delete();
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'preprocesamiento', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        $job = new ProcessDianSalesMassDocument($companyId, $run->id, $item->id);
        $job->handle(app(SalesCausation::class));
        $job->handle(app(SalesCausation::class));
        $this->assertSame('No listo', $item->fresh()->status);
        $this->assertStringContainsString('Falta mapear', $document->fresh()->mass_message);
        $this->assertNull($document->fresh()->mass_ready_at);
        $this->assertSame('Parcial', $run->fresh()->status);
        $this->assertEquals(1, $run->fresh()->processed);
    }

    public function test_mass_controller_enqueues_only_eligible_filtered_sales(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $otherXml = str_replace([str_repeat('7', 96), '<cbc:ID>FE1</cbc:ID>'], [str_repeat('8', 96), '<cbc:ID>FE2</cbc:ID>'], $xml);
        $excluded = app(SalesInbox::class)->ingest($otherXml, 'archivo');
        $excluded->update(['mass_excluded' => true]);
        \Illuminate\Support\Facades\Bus::fake();
        $request = Request::create('/bandeja-dian/ventas/preprocesar-masiva', 'POST', ['estado' => 'Pendiente']);
        $request->setUserResolver(fn () => $user);
        app(\App\Http\Controllers\Sales\DianSalesMassController::class)->preprocess($request, app(\App\Services\Dian\SalesInboxQuery::class));
        $run = DianSalesMassRun::query()->firstOrFail();
        $this->assertEquals(1, $run->total);
        $this->assertEquals($document->id, $run->documents()->firstOrFail()->dian_sales_inbox_document_id);
        \Illuminate\Support\Facades\Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1
            && $batch->jobs->first() instanceof ProcessDianSalesMassDocument);
    }

    public function test_sales_causation_reports_missing_migrations_explicitly(): void
    {
        $this->company();
        Schema::drop('dian_sales_mass_run_documents');
        $request = Request::create('/bandeja-dian/ventas/preprocesar-masiva', 'POST', ['estado' => 'Pendiente']);
        try {
            app(\App\Http\Controllers\Sales\DianSalesMassController::class)->preprocess($request, app(\App\Services\Dian\SalesInboxQuery::class));
            $this->fail('Debe exigir las migraciones de ventas.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
            $this->assertStringContainsString('migraciones pendientes', $e->getMessage());
        }
    }

    public function test_sales_inbox_shows_ready_documents_and_mass_progress(): void
    {
        [$companyId, $user, $document] = $this->massFixture();
        $document->update(['mass_ready_at' => now()]);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'preprocesamiento', 'total' => 1]);
        $request = Request::create('/bandeja-dian', 'GET', ['pestana' => 'ventas', 'estado' => 'Listo']);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession($this->app['session.store']);
        $page = app(DianInboxController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertTrue($page['props']['salesCausationReady']);
        $this->assertSame($document->id, $page['props']['docs']['data'][0]['id']);
        $this->assertTrue($page['props']['docs']['data'][0]['massReady']);
        $this->assertSame($run->id, $page['props']['massRuns'][0]['id']);
    }

    public function test_sales_inbox_orders_documents_by_issue_date_then_number_descending(): void
    {
        [, $user, $newest] = $this->massFixture();
        $sameDateLowerNumber = app(SalesInbox::class)->ingest($this->invoice(str_repeat('8', 96)), 'archivo');
        $sameDateHigherNumber = app(SalesInbox::class)->ingest($this->invoice(str_repeat('9', 96)), 'archivo');
        $newest->update(['issue_date' => '2026-12-02', 'number' => 'FV-2']);
        $sameDateLowerNumber->update(['issue_date' => '2026-12-02', 'number' => 'FV-10']);
        $sameDateHigherNumber->update(['issue_date' => '2026-12-03', 'number' => 'FV-1']);
        $request = Request::create('/bandeja-dian', 'GET', ['pestana' => 'ventas', 'estado' => 'Todos']);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession($this->app['session.store']);

        $page = app(DianInboxController::class)->index($request)->toResponse($request)->getData(true);

        $this->assertSame(
            [$sameDateHigherNumber->id, $newest->id, $sameDateLowerNumber->id],
            array_column($page['props']['docs']['data'], 'id')
        );
    }

    public function test_sales_pending_not_excluded_filter_includes_ready_and_manual_documents_only(): void
    {
        [, , $manualDocument, $xml] = $this->massFixture();
        $readyDocument = app(SalesInbox::class)->ingest(
            str_replace(str_repeat('7', 96), str_repeat('8', 96), $xml),
            'archivo'
        );
        $readyDocument->update(['mass_ready_at' => now()]);
        $excludedDocument = app(SalesInbox::class)->ingest(
            str_replace(str_repeat('7', 96), str_repeat('9', 96), $xml),
            'archivo'
        );
        $excludedDocument->update(['mass_excluded' => true]);

        $ids = app(SalesInboxQuery::class)->filtered(['estado' => 'PendienteNoExcluido'])
            ->orderBy('id')->pluck('id')->all();

        $this->assertSame([$manualDocument->id, $readyDocument->id], $ids);
    }

    public function test_mass_causation_respects_exclusion_during_dian_verification(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $document->update(['mass_ready_at' => now()]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturnUsing(function () use ($document, $xml) {
            $document->update(['mass_excluded' => true, 'mass_ready_at' => null, 'mass_message' => 'Excluido de causación masiva.']);
            return ['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado'];
        });
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'causacion', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Fallido', $item->fresh()->status);
        $this->assertTrue((bool) $document->fresh()->mass_excluded);
        $this->assertSame('Excluido de causación masiva.', $document->fresh()->mass_message);
        $this->assertDatabaseCount('sales_documents', 0);
        $this->assertDatabaseCount('ledger_lines', 0);
    }

    public function test_mass_causation_rechecks_access_and_rules_after_dian_verification(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $document->update(['mass_ready_at' => now()]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturnUsing(function () use ($user, $companyId, $xml) {
            $user->forceFill(['is_superadmin' => false])->save();
            $user->memberships()->where('company_id', $companyId)->update(['active' => false]);
            return ['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado'];
        });
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'causacion', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Fallido', $item->fresh()->status);
        $this->assertStringContainsString('acceso a la empresa', $item->fresh()->message);
        $this->assertDatabaseCount('sales_documents', 0);
        $this->assertDatabaseCount('ledger_lines', 0);
    }

    public function test_mass_causation_rechecks_changed_rules_after_dian_verification(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $document->update(['mass_ready_at' => now()]);
        $verification = \Mockery::mock(SalesDocumentVerification::class);
        $verification->shouldReceive('verify')->once()->andReturnUsing(function () use ($xml) {
            DianSalesCustomerRule::query()->update(['active' => false]);
            return ['xml' => $xml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado'];
        });
        $this->app->instance(SalesDocumentVerification::class, $verification);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'causacion', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Fallido', $item->fresh()->status);
        $this->assertStringContainsString('Falta mapear', $item->fresh()->message);
        $this->assertDatabaseCount('sales_documents', 0);
        $this->assertDatabaseCount('ledger_lines', 0);
    }

    public function test_mass_job_rechecks_company_membership_before_processing(): void
    {
        [$companyId, $user, $document] = $this->massFixture();
        $user->forceFill(['is_superadmin' => false])->save();
        $user->memberships()->where('company_id', $companyId)->update(['active' => false]);
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'preprocesamiento', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('No listo', $item->fresh()->status);
        $this->assertStringContainsString('acceso a la empresa', $item->fresh()->message);
        $this->assertNull($document->fresh()->mass_ready_at);
        $this->assertSame('Parcial', $run->fresh()->status);
    }

    public function test_mass_run_counts_documents_excluded_after_enqueueing_as_skipped(): void
    {
        [$companyId, $user, $document] = $this->massFixture();
        $run = DianSalesMassRun::create(['company_id' => $companyId, 'user_id' => $user->id, 'kind' => 'preprocesamiento', 'total' => 1]);
        $item = DianSalesMassRunDocument::create(['company_id' => $companyId, 'run_id' => $run->id, 'dian_sales_inbox_document_id' => $document->id]);
        $document->update(['mass_excluded' => true]);
        (new ProcessDianSalesMassDocument($companyId, $run->id, $item->id))->handle(app(SalesCausation::class));
        $this->assertSame('Omitido', $item->fresh()->status);
        $this->assertEquals(1, $run->fresh()->skipped);
        $this->assertEquals(0, $run->fresh()->errors);
        $this->assertNull($document->fresh()->mass_ready_at);
    }

    public function test_imported_notes_link_to_the_original_invoice_and_post_without_reemission(): void
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $customerAccount = (string) config('accounting.defaults.customers');
        DB::table('accounts')->insert([
            'company_id' => $companyId, 'code' => $customerAccount, 'name' => 'Clientes', 'level' => 5, 'nature' => 'debito',
            'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['NC', 'ND'] as $type) {
            DB::table('document_types')->insert([
                'company_id' => $companyId, 'type' => $type, 'code' => 'H', 'name' => 'Histórico '.$type,
                'automatic_number' => false, 'electronic_type' => 'NoElectronic', 'consecutive' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $contactId = DB::table('contacts')->insertGetId([
            'company_id' => $companyId, 'identification' => '123456789', 'name' => 'Cliente',
            'is_customer' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $baseId = DB::table('sales_documents')->insertGetId([
            'company_id' => $companyId, 'contact_id' => $contactId, 'type' => 'FV', 'number' => 1,
            'name' => 'FE1', 'date' => '2026-12-01', 'cufe' => $document->cufe, 'status' => 'issued',
            'total' => 1000, 'balance' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['NC' => ['CreditNote', 'CreditNoteTypeCode', '91', 'CreditedQuantity', '8'], 'ND' => ['DebitNote', 'DebitNoteTypeCode', '92', 'DebitedQuantity', '9']] as $type => [$root, $typeTag, $typeCode, $quantityTag, $digit]) {
            $noteXml = str_replace(
                ['Invoice-2', '<Invoice ', '</Invoice>', 'InvoiceLine', 'InvoicedQuantity', 'InvoiceTypeCode>01', 'InvoiceTypeCode>', '<cbc:ID>FE1</cbc:ID>', str_repeat('7', 96)],
                [$root.'-2', '<'.$root.' ', '</'.$root.'>', $root.'Line', $quantityTag, $typeTag.'>'.$typeCode, $typeTag.'>', '<cbc:ID>'.$type.'1</cbc:ID>', str_repeat($digit, 96)],
                $xml
            );
            $noteXml = str_replace('<cac:LegalMonetaryTotal>', '<cac:BillingReference><cac:InvoiceDocumentReference><cbc:UUID>'.$document->cufe.'</cbc:UUID></cac:InvoiceDocumentReference></cac:BillingReference><cac:LegalMonetaryTotal>', $noteXml);
            $note = app(SalesInbox::class)->ingest($noteXml, 'archivo');
            $verification = \Mockery::mock(SalesDocumentVerification::class);
            $verification->shouldReceive('verify')->once()->andReturn(['xml' => $noteXml, 'response' => '<IsValid>true</IsValid>', 'message' => 'Aceptado']);
            $this->app->instance(SalesDocumentVerification::class, $verification);
            $sale = $this->app->make(SalesCausation::class)->cause($note);
            $this->assertSame($type, $sale->type);
            $this->assertEquals($baseId, $sale->related_document_id);
            $this->assertSame('dian', $sale->source);
            $this->assertSame('Accepted', $sale->dian_status);
            try {
                \App\Services\Dian\DianService::forCurrent()->emit($sale);
                $this->fail('Una nota histórica no debe reenviarse.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('no debe enviarse nuevamente', $e->getMessage());
            }
        }
        $this->assertEquals(0, DB::table('sales_documents')->where('id', $baseId)->value('balance'));
    }

    private function massFixture(): array
    {
        $companyId = $this->company();
        Storage::fake('local');
        $user = User::forceCreate([
            'company_id' => $companyId, 'name' => 'Administrador', 'email' => 'admin@example.test',
            'password' => 'unused', 'is_superadmin' => true,
        ]);
        $xml = $this->invoice(str_repeat('7', 96));
        $document = app(SalesInbox::class)->ingest($xml, 'archivo');
        $line = DB::table('dian_sales_inbox_line_items')->where('dian_sales_inbox_document_id', $document->id)->first();
        $accounts = [];
        foreach (['11050501', '41350101'] as $code) {
            $accounts[$code] = DB::table('accounts')->insertGetId([
                'company_id' => $companyId, 'code' => $code, 'name' => $code, 'level' => 5, 'nature' => 'debito',
                'transactional' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('document_types')->insert([
            'company_id' => $companyId, 'type' => 'FV', 'code' => 'H', 'name' => 'Histórico',
            'automatic_number' => false, 'electronic_type' => 'NoElectronic', 'consecutive' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $paymentId = DB::table('payment_methods')->insertGetId([
            'company_id' => $companyId, 'name' => 'Contado', 'type' => 'Otro', 'document_types' => '["FV"]',
            'account_id' => $accounts['11050501'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        DianSalesCustomerRule::create([
            'customer_identification' => '123456789', 'source_key' => $line->source_key, 'target_type' => 'Cuenta contable',
            'account_id' => $accounts['41350101'], 'active' => true,
        ]);
        \App\Models\DianSalesCustomerPayment::create(['customer_identification' => '123456789', 'payment_method_id' => $paymentId]);

        return [$companyId, $user, $document, $xml];
    }

    private function precisionFixture(string $quantity, string $price, string $lineTotal, string $payable): array
    {
        [$companyId, $user, $document, $xml] = $this->massFixture();
        $xml = str_replace(
            ['<cbc:InvoicedQuantity>1</cbc:InvoicedQuantity>', '<cbc:LineExtensionAmount>1000.00</cbc:LineExtensionAmount>', '<cbc:PayableAmount>1000.00</cbc:PayableAmount>', '<cbc:PriceAmount>1000.00</cbc:PriceAmount>'],
            ["<cbc:InvoicedQuantity>{$quantity}</cbc:InvoicedQuantity>", "<cbc:LineExtensionAmount>{$lineTotal}</cbc:LineExtensionAmount>", "<cbc:PayableAmount>{$payable}</cbc:PayableAmount>", "<cbc:PriceAmount>{$price}</cbc:PriceAmount>"],
            $xml,
        );
        Storage::disk('local')->put($document->xml_path, $xml);
        $document->update(['total' => (float) $payable]);

        return [$companyId, $user, $document, $xml];
    }

    private function company(): int
    {
        $id = DB::table('companies')->insertGetId([
            'nit' => '900000001', 'business_name' => 'Empresa de prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
        CurrentCompany::set($id);

        return $id;
    }

    private function invoice(string $key): string
    {
        return <<<XML
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
  <cbc:ID>FE1</cbc:ID><cbc:UUID>{$key}</cbc:UUID><cbc:IssueDate>2026-12-01</cbc:IssueDate><cbc:InvoiceTypeCode>01</cbc:InvoiceTypeCode>
  <cac:AccountingSupplierParty><cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>Empresa</cbc:RegistrationName><cbc:CompanyID>900000001</cbc:CompanyID></cac:PartyTaxScheme></cac:Party></cac:AccountingSupplierParty>
  <cac:AccountingCustomerParty><cac:Party><cac:PartyTaxScheme><cbc:RegistrationName>Cliente</cbc:RegistrationName><cbc:CompanyID>123456789</cbc:CompanyID></cac:PartyTaxScheme></cac:Party></cac:AccountingCustomerParty>
  <cac:LegalMonetaryTotal><cbc:PayableAmount>1000.00</cbc:PayableAmount></cac:LegalMonetaryTotal>
  <cac:InvoiceLine><cbc:InvoicedQuantity>1</cbc:InvoicedQuantity><cbc:LineExtensionAmount>1000.00</cbc:LineExtensionAmount>
    <cac:Item><cbc:Description>Producto externo</cbc:Description><cac:SellersItemIdentification><cbc:ID>EXT-1</cbc:ID></cac:SellersItemIdentification></cac:Item>
    <cac:Price><cbc:PriceAmount>1000.00</cbc:PriceAmount></cac:Price>
  </cac:InvoiceLine>
</Invoice>
XML;
    }
}
