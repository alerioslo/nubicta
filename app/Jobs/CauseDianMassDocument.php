<?php

namespace App\Jobs;

use App\Models\DianInboxDocument;
use App\Models\DianMassCausationRunDocument;
use App\Services\Purchases\DianMassCausationRunTracker;
use App\Services\Purchases\DianMassCausationService;
use App\Support\CurrentCompany;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

class CauseDianMassDocument implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public readonly int $companyId,
        public readonly int $runId,
        public readonly int $runDocumentId,
        public readonly int $documentId,
        public readonly ?int $userId,
    ) {}

    public function handle(DianMassCausationService $causation, DianMassCausationRunTracker $tracker): void
    {
        CurrentCompany::set($this->companyId);
        if ($this->userId) {
            Auth::loginUsingId($this->userId);
        }
        try {
            $item = DianMassCausationRunDocument::query()->where('company_id', $this->companyId)->findOrFail($this->runDocumentId);
            if ($item->status !== 'En cola') {
                return;
            }
            $item->update(['status' => 'Procesando']);
            try {
                $result = DB::transaction(function () use ($causation) {
                    $document = DianInboxDocument::query()->where('company_id', $this->companyId)
                        ->lockForUpdate()->findOrFail($this->documentId);
                    if ($document->mass_excluded) {
                        return ['status' => 'Excluido', 'message' => 'El documento fue excluido antes de la causación.'];
                    }
                    if ($document->status !== 'Pendiente' || ! $document->mass_ready_at) {
                        return ['status' => 'Omitido', 'message' => 'El documento ya no está listo para causación masiva.'];
                    }
                    $causation->cause($document);

                    return ['status' => 'Causado', 'message' => 'Causado mediante causación masiva.'];
                });
            } catch (Throwable $e) {
                report($e);
                DianInboxDocument::query()->where('company_id', $this->companyId)
                    ->whereKey($this->documentId)->where('status', 'Pendiente')->whereNotNull('mass_ready_at')
                    ->update(['mass_ready_at' => null]);
                $result = ['status' => 'Fallido', 'message' => mb_substr($e->getMessage(), 0, 1000)];
            }
            $tracker->finish($this->companyId, $this->runId, $this->runDocumentId, $result['status'], $result['message']);
        } catch (Throwable $e) {
            report($e);
            $tracker->finish($this->companyId, $this->runId, $this->runDocumentId, 'Fallido', mb_substr($e->getMessage(), 0, 1000));
        } finally {
            Auth::logout();
            CurrentCompany::set(null);
        }
    }

    public function failed(?Throwable $exception): void
    {
        CurrentCompany::set($this->companyId);
        try {
            app(DianMassCausationRunTracker::class)->finish(
                $this->companyId, $this->runId, $this->runDocumentId, 'Fallido',
                mb_substr($exception?->getMessage() ?? 'No se pudo causar el documento.', 0, 1000)
            );
        } finally {
            CurrentCompany::set(null);
        }
    }
}
