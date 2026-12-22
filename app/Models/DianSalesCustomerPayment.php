<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class DianSalesCustomerPayment extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'import_metadata' => 'array', 'source_missing' => 'boolean', 'target_missing' => 'boolean'];
    }
}
