<?php

namespace App\Jobs;

use App\Models\DianSalesInboxDocument;
use App\Models\DianSalesMassRun;
use App\Models\DianSalesMassRunDocument;
use App\Models\User;
use App\Services\Dian\SalesCausation;
use App\Support\CurrentCompany;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ProcessDianSalesMassDocument implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly int $companyId, public readonly int $runId, public readonly int $runDocumentId) {}

    public function handle(SalesCausation $causation): void
    {
        $previousCompany = CurrentCompany::id();
        $previousUser = Auth::user();
        CurrentCompany::set($this->companyId);
        $previousTeam = getPermissionsTeamId();
        try {
            $item = DB::transaction(function () {
                $item = DianSalesMassRunDocument::query()->where('company_id', $this->companyId)->where('run_id', $this->runId)->lockForUpdate()->findOrFail($this->runDocumentId);
                if ($item->status !== 'En cola') {
                    return null;
                }
                $item->update(['status' => 'Procesando']);
                DianSalesMassRun::query()->whereKey($this->runId)->where('status', 'En cola')->update(['status' => 'Procesando']);

                return $item;
            });
            if (! $item) {
                return;
            }
            $run = DianSalesMassRun::query()->where('company_id', $this->companyId)->findOrFail($this->runId);
            try {
                $this->authorize($run);
                if ($run->kind === 'preprocesamiento') {
                    $result = DB::transaction(function () use ($item, $causation) {
                        DB::table('companies')->where('id', $this->companyId)->lockForUpdate()->first();
                        $doc = DianSalesInboxDocument::query()->lockForUpdate()->findOrFail($item->dian_sales_inbox_document_id);
                        if ($doc->status !== 'Pendiente' || $doc->mass_excluded) {
                            return ['Omitido', 'El documento ya no está disponible para causación masiva.'];
                        }
                        $draft = $causation->draft($doc);
                        $causation->prepare($doc, $draft['document']);
                        $doc->update(['mass_ready_at' => now(), 'mass_message' => null]);

                        return ['Listo', 'Listo para verificar en la DIAN y causar.'];
                    });
                } elseif ($run->kind === 'causacion') {
                    $doc = DianSalesInboxDocument::query()->findOrFail($item->dian_sales_inbox_document_id);
                    if ($doc->status !== 'Pendiente' || $doc->mass_excluded || ! $doc->mass_ready_at) {
                        $result = ['Omitido', 'El documento dejó de estar listo para causación masiva.'];
                    } else {
                        $causation->cause($doc, [], null, null, 'masiva', null, [], fn () => $this->authorize($run));
                        $result = ['Causado', 'Causado con confirmación de la DIAN.'];
                    }
                } else {
                    throw new RuntimeException('El tipo de proceso masivo no es válido.');
                }
            } catch (RuntimeException|ValidationException $e) {
                $message = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
                DianSalesInboxDocument::query()->whereKey($item->dian_sales_inbox_document_id)->where('status', 'Pendiente')
                    ->where('mass_excluded', false)
                    ->update(['mass_ready_at' => null, 'mass_message' => mb_substr((string) $message, 0, 500)]);
                $result = [$run->kind === 'preprocesamiento' ? 'No listo' : 'Fallido', (string) $message];
            } catch (Throwable $e) {
                report($e);
                DianSalesInboxDocument::query()->whereKey($item->dian_sales_inbox_document_id)->where('status', 'Pendiente')
                    ->where('mass_excluded', false)
                    ->update(['mass_ready_at' => null, 'mass_message' => 'Error inesperado; revisa el registro de errores.']);
                $result = ['Fallido', 'Error inesperado; revisa el registro de errores.'];
            }
            $this->finish($result[0], $result[1]);
        } finally {
            $previousUser ? Auth::setUser($previousUser) : Auth::forgetUser();
            setPermissionsTeamId($previousTeam);
            CurrentCompany::set($previousCompany);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $previousCompany = CurrentCompany::id();
        CurrentCompany::set($this->companyId);
        try {
            $this->finish('Fallido', 'El proceso no pudo terminar; revisa el registro de errores.');
        } finally {
            CurrentCompany::set($previousCompany);
        }
    }

    private function authorize(DianSalesMassRun $run): void
    {
        $user = User::query()->find($run->user_id);
        if (! $user || (! $user->isSuperadmin() && ! $user->belongsToCompany($this->companyId))) {
            throw new RuntimeException('El usuario ya no tiene acceso a la empresa.');
        }
        CurrentCompany::useTeam($user, $this->companyId);
        if (! $user->can('ventas.ver') || ! $user->can('ventas.crear')) {
            throw new RuntimeException('El usuario ya no tiene permiso para causar ventas.');
        }
        Auth::setUser($user);
    }

    private function finish(string $status, string $message): void
    {
        DB::transaction(function () use ($status, $message) {
            $item = DianSalesMassRunDocument::query()->where('company_id', $this->companyId)->where('run_id', $this->runId)->lockForUpdate()->findOrFail($this->runDocumentId);
            if (! in_array($item->status, ['En cola', 'Procesando'], true)) {
                return;
            }
            $item->update(['status' => $status, 'message' => mb_substr($message, 0, 1000)]);
            $run = DianSalesMassRun::query()->where('company_id', $this->companyId)->lockForUpdate()->findOrFail($this->runId);
            $run->processed++;
            $run->ready += $status === 'Listo' ? 1 : 0;
            $run->caused += $status === 'Causado' ? 1 : 0;
            $run->skipped += $status === 'Omitido' ? 1 : 0;
            $run->errors += in_array($status, ['No listo', 'Fallido'], true) ? 1 : 0;
            $run->observations = "Procesados {$run->processed} de {$run->total}; listos: {$run->ready}; causados: {$run->caused}; errores: {$run->errors}.";
            if ($run->processed >= $run->total) {
                $run->status = $run->errors ? 'Parcial' : 'Completada';
                $run->completed_at = now();
            } else {
                $run->status = 'Procesando';
            }
            $run->save();
        });
    }
}
