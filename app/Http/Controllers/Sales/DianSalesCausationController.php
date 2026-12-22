<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\DianSalesInboxDocument;
use App\Services\Dian\SalesCausation;
use App\Services\Documents\DocumentLocator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class DianSalesCausationController extends Controller
{
    public function create(int $id, SalesCausation $causation): Response|RedirectResponse
    {
        abort_unless(SalesCausation::available(), 503, 'La causación de ventas requiere ejecutar las migraciones pendientes.');
        $document = DianSalesInboxDocument::query()->where('status', 'Pendiente')->findOrFail($id);
        try {
            $draft = $causation->draft($document);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return Inertia::render('Sales/DianImportReview', [
            'id' => $document->id, 'number' => $document->number, 'kind' => $document->document_class,
            'customer' => $document->customer_identification.' - '.$document->customer_name,
            'total' => (float) $document->total, 'draft' => $draft,
        ]);
    }

    public function store(Request $request, int $id, SalesCausation $causation): RedirectResponse
    {
        abort_unless(SalesCausation::available(), 503, 'La causación de ventas requiere ejecutar las migraciones pendientes.');
        $data = $request->validate([
            'document_type' => ['required', 'integer'],
            'payment_method_id' => ['nullable', 'integer'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'adjustment_accounts' => ['nullable', 'array'],
            'adjustment_accounts.*' => ['required', 'integer'],
            'targets' => ['required', 'array', 'min:1'],
            'targets.*.source_key' => ['required', 'string', 'max:72'],
            'targets.*.type' => ['required', Rule::in(['Producto', 'Cuenta contable'])],
            'targets.*.id' => ['required', 'integer'],
        ]);
        $document = DianSalesInboxDocument::query()->where('status', 'Pendiente')->findOrFail($id);
        try {
            $draft = $causation->draft($document);
            if (count($data['targets']) !== count($draft['lines']) || ! array_is_list($data['targets'])) {
                throw new RuntimeException('Debes revisar todos los ítems del documento.');
            }
            $typeId = (int) $data['document_type'];
            $paymentId = isset($data['payment_method_id']) ? (int) $data['payment_method_id'] : null;
            $exchangeRate = isset($data['exchange_rate']) ? (float) $data['exchange_rate'] : null;
            $adjustmentAccounts = $data['adjustment_accounts'] ?? [];
            $causation->prepare($document, $draft['document'], $data['targets'], $typeId, $paymentId, $exchangeRate, $adjustmentAccounts);
            $sale = $causation->cause($document, $data['targets'], $typeId, $paymentId, 'manual', $exchangeRate, $adjustmentAccounts);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }

        return redirect(DocumentLocator::url($sale))->with('success', "Se causó {$sale->name} con la confirmación de la DIAN, sin reenviarlo.");
    }
}
