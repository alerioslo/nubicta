<?php

namespace App\Services\Dian;

use App\Models\Account;
use App\Models\DianSalesCustomerPayment;
use App\Models\DianSalesCustomerRule;
use App\Models\DianSalesProductMapping;
use App\Models\DianSupplierMappingRule;
use App\Models\DianSupplierPaymentRule;
use App\Models\FixedAsset;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Support\CurrentCompany;
use App\Support\SupplierIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DianRuleTransferService
{
    private const FORMAT = 'dian-rule-map';

    private const VERSION = 1;

    private array $partyDocumentNits = [];

    private array $partySourceKeys = [];

    private array $globalSalesSourceKeys = [];

    private array $existingRuleKeys = [];

    public function export(int $companyId): array
    {
        $rules = [];
        foreach (DianSupplierMappingRule::query()->where('company_id', $companyId)->orderBy('supplier_nit')->orderBy('source_key')->get() as $rule) {
            $rules[] = [
                'kind' => 'purchase_mapping',
                'party' => ['nit' => $rule->supplier_nit, 'name' => $rule->supplier_name],
                'source' => ['key' => $rule->source_key, 'code' => $rule->source_code, 'description' => $rule->source_description],
                'target' => ['type' => $rule->target_type, 'name' => $this->targetName($rule->target_type, $this->ruleTargetId($rule), $rule->import_metadata)],
                'active' => $this->requestedActive($rule),
            ];
        }
        foreach (DianSupplierPaymentRule::query()->where('company_id', $companyId)->orderBy('supplier_nit')->get() as $rule) {
            $rules[] = [
                'kind' => 'purchase_payment',
                'party' => ['nit' => $rule->supplier_nit, 'name' => $rule->supplier_name],
                'source' => null,
                'target' => ['type' => 'Forma de pago', 'name' => $this->paymentName($rule->payment_method_id, $rule->import_metadata)],
                'active' => $this->requestedActive($rule),
            ];
        }
        foreach (DianSalesProductMapping::query()->where('company_id', $companyId)->orderBy('source_key')->get() as $rule) {
            $source = $this->salesSource($companyId, $rule->source_key, $rule->import_metadata);
            $rules[] = [
                'kind' => 'sales_product_global',
                'party' => null,
                'source' => ['key' => $rule->source_key, ...$source],
                'target' => ['type' => 'Producto', 'name' => $this->targetName('Producto', $rule->product_id, $rule->import_metadata)],
                'active' => $this->requestedActive($rule),
            ];
        }
        foreach (DianSalesCustomerRule::query()->where('company_id', $companyId)->orderBy('customer_identification')->orderBy('source_key')->get() as $rule) {
            $rules[] = [
                'kind' => 'sales_customer_mapping',
                'party' => ['nit' => $rule->customer_identification, 'name' => $rule->customer_name],
                'source' => ['key' => $rule->source_key, 'code' => $rule->source_code, 'description' => $rule->source_description],
                'target' => ['type' => $rule->target_type, 'name' => $this->targetName($rule->target_type, $this->ruleTargetId($rule), $rule->import_metadata)],
                'active' => $this->requestedActive($rule),
            ];
        }
        foreach (DianSalesCustomerPayment::query()->where('company_id', $companyId)->orderBy('customer_identification')->get() as $rule) {
            $rules[] = [
                'kind' => 'sales_customer_payment',
                'party' => ['nit' => $rule->customer_identification, 'name' => $rule->customer_name],
                'source' => null,
                'target' => ['type' => 'Forma de pago', 'name' => $this->paymentName($rule->payment_method_id, $rule->import_metadata)],
                'active' => $this->requestedActive($rule),
            ];
        }

        return ['format' => self::FORMAT, 'version' => self::VERSION, 'rules' => $rules];
    }

    public function import(array $payload, int $companyId): array
    {
        $this->resetCaches();
        if (($payload['format'] ?? null) !== self::FORMAT || ($payload['version'] ?? null) !== self::VERSION
            || ! is_array($payload['rules'] ?? null)) {
            throw ValidationException::withMessages(['file' => 'El archivo no tiene un formato de reglas DIAN compatible.']);
        }

        $rules = [];
        foreach ($payload['rules'] as $index => $row) {
            try {
                $rules[] = $this->normalizeRule($row);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['file' => 'Regla '.((int) $index + 1).': '.$exception->getMessage()]);
            }
        }

        $targetIndex = $this->targetIndex($companyId);
        $result = ['created' => 0, 'pending_source' => 0, 'pending_target' => 0, 'preserved' => 0];
        DB::transaction(function () use ($rules, $companyId, $targetIndex, &$result) {
            foreach ($rules as $rule) {
                if ($this->exists($rule, $companyId)) {
                    $result['preserved']++;

                    continue;
                }

                $sourceMissing = ! $this->sourceExists($rule, $companyId);
                [$targetId, $targetMissing, $targetMessage] = $this->resolveTarget($rule, $targetIndex);
                $message = implode(' ', array_filter([
                    $sourceMissing ? 'Origen no encontrado en los documentos importados.' : null,
                    $targetMessage,
                ]));
                $active = $rule['active'] && ! $sourceMissing && ! $targetMissing;
                $metadata = [
                    'version' => self::VERSION,
                    'kind' => $rule['kind'],
                    'requested_active' => $rule['active'],
                    'party' => $rule['party'],
                    'source' => $rule['source'],
                    'target' => $rule['target'],
                ];
                $this->createRule($rule, $companyId, $targetId, $active, $sourceMissing, $targetMissing, $message ?: null, $metadata);
                $this->existingRuleKeys[$this->existingGroupKey($rule, $companyId)][$this->existingRuleKey($rule)] = true;

                $result['created']++;
                $result['pending_source'] += (int) $sourceMissing;
                $result['pending_target'] += (int) $targetMissing;
            }
        });

        return $result;
    }

    public function reconcilePurchase(string $supplierNit): void
    {
        $this->resetCaches();
        $supplierNit = SupplierIdentifier::normalize($supplierNit);
        if ($supplierNit === '') {
            return;
        }
        $mappingRules = DianSupplierMappingRule::query()->where('supplier_nit', $supplierNit)->whereNotNull('import_metadata')
            ->where(fn ($query) => $query->where('source_missing', true)->orWhere('target_missing', true))->get();
        $paymentRules = DianSupplierPaymentRule::query()->where('supplier_nit', $supplierNit)->whereNotNull('import_metadata')
            ->where(fn ($query) => $query->where('source_missing', true)->orWhere('target_missing', true))->get();
        if ($mappingRules->isEmpty() && $paymentRules->isEmpty()) {
            return;
        }
        $targetIndex = $this->targetIndex(CurrentCompany::id());
        foreach ($mappingRules as $rule) {
            $this->reconcileRule('purchase_mapping', $rule, $targetIndex);
        }
        foreach ($paymentRules as $rule) {
            $this->reconcileRule('purchase_payment', $rule, $targetIndex);
        }
    }

    public function reconcileSales(string $customerNit, array $sourceKeys): void
    {
        $this->resetCaches();
        $customerNit = SupplierIdentifier::normalize($customerNit);
        $sourceKeys = array_values(array_unique(array_filter($sourceKeys)));
        $globalRules = collect();
        if ($sourceKeys !== []) {
            $globalRules = DianSalesProductMapping::query()->whereIn('source_key', $sourceKeys)->whereNotNull('import_metadata')
                ->where(fn ($query) => $query->where('source_missing', true)->orWhere('target_missing', true))->get();
        }
        $customerRules = collect();
        $paymentRules = collect();
        if ($customerNit === '') {
            if ($globalRules->isEmpty()) {
                return;
            }
        } else {
            $customerRules = DianSalesCustomerRule::query()->where('customer_identification', $customerNit)->whereNotNull('import_metadata')
                ->where(fn ($query) => $query->where('source_missing', true)->orWhere('target_missing', true))->get();
            $paymentRules = DianSalesCustomerPayment::query()->where('customer_identification', $customerNit)->whereNotNull('import_metadata')
                ->where(fn ($query) => $query->where('source_missing', true)->orWhere('target_missing', true))->get();
        }
        if ($globalRules->isEmpty() && $customerRules->isEmpty() && $paymentRules->isEmpty()) {
            return;
        }
        $targetIndex = $this->targetIndex(CurrentCompany::id());
        foreach ($globalRules as $rule) {
            $this->reconcileRule('sales_product_global', $rule, $targetIndex);
        }
        foreach ($customerRules as $rule) {
            $this->reconcileRule('sales_customer_mapping', $rule, $targetIndex);
        }
        foreach ($paymentRules as $rule) {
            $this->reconcileRule('sales_customer_payment', $rule, $targetIndex);
        }
    }

    public function reconcilePending(int $companyId): void
    {
        $this->resetCaches();
        $pending = [];
        foreach ([
            ['purchase_mapping', DianSupplierMappingRule::class],
            ['purchase_payment', DianSupplierPaymentRule::class],
            ['sales_product_global', DianSalesProductMapping::class],
            ['sales_customer_mapping', DianSalesCustomerRule::class],
            ['sales_customer_payment', DianSalesCustomerPayment::class],
        ] as [$kind, $model]) {
            $rows = $model::query()->where('company_id', $companyId)->whereNotNull('import_metadata')
                ->where(fn ($query) => $query->where('source_missing', true)->orWhere('target_missing', true))->get();
            if ($rows->isNotEmpty()) {
                $pending[] = [$kind, $rows];
            }
        }
        if ($pending === []) {
            return;
        }
        $targetIndex = $this->targetIndex($companyId);
        DB::transaction(function () use ($pending, $targetIndex) {
            foreach ($pending as [$kind, $rows]) {
                $rows->each(fn ($rule) => $this->reconcileRule($kind, $rule, $targetIndex));
            }
        });
    }

    private function normalizeRule(mixed $row): array
    {
        if (! is_array($row)) {
            throw new \InvalidArgumentException('se esperaba un objeto.');
        }
        $kind = $row['kind'] ?? '';
        if (! in_array($kind, ['purchase_mapping', 'purchase_payment', 'sales_product_global', 'sales_customer_mapping', 'sales_customer_payment'], true)) {
            throw new \InvalidArgumentException('tipo de regla desconocido.');
        }
        $party = null;
        if ($kind !== 'sales_product_global') {
            $rawParty = $row['party'] ?? null;
            $nit = SupplierIdentifier::normalize(is_array($rawParty) ? (string) ($rawParty['nit'] ?? '') : '');
            if ($nit === '') {
                throw new \InvalidArgumentException('falta el NIT del tercero.');
            }
            $party = ['nit' => $nit, 'name' => trim((string) ($rawParty['name'] ?? ''))];
        }
        $target = $row['target'] ?? null;
        if (! is_array($target) || ! is_scalar($target['name'] ?? null) || trim((string) $target['name']) === '') {
            throw new \InvalidArgumentException('falta el nombre del destino.');
        }
        $targetType = (string) ($target['type'] ?? '');
        $allowedTargets = match ($kind) {
            'purchase_mapping' => ['Producto', 'Cuenta contable', 'Activo fijo'],
            'sales_customer_mapping' => ['Producto', 'Cuenta contable'],
            'sales_product_global' => ['Producto'],
            default => ['Forma de pago'],
        };
        if (! in_array($targetType, $allowedTargets, true)) {
            throw new \InvalidArgumentException('el tipo de destino no corresponde a esta regla.');
        }
        $source = null;
        if (! in_array($kind, ['purchase_payment', 'sales_customer_payment'], true)) {
            $rawSource = $row['source'] ?? null;
            if (! is_array($rawSource)) {
                throw new \InvalidArgumentException('falta el origen de la regla.');
            }
            $code = trim((string) ($rawSource['code'] ?? ''));
            $description = trim((string) ($rawSource['description'] ?? ''));
            $key = trim((string) ($rawSource['key'] ?? ''));
            $special = in_array($key, ['default', 'charge', 'rounding'], true);
            if ($special) {
                if ($code !== '' || $description !== '' || $kind === 'sales_product_global'
                    || ($key !== 'default' && $kind !== 'sales_customer_mapping')) {
                    throw new \InvalidArgumentException('el origen especial no está permitido para esta regla.');
                }
            } elseif ($code !== '' || $description !== '') {
                $calculatedKey = DianSupplierMappingRule::sourceKey($code, $description);
                if ($key !== '' && ! hash_equals($calculatedKey, $key)) {
                    throw new \InvalidArgumentException('el source_key no corresponde al código o descripción exportados.');
                }
                $key = $calculatedKey;
            } elseif (preg_match('/^[cd]:[a-f0-9]{64}$/i', $key) !== 1) {
                throw new \InvalidArgumentException('el origen necesita código, descripción o un source_key válido.');
            }
            $source = ['key' => $key, 'code' => $code ?: null, 'description' => $description ?: null];
        }
        $active = $row['active'] ?? true;
        if (! is_bool($active)) {
            throw new \InvalidArgumentException('el estado activo debe ser booleano.');
        }

        return [
            'kind' => $kind, 'party' => $party, 'source' => $source,
            'target' => ['type' => $targetType, 'name' => trim((string) $target['name'])],
            'active' => $active,
        ];
    }

    private function exists(array $rule, int $companyId): bool
    {
        $groupKey = $this->existingGroupKey($rule, $companyId);
        if (! array_key_exists($groupKey, $this->existingRuleKeys)) {
            $query = DB::table($this->table($rule['kind']))->where('company_id', $companyId);
            if ($rule['party']) {
                $query->where($rule['kind'] === 'purchase_mapping' || $rule['kind'] === 'purchase_payment'
                    ? 'supplier_nit' : 'customer_identification', $rule['party']['nit']);
            }
            $keys = $rule['source'] ? $query->pluck('source_key')->all() : ($query->exists() ? ['__single__'] : []);
            $this->existingRuleKeys[$groupKey] = array_fill_keys($keys, true);
        }

        return isset($this->existingRuleKeys[$groupKey][$this->existingRuleKey($rule)]);
    }

    private function createRule(array $rule, int $companyId, ?int $targetId, bool $active, bool $sourceMissing, bool $targetMissing, ?string $message, array $metadata): void
    {
        $common = [
            'company_id' => $companyId,
            'import_metadata' => $metadata,
            'source_missing' => $sourceMissing,
            'target_missing' => $targetMissing,
            'validation_message' => $message,
            'active' => $active,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $party = $rule['party'] ?? [];
        $source = $rule['source'] ?? [];
        $targetType = $rule['target']['type'];
        $targetFields = match ($targetType) {
            'Producto' => ['product_id' => $targetId],
            'Cuenta contable' => ['account_id' => $targetId],
            'Activo fijo' => ['fixed_asset_id' => $targetId],
            'Forma de pago' => ['payment_method_id' => $targetId],
        };
        match ($rule['kind']) {
            'purchase_mapping' => DianSupplierMappingRule::query()->create($common + [
                'supplier_nit' => $party['nit'], 'supplier_name' => $party['name'] ?: null,
                'source_key' => $source['key'], 'source_code' => $source['code'], 'source_description' => $source['description'],
                'target_type' => $targetType, ...$targetFields,
            ]),
            'purchase_payment' => DianSupplierPaymentRule::query()->create($common + [
                'supplier_nit' => $party['nit'], 'supplier_name' => $party['name'] ?: null, ...$targetFields,
            ]),
            'sales_product_global' => DianSalesProductMapping::query()->create($common + [
                'source_key' => $source['key'], ...$targetFields,
            ]),
            'sales_customer_mapping' => DianSalesCustomerRule::query()->create($common + [
                'customer_identification' => $party['nit'], 'customer_name' => $party['name'] ?: null,
                'source_key' => $source['key'], 'source_code' => $source['code'], 'source_description' => $source['description'],
                'target_type' => $targetType, ...$targetFields,
            ]),
            'sales_customer_payment' => DianSalesCustomerPayment::query()->create($common + [
                'customer_identification' => $party['nit'], 'customer_name' => $party['name'] ?: null, ...$targetFields,
            ]),
        };
    }

    private function sourceExists(array $rule, int $companyId): bool
    {
        $kind = $rule['kind'];
        if ($kind === 'sales_product_global') {
            if (! array_key_exists($companyId, $this->globalSalesSourceKeys)) {
                $this->globalSalesSourceKeys[$companyId] = DB::table('dian_sales_inbox_line_items')
                    ->where('company_id', $companyId)->pluck('source_key')->all();
            }

            return in_array($rule['source']['key'], $this->globalSalesSourceKeys[$companyId], true);
        }

        $isPurchase = in_array($kind, ['purchase_mapping', 'purchase_payment'], true);
        $documents = $isPurchase ? 'dian_inbox_documents' : 'dian_sales_inbox_documents';
        $lines = $isPurchase ? 'dian_inbox_line_items' : 'dian_sales_inbox_line_items';
        $partyColumn = $isPurchase ? 'supplier_nit' : 'customer_identification';
        $partyNit = $rule['party']['nit'];
        $partyKey = $companyId.'|'.($isPurchase ? 'purchase' : 'sales').'|'.$partyNit;
        if (! array_key_exists($partyKey, $this->partyDocumentNits)) {
            $this->partyDocumentNits[$partyKey] = DB::table($documents)->where('company_id', $companyId)->pluck($partyColumn)
                ->filter(fn ($nit) => SupplierIdentifier::normalize((string) $nit) === $partyNit)->unique()->values()->all();
        }
        $rawNits = $this->partyDocumentNits[$partyKey];
        if ($rawNits === []) {
            return false;
        }
        if (in_array($kind, ['purchase_payment', 'sales_customer_payment'], true)
            || in_array($rule['source']['key'] ?? null, ['default', 'charge', 'rounding'], true)) {
            return true;
        }

        if (! array_key_exists($partyKey, $this->partySourceKeys)) {
            $this->partySourceKeys[$partyKey] = DB::table($lines.' as l')
                ->join($documents.' as d', 'd.id', '=', 'l.'.($isPurchase ? 'dian_inbox_document_id' : 'dian_sales_inbox_document_id'))
                ->where('l.company_id', $companyId)->where('d.company_id', $companyId)
                ->whereIn('d.'.$partyColumn, $rawNits)->distinct()->pluck('l.source_key')->all();
        }

        return in_array($rule['source']['key'], $this->partySourceKeys[$partyKey], true);
    }

    private function targetIndex(int $companyId): array
    {
        $index = [];
        $targets = [
            'Producto' => Product::query()->where('company_id', $companyId)->where('active', true)->get(['id', 'name']),
            'Cuenta contable' => Account::query()->where('company_id', $companyId)->where('active', true)->where('transactional', true)->get(['id', 'name']),
            'Activo fijo' => FixedAsset::query()->where('company_id', $companyId)->where('active', true)->get(['id', 'name']),
        ];
        foreach ($targets as $type => $rows) {
            foreach ($rows as $row) {
                $index[$type][$this->normalizeName($row->name)][] = (int) $row->id;
            }
        }
        foreach (PaymentMethod::query()->where('company_id', $companyId)->where('active', true)->get(['id', 'name', 'document_types']) as $row) {
            $types = (array) $row->document_types;
            if (in_array('FC', $types, true)) {
                $index['Forma de pago|purchase_payment'][$this->normalizeName($row->name)][] = (int) $row->id;
            }
            if (in_array('FV', $types, true)) {
                $index['Forma de pago|sales_customer_payment'][$this->normalizeName($row->name)][] = (int) $row->id;
            }
        }

        return $index;
    }

    private function resolveTarget(array $rule, array $index): array
    {
        $type = $rule['target']['type'];
        $indexKey = $type === 'Forma de pago' ? $type.'|'.$rule['kind'] : $type;
        $ids = $index[$indexKey][$this->normalizeName($rule['target']['name'])] ?? [];
        if (count($ids) === 1) {
            return [$ids[0], false, null];
        }
        if ($ids === []) {
            return [null, true, 'Destino inexistente: no hay un destino activo con ese nombre.'];
        }

        return [null, true, 'Destino inexistente: el nombre coincide con más de un destino.'];
    }

    private function reconcileRule(string $kind, object $rule, ?array $targetIndex = null): void
    {
        $metadata = $rule->import_metadata;
        if (! is_array($metadata) || ! is_array($metadata['target'] ?? null)) {
            $rule->update([
                'active' => false, 'target_missing' => true,
                'validation_message' => 'No se encontró la información de destino guardada al importar.',
            ]);

            return;
        }
        $canonical = [
            'kind' => $kind,
            'party' => $metadata['party'] ?? null,
            'source' => $metadata['source'] ?? null,
            'target' => $metadata['target'],
            'active' => (bool) ($metadata['requested_active'] ?? true),
        ];
        $sourceMissing = ! $this->sourceExists($canonical, (int) $rule->company_id);
        [$targetId, $targetMissing, $targetMessage] = $this->resolveTarget($canonical, $targetIndex ?? $this->targetIndex((int) $rule->company_id));
        $message = implode(' ', array_filter([
            $sourceMissing ? 'Origen no encontrado en los documentos importados.' : null,
            $targetMessage,
        ]));
        $fields = [
            'source_missing' => $sourceMissing,
            'target_missing' => $targetMissing,
            'validation_message' => $message ?: null,
            'active' => $canonical['active'] && ! $sourceMissing && ! $targetMissing,
        ];
        $fields += match ($canonical['target']['type']) {
            'Producto' => ['product_id' => $targetId],
            'Cuenta contable' => ['account_id' => $targetId],
            'Activo fijo' => ['fixed_asset_id' => $targetId],
            'Forma de pago' => ['payment_method_id' => $targetId],
        };
        $rule->update($fields);
    }

    private function table(string $kind): string
    {
        return match ($kind) {
            'purchase_mapping' => 'dian_supplier_mapping_rules',
            'purchase_payment' => 'dian_supplier_payment_rules',
            'sales_product_global' => 'dian_sales_product_mappings',
            'sales_customer_mapping' => 'dian_sales_customer_rules',
            'sales_customer_payment' => 'dian_sales_customer_payments',
        };
    }

    private function existingGroupKey(array $rule, int $companyId): string
    {
        return $companyId.'|'.$rule['kind'].'|'.($rule['party']['nit'] ?? 'global');
    }

    private function existingRuleKey(array $rule): string
    {
        return $rule['source']['key'] ?? '__single__';
    }

    private function resetCaches(): void
    {
        $this->partyDocumentNits = [];
        $this->partySourceKeys = [];
        $this->globalSalesSourceKeys = [];
        $this->existingRuleKeys = [];
    }

    private function targetName(?string $type, ?int $id, ?array $metadata): ?string
    {
        if (! $id) {
            return $metadata['target']['name'] ?? 'Destino no disponible';
        }
        $model = match ($type) {
            'Producto' => Product::query()->find($id),
            'Cuenta contable' => Account::query()->find($id),
            'Activo fijo' => FixedAsset::query()->find($id),
            default => null,
        };

        return $model?->name ?? $metadata['target']['name'] ?? 'Destino no disponible';
    }

    private function paymentName(?int $id, ?array $metadata): ?string
    {
        return ($id ? PaymentMethod::query()->find($id)?->name : null) ?? ($metadata['target']['name'] ?? 'Destino no disponible');
    }

    private function ruleTargetId(object $rule): ?int
    {
        return $rule->product_id ?? $rule->account_id ?? $rule->fixed_asset_id;
    }

    private function salesSource(int $companyId, string $sourceKey, ?array $metadata): array
    {
        $line = DB::table('dian_sales_inbox_line_items')->where('company_id', $companyId)
            ->where('source_key', $sourceKey)->orderByDesc('id')->first(['source_code', 'description']);
        $source = $metadata['source'] ?? [];

        return [
            'code' => $line->source_code ?? $source['code'] ?? null,
            'description' => $line->description ?? $source['description'] ?? null,
        ];
    }

    private function requestedActive(object $rule): bool
    {
        return (bool) ($rule->import_metadata['requested_active'] ?? $rule->active ?? true);
    }

    private function normalizeName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name), 'UTF-8');
    }
}
