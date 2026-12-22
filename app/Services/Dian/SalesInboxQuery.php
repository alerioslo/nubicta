<?php

namespace App\Services\Dian;

use App\Models\DianSalesInboxDocument;
use Illuminate\Database\Eloquent\Builder;

class SalesInboxQuery
{
    public function filtered(array $filters): Builder
    {
        $status = $filters['estado'] ?? 'Pendiente';

        return DianSalesInboxDocument::query()
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('customer_name', 'like', "%$term%")->orWhere('customer_identification', 'like', "$term%")
                ->orWhere('cufe', 'like', "%$term%")->orWhere('number', 'like', "%$term%")))
            ->when($filters['desde'] ?? null, fn ($q, $date) => $q->whereDate('issue_date', '>=', $date))
            ->when($filters['hasta'] ?? null, fn ($q, $date) => $q->whereDate('issue_date', '<=', $date))
            ->when($status === 'Pendiente', fn ($q) => $q->where('status', 'Pendiente'))
            ->when($status === 'PendienteNoExcluido', fn ($q) => $q->where('status', 'Pendiente')->where('mass_excluded', false))
            ->when($status === 'Manual', fn ($q) => $q->where('status', 'Pendiente')->whereNull('mass_ready_at')->where('mass_excluded', false))
            ->when($status === 'Listo', fn ($q) => $q->where('status', 'Pendiente')->whereNotNull('mass_ready_at')->where('mass_excluded', false))
            ->when($status === 'Excluido', fn ($q) => $q->where('status', 'Pendiente')->where('mass_excluded', true))
            ->when($status === 'Causada', fn ($q) => $q->where('status', 'Causada')->where(fn ($w) => $w->whereNull('causation_mode')->orWhere('causation_mode', 'manual')))
            ->when($status === 'CausadaMasiva', fn ($q) => $q->where('status', 'Causada')->where('causation_mode', 'masiva'));
    }
}
