<?php

namespace App\Services\Dian;

use App\Models\Account;
use App\Models\DianSalesCustomerRule;
use App\Models\DianSalesProductMapping;
use App\Models\Product;
use App\Support\SupplierIdentifier;
use RuntimeException;

class SalesProductResolver
{
    /** @return array{type:string,id:int,origin:string}|null */
    public function resolve(string $customer, string $sourceKey): ?array
    {
        $customer = SupplierIdentifier::normalize($customer);
        $rules = DianSalesCustomerRule::query()->where('customer_identification', $customer)
            ->where('active', true)->whereIn('source_key', [$sourceKey, 'default'])->get()->keyBy('source_key');
        $rule = $rules->get($sourceKey) ?? $rules->get('default');
        if ($rule) {
            if ($rule->target_type === 'Producto'
                && Product::query()->where('active', true)->whereKey($rule->product_id)->exists()) {
                return ['type' => 'Producto', 'id' => (int) $rule->product_id, 'origin' => $rule->source_key === 'default' ? 'cliente_predeterminado' : 'cliente_especifico'];
            }
            if ($rule->target_type === 'Cuenta contable'
                && Account::query()->where('active', true)->where('transactional', true)->whereKey($rule->account_id)->exists()) {
                return ['type' => 'Cuenta contable', 'id' => (int) $rule->account_id, 'origin' => $rule->source_key === 'default' ? 'cliente_predeterminado' : 'cliente_especifico'];
            }
            throw new RuntimeException('El destino de la regla del cliente no está activo o ya no existe.');
        }
        $mapping = DianSalesProductMapping::query()->where('source_key', $sourceKey)->where('active', true)->first();
        if (! $mapping) {
            return null;
        }
        if (! Product::query()->where('active', true)->whereKey($mapping->product_id)->exists()) {
            throw new RuntimeException('El producto del mapeo general no está activo o ya no existe.');
        }

        return ['type' => 'Producto', 'id' => (int) $mapping->product_id, 'origin' => 'general'];
    }
}
