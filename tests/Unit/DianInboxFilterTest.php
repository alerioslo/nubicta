<?php

namespace Tests\Unit;

use App\Http\Controllers\Purchases\DianInboxController;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class DianInboxFilterTest extends TestCase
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
            $table->string('cufe')->nullable();
            $table->string('number')->nullable();
            $table->date('issue_date')->nullable();
            $table->boolean('mass_excluded')->default(false);
            $table->string('mass_exclusion_reason')->nullable();
            $table->unsignedBigInteger('mass_excluded_by')->nullable();
            $table->timestamp('mass_excluded_at')->nullable();
            $table->timestamp('mass_ready_at')->nullable();
            $table->string('causation_mode')->nullable();
            $table->timestamps();
        });
        CurrentCompany::set(1);
        DB::table('dian_inbox_documents')->insert([
            ['company_id' => 1, 'status' => 'Pendiente', 'mass_ready_at' => null, 'causation_mode' => null],
            ['company_id' => 1, 'status' => 'Pendiente', 'mass_ready_at' => now(), 'causation_mode' => null],
            ['company_id' => 1, 'status' => 'Causada', 'mass_ready_at' => null, 'causation_mode' => 'manual'],
            ['company_id' => 1, 'status' => 'Causada', 'mass_ready_at' => null, 'causation_mode' => 'masiva'],
            ['company_id' => 2, 'status' => 'Pendiente', 'mass_ready_at' => null, 'causation_mode' => null],
        ]);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        Schema::dropIfExists('dian_mass_causation_run_documents');
        Schema::dropIfExists('dian_mass_causation_runs');
        Schema::dropIfExists('dian_inbox_documents');

        parent::tearDown();
    }

    public function test_all_state_returns_all_company_documents_while_missing_state_defaults_to_pending(): void
    {
        $controller = new DianInboxController;
        $all = $this->filteredDocuments($controller, ['estado' => 'Todos'])->pluck('id')->all();
        $default = $this->filteredDocuments($controller, [])->pluck('id')->all();
        sort($all);
        sort($default);

        $this->assertSame([1, 2, 3, 4], $all);
        $this->assertSame([1, 2], $default);
    }

    public function test_manual_filter_shows_pending_documents_not_ready_for_mass_causation(): void
    {
        DB::table('dian_inbox_documents')->insert([
            'id' => 10, 'company_id' => 1, 'status' => 'Pendiente', 'mass_excluded' => true,
        ]);
        $controller = new DianInboxController;
        $pending = $this->filteredDocuments($controller, ['estado' => 'Pendiente'])->orderBy('id')->pluck('id')->all();
        $manual = $this->filteredDocuments($controller, ['estado' => 'Manual'])->orderBy('id')->pluck('id')->all();
        $ready = $this->filteredDocuments($controller, ['estado' => 'Listo'])->orderBy('id')->pluck('id')->all();

        $this->assertSame([1, 2, 10], $pending);
        $this->assertSame([1, 10], $manual);
        $this->assertSame([2], $ready);
    }

    public function test_preprocessing_from_both_pending_filters_respects_search_and_skips_ready_documents(): void
    {
        Schema::create('dian_mass_causation_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind');
            $table->string('status');
            $table->text('filters')->nullable();
            $table->unsignedInteger('total');
            $table->timestamps();
        });
        Schema::create('dian_mass_causation_run_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('dian_inbox_document_id');
            $table->string('status');
            $table->timestamps();
        });
        DB::table('dian_inbox_documents')->whereIn('id', [1, 2])->update(['supplier_name' => 'Proveedor A', 'issue_date' => '2026-01-15']);
        DB::table('dian_inbox_documents')->insert([
            'id' => 10, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_name' => 'Proveedor A', 'issue_date' => '2026-02-15',
        ]);
        Auth::shouldReceive('id')->andReturn(7);
        Bus::fake();
        foreach (['Pendiente', 'Manual'] as $status) {
            $request = Request::create('/', 'POST', [
                'estado' => $status, 'q' => 'Proveedor A', 'desde' => '2026-01-01', 'hasta' => '2026-01-31',
            ]);
            (new DianInboxController)->preprocessMass($request);
        }

        $this->assertSame([1, 1], DB::table('dian_mass_causation_run_documents')->orderBy('id')->pluck('dian_inbox_document_id')->all());
        $this->assertSame([1, 1], DB::table('dian_mass_causation_runs')->orderBy('id')->pluck('total')->all());
    }

    public function test_inclusion_and_exclusion_update_pending_documents_of_the_same_supplier_only(): void
    {
        DB::table('dian_inbox_documents')->insert([
            ['id' => 10, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => 'EXT-123', 'mass_ready_at' => now()],
            ['id' => 11, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => 'ext 123', 'mass_ready_at' => null],
            ['id' => 12, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => 'EXT-124', 'mass_ready_at' => null],
            ['id' => 13, 'company_id' => 2, 'status' => 'Pendiente', 'supplier_nit' => 'EXT-123', 'mass_ready_at' => null],
            ['id' => 14, 'company_id' => 1, 'status' => 'Causada', 'supplier_nit' => 'EXT-123', 'mass_ready_at' => null],
        ]);
        Auth::shouldReceive('id')->andReturn(7);
        $controller = new DianInboxController;
        $controller->excludeFromMass(Request::create('/', 'POST', ['excluded' => true, 'reason' => 'Revisión']), 10);

        foreach ([10, 11] as $id) {
            $this->assertDatabaseHas('dian_inbox_documents', [
                'id' => $id, 'mass_excluded' => true, 'mass_exclusion_reason' => 'Revisión',
                'mass_excluded_by' => 7, 'mass_ready_at' => null,
            ]);
        }
        foreach ([12, 13, 14] as $id) {
            $this->assertDatabaseHas('dian_inbox_documents', ['id' => $id, 'mass_excluded' => false]);
        }

        DB::table('dian_inbox_documents')->insert([
            'id' => 15, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_nit' => 'EXT-123', 'mass_ready_at' => now(),
        ]);
        $controller->excludeFromMass(Request::create('/', 'POST', ['excluded' => false]), 11);
        foreach ([10, 11] as $id) {
            $this->assertDatabaseHas('dian_inbox_documents', [
                'id' => $id, 'mass_excluded' => false, 'mass_exclusion_reason' => null,
                'mass_excluded_by' => null, 'mass_excluded_at' => null, 'mass_ready_at' => null,
            ]);
        }
        $this->assertNotNull(DB::table('dian_inbox_documents')->where('id', 15)->value('mass_ready_at'));
    }

    public function test_excluded_filter_respects_company_status_search_and_dates(): void
    {
        DB::table('dian_inbox_documents')->insert([
            ['id' => 10, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_name' => 'Proveedor A', 'mass_excluded' => true, 'issue_date' => '2026-01-15'],
            ['id' => 11, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_name' => 'Proveedor A', 'mass_excluded' => true, 'issue_date' => '2026-02-15'],
            ['id' => 12, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_name' => 'Proveedor B', 'mass_excluded' => true, 'issue_date' => '2026-01-15'],
            ['id' => 13, 'company_id' => 1, 'status' => 'Pendiente', 'supplier_name' => 'Proveedor A', 'mass_excluded' => false, 'issue_date' => '2026-01-15'],
            ['id' => 14, 'company_id' => 1, 'status' => 'Causada', 'supplier_name' => 'Proveedor A', 'mass_excluded' => true, 'issue_date' => '2026-01-15'],
            ['id' => 15, 'company_id' => 2, 'status' => 'Pendiente', 'supplier_name' => 'Proveedor A', 'mass_excluded' => true, 'issue_date' => '2026-01-15'],
        ]);

        $ids = $this->filteredDocuments(new DianInboxController, [
            'estado' => 'Excluido', 'q' => 'Proveedor A', 'desde' => '2026-01-01', 'hasta' => '2026-01-31',
        ])->pluck('id')->all();
        $this->assertSame([10], $ids);
    }

    public function test_pending_not_excluded_filter_includes_ready_and_manual_but_not_excluded_or_caused_documents(): void
    {
        DB::table('dian_inbox_documents')->insert([
            ['id' => 10, 'company_id' => 1, 'status' => 'Pendiente', 'mass_excluded' => true, 'mass_ready_at' => null],
            ['id' => 11, 'company_id' => 1, 'status' => 'Pendiente', 'mass_excluded' => false, 'mass_ready_at' => now()],
            ['id' => 12, 'company_id' => 1, 'status' => 'Causada', 'mass_excluded' => false, 'mass_ready_at' => null],
            ['id' => 13, 'company_id' => 2, 'status' => 'Pendiente', 'mass_excluded' => false, 'mass_ready_at' => null],
        ]);

        $ids = $this->filteredDocuments(new DianInboxController, ['estado' => 'PendienteNoExcluido'])
            ->orderBy('id')->pluck('id')->all();

        $this->assertSame([1, 2, 11], $ids);
    }

    public function test_missing_supplier_identifier_cannot_update_other_documents(): void
    {
        $this->expectException(ValidationException::class);
        (new DianInboxController)->excludeFromMass(Request::create('/', 'POST', ['excluded' => true]), 1);
    }

    private function filteredDocuments(DianInboxController $controller, array $filters)
    {
        $method = new ReflectionMethod($controller, 'filteredDocuments');
        $method->setAccessible(true);

        return $method->invoke($controller, $filters);
    }
}
