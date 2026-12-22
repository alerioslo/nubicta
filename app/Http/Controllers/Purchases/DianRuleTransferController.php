<?php

namespace App\Http\Controllers\Purchases;

use App\Http\Controllers\Controller;
use App\Services\Dian\DianRuleTransferService;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;

class DianRuleTransferController extends Controller
{
    public function export(DianRuleTransferService $transfer)
    {
        $payload = $transfer->export(CurrentCompany::id());
        $contents = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return response()->streamDownload(
            static function () use ($contents) {
                echo $contents;
            },
            'reglas-dian.json',
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public function import(Request $request, DianRuleTransferService $transfer): RedirectResponse
    {
        $validated = $request->validate(['file' => ['required', 'file', 'max:10240']]);
        try {
            $payload = json_decode($validated['file']->get(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['file' => 'El archivo no contiene un JSON válido.']);
        }
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['file' => 'El archivo JSON debe contener un objeto de reglas DIAN.']);
        }

        $result = $transfer->import($payload, CurrentCompany::id());
        $message = "Reglas nuevas: {$result['created']}; conservadas sin cambios: {$result['preserved']}; "
            ."pendientes por origen: {$result['pending_source']}; pendientes por destino: {$result['pending_target']}.";

        return back()->with('success', $message);
    }
}
