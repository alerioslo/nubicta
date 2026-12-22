<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dian_sales_mass_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('status', 30)->default('En cola');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('ready')->default(0);
            $table->unsignedInteger('caused')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->text('observations')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status', 'created_at'], 'dian_sales_mass_runs_status_idx');
        });
        Schema::create('dian_sales_mass_run_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('dian_sales_mass_runs')->cascadeOnDelete();
            $table->foreignId('dian_sales_inbox_document_id')->constrained('dian_sales_inbox_documents', indexName: 'dian_sales_mass_run_inbox_fk')->cascadeOnDelete();
            $table->string('status', 30)->default('En cola');
            $table->text('message')->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'dian_sales_inbox_document_id'], 'dian_sales_mass_run_document_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dian_sales_mass_run_documents');
        Schema::dropIfExists('dian_sales_mass_runs');
    }
};
