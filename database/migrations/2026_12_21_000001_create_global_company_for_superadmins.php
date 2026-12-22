<?php

use App\Support\GlobalCompany;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'is_superadmin')
            || ! Schema::hasColumn('users', 'company_id')
            || ! DB::table('users')->where('is_superadmin', true)->exists()) {
            return;
        }

        GlobalCompany::ensureExists();
        DB::table('users')->where('is_superadmin', true)->update(['company_id' => GlobalCompany::ID]);
    }

    public function down(): void
    {
        // La compañia global puede contener parametros y usuarios que no deben borrarse al revertir.
    }
};
