<?php

namespace App\Services\Purchases;

use App\Http\Controllers\DocumentFormController;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\DianInboxDocument;
use App\Models\DianSupplierMappingRule;
use App\Models\DianSupplierPaymentRule;
use App\Models\FixedAsset;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Services\Accounting\AccountResolver;
use App\Services\Documents\TradeRegistrar;
use App\Support\SupplierIdentifier;
use RuntimeException;
use Throwable;

class DianMassCausationService
{
    public function __construct(
        private readonly PurchaseInbox $inbox,
        private readonly TradeRegistrar $registrar,
    ) {}

    /** @return array{ready:bool,message:string,snapshot:array,data?:array,form?:array} */
    public function prepare(DianInboxDocument $document): array
    {
        if ($document->status !== 'Pendiente') {
            return $this->notReady('El documento ya no está pendiente de causar.');
        }
        if ($document->mass_excluded) {
            return $this->notReady('El documento está excluido de la causación masiva.');
        }
        if (! $this->inbox->canCause($document)) {
            return $this->notReady('El documento todavía no cumple las condiciones para causarse.');
        }

        try {
            $parsed = $this->inbox->parse($document);
            $initial = $this->inbox->initial($document);
        } catch (Throwable $e) {
            return $this->notReady('No se pudo preparar el XML: '.$e->getMessage());
        }

        $supplierNit = SupplierIdentifier::normalize((string) ($parsed['supplier']['nit'] ?? $document->supplier_nit));
        if (! $supplierNit) {
            return $this->notReady('El documento no tiene un NIT de proveedor válido.');
        }

        $rules = DianSupplierMappingRule::query()->where('supplier_nit', $supplierNit)->where('active', true)->lockForUpdate()
            ->get()->keyBy('source_key');
        $default = $rules->get('default');
        $mappedItems = [];
        $snapshot = [];
        $cursor = 0;
        try {
            $defaultAccountId = $default ? $this->ruleLedgerAccount($default) : null;
        } catch (Throwable $e) {
            return $this->notReady('No se pudo resolver la cuenta de la regla predeterminada: '.$e->getMessage());
        }
        $mappedAccounts = [];

        foreach ($parsed['lines'] as $index => $line) {
            $key = DianSupplierMappingRule::sourceKey($line['code'] ?? null, (string) ($line['description'] ?? ''));
            $rule = $rules->get($key) ?? $default;
            if (! $rule) {
                return $this->notReady('Falta una regla activa para el ítem '.($index + 1).': '.(($line['description'] ?? '') ?: ($line['code'] ?? '') ?: 'sin descripción').'.');
            }
            if (! $this->targetIsValid($rule)) {
                return $this->notReady('El destino de la regla del ítem '.($index + 1).' ya no está activo o no es válido.');
            }
            $target = $this->target($rule);
            try {
                $mappedAccountId = $this->ruleLedgerAccount($rule);
            } catch (Throwable $e) {
                return $this->notReady('No se pudo resolver la cuenta de la regla del ítem '.($index + 1).': '.$e->getMessage());
            }
            $source = $initial['items'][$cursor++] ?? null;
            if (! $source) {
                return $this->notReady('No se pudo relacionar una línea del XML con sus datos de causación.');
            }
            $mappedItems[] = $this->applyTarget($source, $target);
            if ($mappedAccountId) {
                $mappedAccounts[] = $mappedAccountId;
            }
            $snapshot[] = ['line' => (int) $index, 'source_key' => $key, 'rule_id' => $rule->id, ...$target];

            foreach ($line['extra_taxes'] ?? [] as $_extra) {
                $extra = $initial['items'][$cursor++] ?? null;
                $accountId = $mappedAccountId ?: $defaultAccountId;
                if (! $extra || ! $accountId) {
                    return $this->notReady('Los impuestos adicionales requieren una cuenta contable definida por regla para este proveedor.');
                }
                $mappedItems[] = $this->applyTarget($extra, ['type' => 'Cuenta contable', 'id' => $accountId]);
            }
        }

        foreach (array_slice($initial['items'], $cursor) as $extra) {
            $accountId = $defaultAccountId;
            if (! $accountId && count(array_unique($mappedAccounts)) === 1) {
                $accountId = $mappedAccounts[0];
            }
            if (! empty($extra['is_rounding']) && ! $accountId) {
                return $this->notReady('El ajuste por redondeo requiere una regla predeterminada del proveedor con cuenta contable.');
            }
            if (! $accountId) {
                return $this->notReady('Hay una línea adicional sin cuenta contable asignada.');
            }
            $mappedItems[] = $this->applyTarget($extra, ['type' => 'Cuenta contable', 'id' => $accountId]);
        }

        foreach ($initial['import_tax_warnings'] as $warning) {
            if (str_contains(mb_strtolower($warning), 'no se encontró un impuesto activo')
                || str_contains(mb_strtolower($warning), 'no coincide')) {
                return $this->notReady($warning);
            }
        }

        $data = $initial;
        $data['items'] = $mappedItems;
        $data['credit'] = in_array($document->document_class, ['NC', 'ND', 'NA'], true);
        $data['payments'] = [];
        $form = ['doc' => $document->document_class, 'purchase' => true, 'payments' => true];
        if (in_array($document->document_class, ['NC', 'ND', 'NA'], true)) {
            $form['related'] = 'compras';
        } else {
            $paymentRule = DianSupplierPaymentRule::query()->where('supplier_nit', $supplierNit)->where('active', true)->lockForUpdate()->first();
            $method = $paymentRule?->payment_method_id
                ? PaymentMethod::query()->where('active', true)->lockForUpdate()->find($paymentRule->payment_method_id)
                : null;
            if (! $method || ! in_array('FC', (array) $method->document_types, true)) {
                return $this->notReady('El proveedor no tiene una forma de pago activa y habilitada para compras.');
            }
            try {
                $paymentAccountId = app(AccountResolver::class)->paymentMethod($method);
            } catch (Throwable $e) {
                return $this->notReady('No se pudo resolver la cuenta de la forma de pago: '.$e->getMessage());
            }
            if (! Account::query()->whereKey($paymentAccountId)->where('active', true)->where('transactional', true)->lockForUpdate()->first()) {
                return $this->notReady('La cuenta de la forma de pago no está activa y habilitada para movimiento.');
            }
            $data['credit'] = false;
            $data['payments'] = [[
                'method_id' => $method->id, 'value' => 0,
                'due_date' => $method->due_date ? (($parsed['due_date'] ?? null) ?: null) : null,
            ]];
            $snapshot[] = ['payment_method_id' => $method->id];
        }

        try {
            $calculated = $this->registrar->calculate($data, true);
        } catch (Throwable $e) {
            return $this->notReady('No se pudo validar la causación: '.$e->getMessage());
        }
        if (abs((float) $calculated['total'] - (float) $document->total) > 1.0) {
            return $this->notReady('El total calculado no coincide con el total del documento DIAN.');
        }
        if ($data['payments']) {
            $data['payments'][0]['value'] = (float) $calculated['total'];
        }
        $data['document_type'] ??= DocumentFormController::FALLBACK_TYPES[$document->document_class][0]['code'] ?? null;

        return [
            'ready' => true, 'message' => 'Todas las líneas, impuestos y la forma de pago están validados.',
            'snapshot' => $snapshot, 'data' => $data, 'form' => $form,
        ];
    }

