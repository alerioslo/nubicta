<?php

namespace App\Services\Purchases;

use App\Models\DianMassCausationRun;
use App\Models\DianMassCausationRunDocument;
use Illuminate\Support\Facades\DB;

class DianMassCausationRunTracker
{
    public function finish(int $companyId, int $runId, int $runDocumentId, string $status, string $message, ?array $snapshot = null): void
    {
        DB::transaction(function () use ($companyId, $runId, $runDocumentId, $status, $message, $snapshot) {
            $item = DianMassCausationRunDocument::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($runDocumentId);
            if ($item->status !== 'En cola' && $item->status !== 'Procesando') {
                return;
            }
            $item->update(['status' => $status, 'message' => $message, 'mapping_snapshot' => $snapshot ?? $item->mapping_snapshot]);
            $run = DianMassCausationRun::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($runId);
            $run->processed = min($run->total, $run->processed + 1);
            $run->ready += $status === 'Listo' ? 1 : 0;
            $run->caused += $status === 'Causado' ? 1 : 0;
            $run->excluded += $status === 'Excluido' ? 1 : 0;
            $run->errors += $status === 'Fallido' ? 1 : 0;
            $run->status = $run->processed >= $run->total
                ? ($run->errors ? 'Completada con errores' : 'Completada')
                : 'Procesando';
            $run->started_at ??= now();
            if ($run->processed >= $run->total) {
                $run->completed_at = now();
            }
            $run->observations = "Procesados {$run->processed} de {$run->total}; listos: {$run->ready}; causados: {$run->caused}; excluidos: {$run->excluded}; errores: {$run->errors}.";
            $run->save();
        });
    }
}
