<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'dian_supplier_mapping_rules',
        'dian_supplier_payment_rules',
        'dian_sales_product_mappings',
        'dian_sales_customer_rules',
        'dian_sales_customer_payments',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->json('import_metadata')->nullable();
                $table->boolean('source_missing')->default(false);
                $table->boolean('target_missing')->default(false);
                $table->text('validation_message')->nullable();
            });
        }

        foreach (['dian_supplier_payment_rules', 'dian_sales_product_mappings', 'dian_sales_customer_payments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->boolean('active')->default(true);
            });
        }

        Schema::table('dian_sales_product_mappings', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
            $table->foreignId('product_id')->nullable()->change();
            $table->foreign('product_id', 'dian_sales_product_mappings_product_id_foreign')
                ->references('id')->on('products')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('dian_sales_product_mappings')->whereNull('product_id')->exists()) {
            throw new RuntimeException('No se puede revertir la importación de reglas DIAN mientras haya mapeos de productos sin destino.');
        }

        Schema::table('dian_sales_product_mappings', function (Blueprint $table) {
            $table->dropForeign('dian_sales_product_mappings_product_id_foreign');
            $table->foreignId('product_id')->nullable(false)->change();
            $table->foreign('product_id', 'dian_sales_product_mappings_product_id_foreign')
                ->references('id')->on('products')->cascadeOnDelete();
        });

        foreach (['dian_sales_customer_payments', 'dian_sales_product_mappings', 'dian_supplier_payment_rules'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('active');
            });
        }

        foreach (array_reverse($this->tables) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['import_metadata', 'source_missing', 'target_missing', 'validation_message']);
            });
        }
    }
};