    /** Registers one already validated inbox document. Caller must hold a row lock and transaction. */
    public function cause(DianInboxDocument $document): DianInboxDocument
    {
        $prepared = $this->prepare($document);
        if (! $prepared['ready']) {
            throw new RuntimeException($prepared['message']);
        }
        $fallbacks = DocumentFormController::FALLBACK_TYPES[$document->document_class] ?? [];
        $purchase = $this->registrar->register($prepared['form'], $prepared['data'], $fallbacks);
        $document->update([
            'status' => 'Causada', 'purchase_document_id' => $purchase->id,
            'causation_mode' => 'masiva', 'mass_ready_at' => null,
        ]);
        Attachment::copyFrom($purchase, $document->xml_path, "{$document->number}.xml");

        return $document;
    }

    private function targetIsValid(DianSupplierMappingRule $rule): bool
    {
        return match ($rule->target_type) {
            'Producto' => (bool) Product::query()->where('active', true)->whereKey($rule->product_id)->lockForUpdate()->first(),
            'Cuenta contable' => (bool) Account::query()->where('active', true)->where('transactional', true)->whereKey($rule->account_id)->lockForUpdate()->first(),
            'Activo fijo' => (bool) FixedAsset::query()->where('active', true)->whereKey($rule->fixed_asset_id)->lockForUpdate()->first(),
            default => false,
        };
    }

    private function ruleLedgerAccount(DianSupplierMappingRule $rule): ?int
    {
        $resolver = app(AccountResolver::class);
        $accountId = match ($rule->target_type) {
            'Cuenta contable' => (int) $rule->account_id,
            'Producto' => $resolver->group(
                Product::query()->with('accountGroup')->findOrFail($rule->product_id)->accountGroup,
                'inventory'
            ),
            'Activo fijo' => FixedAsset::query()->with('group')->findOrFail($rule->fixed_asset_id)->group?->purchase_account_id
                ?: $resolver->default('other_expenses'),
            default => null,
        };

        if ($accountId && ! Account::query()->whereKey($accountId)->where('active', true)->where('transactional', true)->exists()) {
            throw new RuntimeException('La cuenta contable asociada no está activa y habilitada para movimiento.');
        }

        return $accountId;
    }

    /** @return array{type:string,id:int} */
    private function target(DianSupplierMappingRule $rule): array
    {
        return [
            'type' => $rule->target_type,
            'id' => (int) match ($rule->target_type) {
                'Producto' => $rule->product_id,
                'Cuenta contable' => $rule->account_id,
                'Activo fijo' => $rule->fixed_asset_id,
                default => 0,
            },
        ];
    }

    private function applyTarget(array $line, array $target): array
    {
        $line['type'] = $target['type'];
        $line['item_id'] = $target['id'];
        $line['product_id'] = $target['type'] === 'Producto' ? $target['id'] : null;
        $line['account_id'] = $target['type'] === 'Cuenta contable' ? $target['id'] : null;
        $line['fixed_asset_id'] = $target['type'] === 'Activo fijo' ? $target['id'] : null;

        return $line;
    }

    private function notReady(string $message): array
    {
        return ['ready' => false, 'message' => $message, 'snapshot' => []];
    }
}
