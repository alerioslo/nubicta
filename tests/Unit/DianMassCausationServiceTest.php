<?php

namespace Tests\Unit;

use App\Models\DianInboxDocument;
use App\Models\DianSupplierMappingRule;
use App\Services\Documents\TradeRegistrar;
use App\Services\Purchases\DianMassCausationService;
use App\Services\Purchases\InvoiceProductMatcher;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class DianMassCausationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->boolean('active');
            $table->boolean('transactional');
            $table->string('code');
        });
        Schema::create('account_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('inventory_account_id')->nullable();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('account_group_id')->nullable();
        });
        Schema::create('dian_supplier_mapping_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('supplier_nit');
            $table->string('source_key');
            $table->string('target_type');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('fixed_asset_id')->nullable();
            $table->boolean('active')->default(true);
        });
        Schema::create('dian_supplier_payment_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('supplier_nit');
            $table->unsignedBigInteger('payment_method_id');
            $table->boolean('active')->default(true);
        });
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->boolean('active');
            $table->text('document_types');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->boolean('due_date')->default(false);
        });

        CurrentCompany::set(1);
        DB::table('accounts')->insert(['id' => 28, 'company_id' => 1, 'active' => true, 'transactional' => true, 'code' => '143505']);
        DB::table('account_groups')->insert(['id' => 8, 'company_id' => 1, 'inventory_account_id' => 28]);
        DB::table('products')->insert(['id' => 7, 'company_id' => 1, 'account_group_id' => 8]);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        foreach (['payment_methods', 'dian_supplier_payment_rules', 'dian_supplier_mapping_rules', 'products', 'account_groups', 'accounts'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_default_product_rule_resolves_rounding_to_the_products_purchase_account(): void
    {
        $service = (new \ReflectionClass(DianMassCausationService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($service, 'ruleLedgerAccount');
        $rule = new DianSupplierMappingRule([
            'target_type' => 'Producto',
            'product_id' => 7,
        ]);

        $this->assertSame(28, $method->invoke($service, $rule));
    }

    public function test_mass_preprocessing_accounts_for_invoice_level_charges_using_the_default_rule(): void
    {
        DB::table('dian_supplier_mapping_rules')->insert([
            'company_id' => 1, 'supplier_nit' => '901100782', 'source_key' => 'default',
            'target_type' => 'Cuenta contable', 'account_id' => 28, 'active' => true,
        ]);
        DB::table('dian_supplier_payment_rules')->insert([
            'company_id' => 1, 'supplier_nit' => '901100782', 'payment_method_id' => 1,
        ]);
        DB::table('payment_methods')->insert([
            'id' => 1, 'company_id' => 1, 'active' => true, 'document_types' => '["FC"]',
            'account_id' => 28, 'due_date' => false,
        ]);

        $inbox = new class(new SupplierInvoiceParser, new InvoiceProductMatcher) extends PurchaseInbox
        {
            public function parse(DianInboxDocument $document): array
            {
                return [
                    'supplier' => ['nit' => '901100782'], 'lines' => [
                        ['code' => 'SKU-1', 'description' => 'Producto', 'extra_taxes' => []],
                    ],
                    'due_date' => null,
                ];
            }

            public function initial(DianInboxDocument $document): array
            {
                return [
                    'items' => [
                        ['type' => 'Producto', 'item_id' => 7, 'quantity' => 1, 'price' => 100, 'discount' => 0, 'tax_id' => null],
                        ['type' => 'Cuenta contable', 'item_id' => null, 'description' => 'Ser Voluntario', 'quantity' => 1, 'price' => 15, 'discount' => 0, 'tax_id' => null],
                    ],
                    'import_tax_warnings' => [], 'payments' => [],
                ];
            }

            public function canCause(DianInboxDocument $document): bool
            {
                return true;
            }
        };
        $registrar = \Mockery::mock(TradeRegistrar::class);
        $registrar->shouldReceive('calculate')->once()->withArgs(function (array $data, bool $purchase) {
            $this->assertTrue($purchase);
            $this->assertSame(28, $data['items'][1]['account_id']);
            $this->assertSame(15, $data['items'][1]['price']);

            return true;
        })->andReturn(['total' => 115]);

        $service = new DianMassCausationService($inbox, $registrar);
        $result = $service->prepare(new DianInboxDocument([
            'status' => 'Pendiente', 'mass_excluded' => false, 'supplier_nit' => '901100782',
            'document_class' => 'FC', 'total' => 115,
        ]));

        $this->assertTrue($result['ready']);
    }
}
