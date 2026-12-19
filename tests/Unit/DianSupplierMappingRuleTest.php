<?php

namespace Tests\Unit;

use App\Models\DianSupplierMappingRule;
use Tests\TestCase;

class DianSupplierMappingRuleTest extends TestCase
{
    public function test_source_key_normalizes_codes_and_descriptions(): void
    {
        $this->assertSame(
            DianSupplierMappingRule::sourceKey(' sku-01 ', 'ignored'),
            DianSupplierMappingRule::sourceKey('SKU-01', 'different description')
        );
        $this->assertSame(
            DianSupplierMappingRule::sourceKey(null, '  Café   molido '),
            DianSupplierMappingRule::sourceKey('', 'café molido')
        );
        $this->assertNotSame(
            DianSupplierMappingRule::sourceKey('SKU-01', 'Café molido'),
            DianSupplierMappingRule::sourceKey(null, 'SKU-01')
        );
    }
}
