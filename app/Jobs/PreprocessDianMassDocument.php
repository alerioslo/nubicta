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

class PreprocessDianMassDocument implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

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
            DB::transaction(function () use ($causation, $tracker) {
                $document = DianInboxDocument::query()->where('company_id', $this->companyId)->lockForUpdate()->findOrFail($this->documentId);
                if ($document->mass_excluded) {
                    $document->update(['mass_ready_at' => null]);
                    $status = 'Excluido';
                    $message = 'El documento fue excluido de la causación masiva.';
                } elseif ($document->status !== 'Pendiente') {
                    $document->update(['mass_ready_at' => null]);
                    $status = 'Omitido';
                    $message = 'El documento dejó de estar pendiente de causar.';
                } else {
                    $result = $causation->prepare($document);
                    if ($result['ready']) {
                        $document->update(['mass_ready_at' => now()]);
                        $status = 'Listo';
                        $message = $result['message'];
                    } else {
                        $document->update(['mass_ready_at' => null]);
                        $status = 'No listo';
                        $message = $result['message'];
                    }
                }
                $tracker->finish($this->companyId, $this->runId, $this->runDocumentId, $status, $message, $result['snapshot'] ?? []);
            });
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
                mb_substr($exception?->getMessage() ?? 'No se pudo preprocesar el documento.', 0, 1000)
            );
        } finally {
            CurrentCompany::set(null);
        }
    }
}
