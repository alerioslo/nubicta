<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class DianSalesInboxDocument extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['issue_date' => 'date', 'total' => 'decimal:2', 'mass_ready_at' => 'datetime', 'mass_excluded' => 'boolean'];
    }
}
