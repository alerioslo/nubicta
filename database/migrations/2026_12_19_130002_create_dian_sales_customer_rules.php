<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dian_sales_customer_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('customer_identification', 40);
            $table->string('customer_name')->nullable();
            $table->string('source_key', 72);
            $table->string('source_code', 100)->nullable();
            $table->text('source_description')->nullable();
            $table->string('target_type', 20);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'customer_identification', 'source_key'], 'dian_sales_customer_rule_unique');
        });

        Schema::create('dian_sales_customer_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('customer_identification', 40);
            $table->string('customer_name')->nullable();
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'customer_identification'], 'dian_sales_customer_payment_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dian_sales_customer_payments');
        Schema::dropIfExists('dian_sales_customer_rules');
    }
};
