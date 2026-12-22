<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class GlobalCompany
{
    public const ID = 0;

    public static function ensureExists(): void
    {
        if (DB::table('companies')->where('id', self::ID)->exists()) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        $sqlMode = null;
        if ($driver === 'mysql') {
            $sqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
            if (! in_array('NO_AUTO_VALUE_ON_ZERO', explode(',', $sqlMode), true)) {
                DB::statement('SET SESSION sql_mode = ?', [$sqlMode === '' ? 'NO_AUTO_VALUE_ON_ZERO' : "$sqlMode,NO_AUTO_VALUE_ON_ZERO"]);
            } else {
                $sqlMode = null;
            }
        }

        try {
            DB::table('companies')->insert([
                'id' => self::ID,
                'nit' => '000000000',
                'business_name' => 'Global',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            if ($sqlMode !== null) {
                DB::statement('SET SESSION sql_mode = ?', [$sqlMode]);
            }
        }
    }
}
