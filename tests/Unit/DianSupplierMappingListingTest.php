<?php

namespace Tests\Unit;

use App\Http\Controllers\Purchases\DianSupplierMappingController;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DianSupplierMappingListingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('dian_supplier_mapping_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('supplier_nit');
            $table->string('supplier_name')->nullable();
            $table->string('source_key');
            $table->string('source_code')->nullable();
            $table->text('source_description')->nullable();
            $table->string('target_type')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('fixed_asset_id')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('source_missing')->default(false);
            $table->boolean('target_missing')->default(false);
            $table->text('validation_message')->nullable();
            $table->text('import_metadata')->nullable();
            $table->string('origin')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('dian_inbox_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('status');
            $table->string('supplier_nit')->nullable();
            $table->string('supplier_name')->nullable();
            $table->boolean('mass_excluded')->default(false);
            $table->timestamp('mass_ready_at')->nullable();
            $table->timestamps();
        });
        foreach (['products', 'accounts', 'fixed_assets'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('code')->nullable();
                $table->string('name');
                if ($name === 'accounts') {
                    $table->boolean('active')->default(true);
                    $table->boolean('transactional')->default(true);
                }
            });
        }
        Schema::create('dian_supplier_payment_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('supplier_nit');
            $table->string('supplier_name')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('source_missing')->default(false);
            $table->boolean('target_missing')->default(false);
            $table->text('validation_message')->nullable();
            $table->text('import_metadata')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->boolean('active');
            $table->text('document_types')->nullable();
        });

        CurrentCompany::set(1);
        DB::table('dian_inbox_documents')->insert([
            ['company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '100', 'supplier_name' => 'Alpha'],
            ['company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '200', 'supplier_name' => 'Beta'],
            ['company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '300', 'supplier_name' => 'Gamma'],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'company_id' => 1, 'code' => 'P-1', 'name' => 'Destino azul'],
        ]);
        DB::table('accounts')->insert([
            ['id' => 1, 'company_id' => 1, 'code' => '5105', 'name' => 'Gastos varios', 'active' => true, 'transactional' => true],
            ['id' => 2, 'company_id' => 1, 'code' => '5110', 'name' => 'Gastos bancarios', 'active' => true, 'transactional' => true],
        ]);
        DB::table('dian_supplier_mapping_rules')->insert([
            ['company_id' => 1, 'supplier_nit' => '200', 'supplier_name' => 'Beta', 'source_key' => 'default', 'source_code' => null, 'source_description' => null, 'target_type' => 'Cuenta contable', 'product_id' => null, 'account_id' => null, 'fixed_asset_id' => null, 'active' => false, 'origin' => 'usuario'],
            ['company_id' => 1, 'supplier_nit' => '300', 'supplier_name' => 'Gamma', 'source_key' => 'default', 'source_code' => null, 'source_description' => null, 'target_type' => 'Cuenta contable', 'product_id' => null, 'account_id' => null, 'fixed_asset_id' => null, 'active' => true, 'origin' => 'usuario'],
            ['company_id' => 1, 'supplier_nit' => '300', 'supplier_name' => 'Gamma', 'source_key' => 'item-2', 'source_code' => 'SKU-2', 'source_description' => 'Zeta', 'target_type' => 'Producto', 'product_id' => 1, 'account_id' => null, 'fixed_asset_id' => null, 'active' => false, 'origin' => 'usuario'],
            ['company_id' => 1, 'supplier_nit' => '300', 'supplier_name' => 'Gamma', 'source_key' => 'item-1', 'source_code' => 'SKU-1', 'source_description' => 'Alfa', 'target_type' => 'Producto', 'product_id' => 1, 'account_id' => null, 'fixed_asset_id' => null, 'active' => true, 'origin' => 'ia'],
        ]);
        DB::table('payment_methods')->insert([
            ['id' => 1, 'company_id' => 1, 'name' => 'Transferencia', 'active' => true, 'document_types' => '["FC"]'],
            ['id' => 2, 'company_id' => 1, 'name' => 'Inactiva', 'active' => false, 'document_types' => '["FC"]'],
            ['id' => 3, 'company_id' => 1, 'name' => 'Tarjeta', 'active' => true, 'document_types' => '["FC"]'],
        ]);
        DB::table('dian_supplier_payment_rules')->insert([
            ['company_id' => 1, 'supplier_nit' => '200', 'supplier_name' => 'Beta', 'payment_method_id' => 2],
            ['company_id' => 1, 'supplier_nit' => '300', 'supplier_name' => 'Gamma', 'payment_method_id' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        foreach (['payment_methods', 'dian_supplier_payment_rules', 'fixed_assets', 'accounts', 'products', 'dian_inbox_documents', 'dian_supplier_mapping_rules'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_mapping_list_includes_missing_defaults_and_filters_items_by_destination(): void
    {
        $controller = new DianSupplierMappingController;
        $all = $this->invokeQuery($controller, 'mappingRowsQuery', ['supplier_nit' => '', 'item' => '', 'origen' => '', 'estado' => ''])->get();

        $this->assertSame(
            ['100:default', '200:default', '300:default', '300:item-1', '300:item-2'],
            $all->map(fn ($row) => $row->supplier_nit.':'.$row->source_key)->all()
        );
        $pending = $this->invokeQuery($controller, 'mappingRowsQuery', ['supplier_nit' => '', 'item' => '', 'origen' => '', 'estado' => 'pendiente'])->get();
        $this->assertSame(['100'], $pending->pluck('supplier_nit')->all());

        $destinationSearch = $this->invokeQuery($controller, 'mappingRowsQuery', ['supplier_nit' => '', 'item' => 'Destino azul', 'origen' => '', 'estado' => ''])->get();
        $this->assertCount(2, $destinationSearch);
        $this->assertSame(['item-1', 'item-2'], $destinationSearch->pluck('source_key')->all());
    }

    public function test_payment_list_separates_inactive_methods_from_pending_methods(): void
    {
        $rows = $this->invokeQuery(new DianSupplierMappingController, 'paymentRowsQuery', [
            'supplier_nit' => '', 'payment_q' => '', 'payment_estado' => '',
        ])->get();

        $this->assertSame(
            ['100:pendiente', '200:inactiva', '300:activa'],
            $rows->map(fn ($row) => $row->supplier_nit.':'.$row->row_status)->all()
        );

        $inactive = $this->invokeQuery(new DianSupplierMappingController, 'paymentRowsQuery', [
            'supplier_nit' => '', 'payment_q' => '', 'payment_estado' => 'inactiva',
        ])->get();
        $this->assertSame(['200'], $inactive->pluck('supplier_nit')->all());

        $pending = $this->invokeQuery(new DianSupplierMappingController, 'paymentRowsQuery', [
            'supplier_nit' => '', 'payment_q' => '', 'payment_estado' => 'pendiente',
        ])->get();
        $this->assertSame(['100'], $pending->pluck('supplier_nit')->all());
    }

    public function test_pending_mapping_and_payment_rows_ignore_excluded_documents(): void
    {
        DB::table('dian_inbox_documents')->where('supplier_nit', '100')->update(['mass_excluded' => true]);
        $mappingRows = $this->invokeQuery(new DianSupplierMappingController, 'mappingRowsQuery', [
            'supplier_nit' => '', 'item' => '', 'origen' => '', 'estado' => '',
        ])->get();
        $paymentRows = $this->invokeQuery(new DianSupplierMappingController, 'paymentRowsQuery', [
            'supplier_nit' => '', 'payment_q' => '', 'payment_estado' => '',
        ])->get();

        $this->assertFalse($mappingRows->contains(fn ($row) => $row->supplier_nit === '100' && $row->row_type === 'pendiente'));
        $this->assertFalse($paymentRows->contains(fn ($row) => $row->supplier_nit === '100' && $row->row_type === 'pendiente'));
    }

    public function test_mapping_and_payment_lists_use_independent_page_sizes(): void
    {
        $request = Request::create('/bandeja-dian/reglas', 'GET', [
            'rules_per_page' => 50,
            'payments_per_page' => 10,
        ]);
        $request->setUserResolver(fn () => new class
        {
            public function can(string $ability): bool
            {
                return $ability === 'compras.ver';
            }
        });
        $request->headers->set('X-Inertia', 'true');

        $response = (new DianSupplierMappingController)->index($request);
        $props = $response->toResponse($request)->getData(true)['props'];

        $this->assertSame(50, $props['rules']['per_page']);
        $this->assertSame(10, $props['payments']['per_page']);
    }

    public function test_saving_an_existing_default_mapping_replaces_its_destination(): void
    {
        $controller = new DianSupplierMappingController;
        $controller->saveRule($this->authenticatedRequest([
            'supplier_nit' => '100', 'supplier_name' => 'Alpha', 'source_key' => '', 'target_type' => 'Cuenta contable', 'target_id' => 1,
        ]));
        $controller->saveRule($this->authenticatedRequest([
            'supplier_nit' => '100', 'supplier_name' => 'Alpha', 'source_key' => '', 'target_type' => 'Cuenta contable', 'target_id' => 2,
        ]));

        $this->assertSame(1, DB::table('dian_supplier_mapping_rules')->where('supplier_nit', '100')->where('source_key', 'default')->count());
        $this->assertDatabaseHas('dian_supplier_mapping_rules', [
            'supplier_nit' => '100', 'source_key' => 'default', 'account_id' => 2,
        ]);
    }

    public function test_saving_an_existing_payment_rule_replaces_its_payment_method(): void
    {
        $controller = new DianSupplierMappingController;
        $controller->savePayment($this->authenticatedRequest([
            'supplier_nit' => '100', 'supplier_name' => 'Alpha', 'payment_method_id' => 1,
        ]));
        $controller->savePayment($this->authenticatedRequest([
            'supplier_nit' => '100', 'supplier_name' => 'Alpha', 'payment_method_id' => 3,
        ]));

        $this->assertSame(1, DB::table('dian_supplier_payment_rules')->where('supplier_nit', '100')->count());
        $this->assertDatabaseHas('dian_supplier_payment_rules', [
            'supplier_nit' => '100', 'payment_method_id' => 3,
        ]);
    }

    public function test_deleting_a_payment_rule_removes_it_and_invalidates_supplier_readiness(): void
    {
        DB::table('dian_inbox_documents')->where('supplier_nit', '200')->update(['mass_ready_at' => now()]);

        (new DianSupplierMappingController)->deletePayment(1);

        $this->assertDatabaseMissing('dian_supplier_payment_rules', ['id' => 1]);
        $this->assertDatabaseHas('dian_supplier_payment_rules', ['id' => 2, 'supplier_nit' => '300']);
        $this->assertNull(DB::table('dian_inbox_documents')->where('supplier_nit', '200')->value('mass_ready_at'));
    }

    public function test_mass_assignment_is_rejected_for_item_specific_mapping_rules(): void
    {
        $this->expectException(ValidationException::class);
        (new DianSupplierMappingController)->saveRule($this->authenticatedRequest([
            'supplier_nit' => '100', 'supplier_name' => 'Alpha', 'source_key' => 'item-1',
            'target_type' => 'Cuenta contable', 'target_id' => 1, 'mass_assign' => true,
        ]));
    }

    private function authenticatedRequest(array $data): Request
    {
        $request = Request::create('/bandeja-dian/reglas', 'POST', $data);
        $request->setUserResolver(fn () => (object) ['id' => 7]);

        return $request;
    }

    private function invokeQuery(object $controller, string $method, array $filters)
    {
        $reflection = new \ReflectionMethod($controller, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($controller, $filters);
    }
}
