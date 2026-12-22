<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dian_sales_inbox_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('cufe', 120);
            $table->string('document_class', 4);
            $table->string('related_cufe', 120)->nullable();
            $table->string('number', 40);
            $table->date('issue_date')->nullable();
            $table->string('customer_identification', 40);
            $table->string('customer_name')->nullable();
            $table->decimal('total', 18, 2)->default(0);
            $table->string('status', 20)->default('Pendiente');
            $table->foreignId('sales_document_id')->nullable()->constrained()->nullOnDelete();
            $table->string('xml_path');
            $table->string('source', 20);
            $table->timestamps();
            $table->unique(['company_id', 'cufe'], 'dian_sales_inbox_company_cufe_unique');
            $table->index(['company_id', 'status', 'issue_date'], 'dian_sales_inbox_status_date');
        });

        Schema::create('dian_sales_inbox_line_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dian_sales_inbox_document_id')->constrained('dian_sales_inbox_documents')->cascadeOnDelete();
            $table->unsignedInteger('line_index');
            $table->string('source_key', 72);
            $table->string('source_code', 100)->nullable();
            $table->text('description');
            $table->decimal('quantity', 18, 6)->default(0);
            $table->decimal('price', 18, 6)->default(0);
            $table->decimal('tax_percent', 8, 4)->default(0);
            $table->string('tax_scheme', 10)->nullable();
            $table->timestamps();
            $table->unique(['dian_sales_inbox_document_id', 'line_index'], 'dian_sales_inbox_line_unique');
            $table->index(['company_id', 'source_key'], 'dian_sales_inbox_line_source');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dian_sales_inbox_line_items');
        Schema::dropIfExists('dian_sales_inbox_documents');
    }
};
