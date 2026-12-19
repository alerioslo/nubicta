<?php

namespace Tests\Unit;

use App\Http\Controllers\Purchases\DianSupplierMappingController;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class DianSupplierMappingBulkAssignmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
        Schema::create('dian_inbox_line_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('dian_inbox_document_id');
            $table->string('source_key');
        });
        CurrentCompany::set(1);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        Schema::dropIfExists('dian_inbox_line_items');
        Schema::dropIfExists('dian_inbox_documents');

        parent::tearDown();
    }

    public function test_mapping_candidates_are_limited_to_pending_documents_with_the_selected_item(): void
    {
        DB::table('dian_inbox_documents')->insert([
            ['id' => 1, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '90-01', 'supplier_name' => 'Uno'],
            ['id' => 2, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '9001', 'supplier_name' => 'Uno'],
            ['id' => 3, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '8002', 'supplier_name' => 'Dos'],
            ['id' => 4, 'company_id' => 1, 'status' => 'Causada', 'supplier_nit' => '7003', 'supplier_name' => 'Tres'],
            ['id' => 5, 'company_id' => 2, 'status' => 'Pendiente', 'supplier_nit' => '6004', 'supplier_name' => 'Otra empresa'],
            ['id' => 6, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => 'EXT-AB93', 'supplier_name' => 'Extranjero'],
        ]);
        DB::table('dian_inbox_documents')->where('id', 2)->update(['mass_excluded' => true]);
        DB::table('dian_inbox_line_items')->insert([
            ['company_id' => 1, 'dian_inbox_document_id' => 1, 'source_key' => 'item-a'],
            ['company_id' => 1, 'dian_inbox_document_id' => 2, 'source_key' => 'item-a'],
            ['company_id' => 1, 'dian_inbox_document_id' => 3, 'source_key' => 'item-b'],
            ['company_id' => 1, 'dian_inbox_document_id' => 4, 'source_key' => 'item-a'],
            ['company_id' => 2, 'dian_inbox_document_id' => 5, 'source_key' => 'item-a'],
            ['company_id' => 1, 'dian_inbox_document_id' => 6, 'source_key' => 'item-a'],
        ]);

        $controller = new DianSupplierMappingController;
        $candidates = $this->invokePrivate($controller, 'pendingMappingCandidates', ['item-a']);

        $this->assertCount(2, $candidates);
        $this->assertSame(['90-01'], $candidates->firstWhere('supplier_nit', '9001')['document_nits']);
        $this->assertSame(['EXT-AB93'], $candidates->firstWhere('supplier_nit', 'EXTAB93')['document_nits']);
        $this->assertTrue($this->invokePrivate($controller, 'supplierAvailable', ['EXTAB93']));
    }

    public function test_mass_assignment_challenge_is_six_letters_and_consumed_when_verified(): void
    {
        $request = Request::create('/bandeja-dian/reglas/confirmacion-masiva', 'POST', ['kind' => 'mapping']);
        $request->setUserResolver(fn () => (object) ['id' => 10]);
        $session = new Store('test-session', new ArraySessionHandler(120));
        $session->start();
        $request->setLaravelSession($session);

        $response = (new DianSupplierMappingController)->massAssignmentChallenge($request);
        $code = $response->getData()->code;

        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z]{6}$/', $code);
        $this->invokePrivate(new DianSupplierMappingController, 'verifyMassAssignmentChallenge', [$request, 'mapping', $code]);
        $this->expectException(ValidationException::class);
        $this->invokePrivate(new DianSupplierMappingController, 'verifyMassAssignmentChallenge', [$request, 'mapping', $code]);
    }

    public function test_rule_changes_clear_ready_status_for_normalized_supplier_nits(): void
    {
        DB::table('dian_inbox_documents')->insert([
            ['company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '90-01', 'mass_ready_at' => now()],
            ['company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => '8002', 'mass_ready_at' => now()],
            ['company_id' => 1, 'status' => 'Causada', 'supplier_nit' => '90-01', 'mass_ready_at' => now()],
            ['company_id' => 2, 'status' => 'Pendiente', 'supplier_nit' => '90-01', 'mass_ready_at' => now()],
        ]);

        $this->invokePrivate(new DianSupplierMappingController, 'invalidateReady', ['9001']);

        $this->assertNull(DB::table('dian_inbox_documents')->where('company_id', 1)->where('supplier_nit', '90-01')->value('mass_ready_at'));
        $this->assertNotNull(DB::table('dian_inbox_documents')->where('supplier_nit', '8002')->value('mass_ready_at'));
        $this->assertNotNull(DB::table('dian_inbox_documents')->where('status', 'Causada')->value('mass_ready_at'));
        $this->assertNotNull(DB::table('dian_inbox_documents')->where('company_id', 2)->value('mass_ready_at'));
    }

    private function invokePrivate(object $instance, string $method, array $arguments = []): mixed
    {
        $reflection = new ReflectionMethod($instance, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($instance, $arguments);
    }
}
