<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DianMassCausationRun extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DianMassCausationRunDocument::class, 'run_id');
    }
}
