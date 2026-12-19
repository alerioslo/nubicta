<?php

namespace Tests\Unit;

use App\Http\Controllers\Purchases\DianInboxController;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            $table->timestamp('mass_ready_at')->nullable();
            $table->string('causation_mode')->nullable();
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
        $this->assertSame([1], $default);
    }

    private function filteredDocuments(DianInboxController $controller, array $filters)
    {
        $method = new ReflectionMethod($controller, 'filteredDocuments');
        $method->setAccessible(true);

        return $method->invoke($controller, $filters);
    }
}
