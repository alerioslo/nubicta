<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DianSalesMassRun extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    public function documents(): HasMany
    {
        return $this->hasMany(DianSalesMassRunDocument::class, 'run_id');
    }
}
