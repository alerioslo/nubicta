<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_document_items', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('dian_sales_inbox_documents', function (Blueprint $table) {
            $table->timestamp('mass_ready_at')->nullable();
            $table->boolean('mass_excluded')->default(false);
            $table->string('mass_message', 500)->nullable();
            $table->string('causation_mode', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dian_sales_inbox_documents', fn (Blueprint $table) => $table->dropColumn(['mass_ready_at', 'mass_excluded', 'mass_message', 'causation_mode']));
        Schema::table('sales_document_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('account_id'));
    }
};
