<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class DianSupplierMappingRule extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'import_metadata' => 'array', 'source_missing' => 'boolean', 'target_missing' => 'boolean'];
    }

    public static function sourceKey(?string $code, string $description): string
    {
        $code = mb_strtoupper(trim((string) $code));
        if ($code !== '') {
            return 'c:'.hash('sha256', $code);
        }

        $description = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $description) ?? ''));

        return 'd:'.hash('sha256', $description);
    }
}
