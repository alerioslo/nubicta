<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Factura electronica recibida de un proveedor (Bandeja DIAN / Causacion automatica). */
class DianInboxDocument extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date', 'total' => 'decimal:2', 'product_matches' => 'array',
            'mass_excluded' => 'boolean', 'mass_excluded_at' => 'datetime', 'mass_ready_at' => 'datetime',
        ];
    }

    public function relatedDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_cufe', 'cufe');
    }
}
