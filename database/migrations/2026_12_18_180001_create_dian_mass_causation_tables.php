<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dian_supplier_payment_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_nit', 20);
            $table->string('supplier_name')->nullable();
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'supplier_nit']);
        });

        Schema::create('dian_supplier_mapping_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_nit', 20);
            $table->string('supplier_name')->nullable();
            $table->string('source_key', 72);
            $table->string('source_code', 100)->nullable();
            $table->text('source_description')->nullable();
            $table->string('target_type', 20);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('fixed_asset_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->string('origin', 10)->default('usuario');
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->string('ai_model')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'supplier_nit', 'source_key'], 'dian_supplier_rules_unique');
            $table->index(['company_id', 'supplier_nit', 'active']);
            $table->index(['company_id', 'origin', 'active']);
        });

        Schema::create('dian_inbox_line_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dian_inbox_document_id')->constrained('dian_inbox_documents')->cascadeOnDelete();
            $table->unsignedInteger('line_index');
            $table->string('source_key', 72);
            $table->string('source_code', 100)->nullable();
            $table->text('description');
            $table->decimal('quantity', 18, 6)->default(0);
            $table->decimal('price', 18, 6)->default(0);
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('tax', 18, 2)->default(0);
            $table->string('tax_scheme', 10)->nullable();
            $table->decimal('tax_percent', 8, 4)->default(0);
            $table->timestamps();
            $table->unique(['dian_inbox_document_id', 'line_index']);
            $table->index(['company_id', 'source_key']);
        });

        Schema::create('dian_mass_causation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('status', 30)->default('En cola');
            $table->json('filters')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('ready')->default(0);
            $table->unsignedInteger('caused')->default(0);
            $table->unsignedInteger('excluded')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->text('observations')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status', 'created_at']);
        });

        Schema::create('dian_mass_causation_run_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('dian_mass_causation_runs')->cascadeOnDelete();
            $table->foreignId('dian_inbox_document_id')->constrained('dian_inbox_documents')->cascadeOnDelete();
            $table->string('status', 30)->default('En cola');
            $table->text('message')->nullable();
            $table->json('mapping_snapshot')->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'dian_inbox_document_id'], 'dian_mass_run_doc_unique');
            $table->index(['company_id', 'dian_inbox_document_id', 'status'], 'dian_mass_run_doc_status_idx');
        });

        Schema::table('dian_inbox_documents', function (Blueprint $table) {
            $table->boolean('mass_excluded')->default(false);
            $table->string('mass_exclusion_reason', 500)->nullable();
            $table->foreignId('mass_excluded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('mass_excluded_at')->nullable();
            $table->timestamp('mass_ready_at')->nullable();
            $table->string('causation_mode', 12)->nullable();
            $table->index(['company_id', 'status', 'mass_ready_at', 'issue_date'], 'dian_inbox_mass_filter');
        });
    }

    public function down(): void
    {
        Schema::table('dian_inbox_documents', function (Blueprint $table) {
            $table->dropIndex('dian_inbox_mass_filter');
            $table->dropConstrainedForeignId('mass_excluded_by');
            $table->dropColumn(['mass_excluded', 'mass_exclusion_reason', 'mass_excluded_at', 'mass_ready_at', 'causation_mode']);
        });
        Schema::dropIfExists('dian_mass_causation_run_documents');
        Schema::dropIfExists('dian_mass_causation_runs');
        Schema::dropIfExists('dian_inbox_line_items');
        Schema::dropIfExists('dian_supplier_mapping_rules');
        Schema::dropIfExists('dian_supplier_payment_rules');
    }
};
