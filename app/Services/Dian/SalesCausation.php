<?php

namespace App\Services\Dian;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DianSalesCustomerPayment;
use App\Models\DianSalesCustomerRule;
use App\Models\DianSalesInboxDocument;
use App\Models\DianSupplierMappingRule;
use App\Models\DocumentType;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\Tax;
use App\Services\Accounting\AccountResolver;
use App\Services\Documents\TradeRegistrar;
use App\Services\Documents\Numbering;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use App\Support\SupplierIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SalesCausation
{
    public static function available(): bool
    {
        return Schema::hasColumn('dian_sales_inbox_documents', 'mass_ready_at')
            && Schema::hasColumn('sales_document_items', 'account_id')
            && Schema::hasTable('dian_sales_product_mappings')
            && Schema::hasTable('dian_sales_customer_rules')
            && Schema::hasTable('dian_sales_customer_payments')
            && Schema::hasTable('dian_sales_mass_runs')
            && Schema::hasColumn('dian_sales_mass_runs', 'skipped')
            && Schema::hasTable('dian_sales_mass_run_documents')
            && Schema::hasTable('dian_sales_adjustments');
    }

    public function __construct(
        private readonly SupplierInvoiceParser $parser,
        private readonly SalesProductResolver $resolver,
        private readonly TradeRegistrar $registrar,
        private readonly SalesDocumentVerification $verification,
    ) {}

    public function draft(DianSalesInboxDocument $document): array
    {
        $xml = Storage::disk('local')->get($document->xml_path);
        if (! is_string($xml)) {
            throw new RuntimeException('No se encontró el XML importado.');
        }
        $data = $this->parser->parse($xml);
        $this->assertDocument($document, $data);
        $lines = [];
        foreach ($data['lines'] as $index => $line) {
            $key = DianSupplierMappingRule::sourceKey($line['code'] ?? null, $line['description'] ?? '');
            try {
                $target = $this->resolver->resolve($document->customer_identification, $key);
                $error = null;
            } catch (RuntimeException $e) {
                $target = null;
                $error = $e->getMessage();
            }
            $label = null;
            if ($target) {
                $model = $target['type'] === 'Producto'
                    ? Product::query()->find($target['id'])
                    : Account::query()->find($target['id']);
                $label = $model ? trim($model->code.' - '.$model->name) : null;
            }
            $lines[] = [
                'index' => $index, 'source_key' => $key, 'code' => $line['code'], 'description' => $line['description'],
                'quantity' => $line['quantity'], 'price' => $line['price'], 'subtotal' => $line['subtotal'],
                'tax' => (float) $line['tax'] + array_sum(array_column($line['extra_taxes'], 'amount')),
                'target' => $target, 'target_label' => $label, 'error' => $error,
            ];
        }
        $types = DocumentType::query()->where('type', $document->document_class)->where('active', true)
            ->where('automatic_number', false)->where('electronic_type', 'NoElectronic')->orderBy('name')->get(['id', 'name', 'code']);
        $paymentRule = DianSalesCustomerPayment::query()->where('customer_identification', $document->customer_identification)->where('active', true)->first();
        $adjustments = $this->adjustments($data);
        foreach ($adjustments as &$adjustment) {
            try {
                $account = $this->adjustmentAccount($document, $adjustment['kind']);
                $adjustment['account_id'] = $account?->id;
                $adjustment['account_label'] = $account ? trim($account->code.' - '.$account->name) : null;
                $adjustment['error'] = null;
            } catch (RuntimeException $e) {
                $adjustment['account_id'] = null;
                $adjustment['account_label'] = null;
                $adjustment['error'] = $e->getMessage();
            }
        }
        unset($adjustment);

        return [
            'document' => $data, 'lines' => $lines, 'types' => $types,
            'adjustments' => $adjustments,
            'default_type' => $types->count() === 1 ? $types->first()->id : null,
            'payment_id' => $paymentRule?->payment_method_id,
            'payment_label' => $paymentRule?->payment_method_id ? PaymentMethod::query()->whereKey($paymentRule->payment_method_id)->value('name') : null,
        ];
    }

    /** @param array<int,array{source_key:string,type:string,id:int}> $overrides */
    public function prepare(DianSalesInboxDocument $document, array $data, array $overrides = [], ?int $typeId = null, ?int $paymentId = null, ?float $exchangeRate = null, array $adjustmentAccounts = []): array
    {
        if ($document->status !== 'Pendiente') {
            throw new RuntimeException('El documento ya no está pendiente de causar.');
        }
        $this->assertDocument($document, $data);
        app(Numbering::class)->historicalNumber($document->number);
        [$currency, $rate] = $this->currency($data, $exchangeRate);
        $adjustments = $this->adjustments($data);
        if ($adjustmentAccounts === [] && $adjustments) {
            foreach ($adjustments as $adjustment) {
                $account = $this->adjustmentAccount($document, $adjustment['kind']);
                if (! $account) {
                    throw new RuntimeException('Falta una cuenta contable para cargos o redondeos; configúrala en la regla del cliente o selecciónala en la causación manual.');
                }
                $adjustmentAccounts[] = $account->id;
            }
        }
        if (count($adjustmentAccounts) !== count($adjustments) || ! array_is_list($adjustmentAccounts)) {
            throw new RuntimeException('Selecciona manualmente una cuenta contable para cada cargo y redondeo del XML.');
        }
        foreach ($adjustments as $index => &$adjustment) {
            $accountId = (int) $adjustmentAccounts[$index];
            if (! Account::query()->whereKey($accountId)->where('active', true)->where('transactional', true)->exists()) {
                throw new RuntimeException('La cuenta de un cargo o redondeo no está activa o no permite movimientos.');
            }
            $adjustment['account_id'] = $accountId;
        }
        unset($adjustment);
        if (! $data['date'] || ! $data['lines'] || (float) $data['totals']['total'] <= 0) {
            throw new RuntimeException('El documento debe tener fecha, líneas y total positivo.');
        }
        if ($data['due_date'] && $data['due_date'] < $data['date']) {
            throw new RuntimeException('La fecha de vencimiento del XML es anterior a la fecha del documento.');
        }
        $types = DocumentType::query()->where('type', $document->document_class)->where('active', true)
            ->where('automatic_number', false)->where('electronic_type', 'NoElectronic')
            ->when($typeId, fn ($q) => $q->whereKey($typeId))->limit(2)->get();
        if ($types->count() !== 1) {
            throw new RuntimeException('Selecciona un tipo de documento activo, manual y no electrónico para esta clase de venta.');
        }
        $related = null;
        if (in_array($document->document_class, ['NC', 'ND'], true)) {
            if (blank($data['related_cufe'])) {
                throw new RuntimeException('La nota no identifica el CUFE de la factura que modifica.');
            }
            $bases = SalesDocument::query()->where('type', 'FV')->where('status', '!=', 'annulled')
                ->whereRaw('LOWER(cufe) = ?', [mb_strtolower(trim($data['related_cufe']))])->limit(2)->get();
            if ($bases->count() !== 1 || SupplierIdentifier::normalize($bases->first()->contact?->identification) !== $document->customer_identification) {
                throw new RuntimeException('Primero registra una única factura base vigente del mismo cliente con el CUFE referenciado.');
            }
            $related = $bases->first();
        }
        $items = [];
        $adjustmentLines = [];
        foreach ($data['lines'] as $index => $line) {
            $sourceQuantity = (float) $line['quantity'];
            $sourcePrice = (float) $line['price'];
            $sourceGross = $sourceQuantity * $sourcePrice;
            $quantity = round($sourceQuantity, 4);
            $price = round($sourcePrice, 6);
            $subtotal = (float) $line['subtotal'];
            $precisionLoss = abs($sourceQuantity - $quantity) > 0.0000001 || abs($sourcePrice - $price) > 0.000000001;
            if ($sourceQuantity <= 0 || $quantity <= 0 || $price < 0 || $subtotal < 0) {
                throw new RuntimeException('La cantidad o precio del ítem '.($index + 1).' no se puede registrar sin pérdida de precisión.');
            }
            if ($precisionLoss) {
                $adjustmentLines[$index] = true;
            }
            $sourceKey = DianSupplierMappingRule::sourceKey($line['code'] ?? null, $line['description'] ?? '');
            $override = $overrides[$index] ?? null;
            if ($override && ($override['source_key'] ?? '') !== $sourceKey) {
                throw new RuntimeException('Los ítems del XML confirmado no coinciden con los revisados.');
            }
            $target = $override ? $this->validateTarget($override) : $this->resolver->resolve($document->customer_identification, $sourceKey);
            if (! $target) {
                throw new RuntimeException('Falta mapear el producto del ítem '.($index + 1).'.');
            }
            $taxId = null;
            if ($line['tax_scheme'] !== '' || (float) $line['tax'] !== 0.0) {
                $taxes = Tax::query()->where('active', true)->where('fixed_value', false)
                    ->where('dian_code', $line['tax_scheme'])->where('percentage', $line['tax_percent'])
                    ->whereIn('type', ['IVA', 'Impoconsumo'])->limit(2)->get();
                if ($taxes->count() !== 1) {
                    throw new RuntimeException('El impuesto del ítem '.($index + 1).' no tiene una coincidencia local única y activa.');
                }
                $tax = $taxes->first();
                $this->assertTaxAccount($tax, $document->document_class);
                $taxId = $tax->id;
            }
            $extraTaxIds = [];
            foreach ($line['extra_taxes'] as $extra) {
                $taxes = Tax::query()->where('active', true)->where('fixed_value', false)
                    ->where('dian_code', $extra['scheme'])->where('percentage', $extra['percent'])
                    ->whereIn('type', ['IVA', 'Impoconsumo'])->limit(2)->get();
                if ($taxes->count() !== 1) {
                    throw new RuntimeException('Un impuesto adicional del ítem '.($index + 1).' no tiene una coincidencia local única y activa.');
                }
                $tax = $taxes->first();
                if ($tax->id === $taxId || in_array($tax->id, $extraTaxIds, true)) {
                    throw new RuntimeException('El ítem '.($index + 1).' repite un impuesto y requiere revisión contable manual.');
                }
                $this->assertTaxAccount($tax, $document->document_class);
                $extraTaxIds[] = $tax->id;
            }
            $gross = round($quantity * $price, 2);
            $sourceTaxes = (float) $line['tax'] + array_sum(array_column($line['extra_taxes'], 'amount'));
            if (! $precisionLoss && ! $line['has_discount'] && abs($gross - $subtotal - $sourceTaxes) <= 0.01 && $sourceTaxes > 0) {
                $price = round($subtotal / $quantity, 6);
                $gross = round($quantity * $price, 2);
            }
            if (! $line['has_discount'] && abs($gross - $subtotal) > 0.001) {
                $price = round($subtotal / $quantity, 6);
                $gross = round($quantity * $price, 2);
                $adjustmentLines[$index] = true;
            }
            $discount = $line['has_discount']
                ? ($precisionLoss ? round($sourceGross - $subtotal, 2) : round($gross - $subtotal, 2))
                : 0.0;
            if ($discount < -0.01 || $discount > $gross || ($gross === 0.0 && $subtotal > 0)) {
                throw new RuntimeException('El valor del ítem '.($index + 1).' no coincide con su precio y cantidad.');
            }
            $items[] = [
                'product_id' => $target['type'] === 'Producto' ? $target['id'] : null,
                'account_id' => $target['type'] === 'Cuenta contable' ? $target['id'] : null,
                'description' => $line['description'], 'quantity' => $quantity, 'price' => $price,
                'discount' => TradeRegistrar::discountPercent($quantity, $price, max($discount, 0)),
                'tax_id' => $taxId, 'extra_tax_ids' => $extraTaxIds,
            ];
        }
        $credit = $document->document_class !== 'FV';
        $payments = [];
        if (! $credit) {
            $paymentId ??= DianSalesCustomerPayment::query()->where('customer_identification', $document->customer_identification)->where('active', true)->value('payment_method_id');
            $method = $paymentId ? PaymentMethod::query()->where('active', true)->find($paymentId) : null;
            if (! $method || ! in_array('FV', (array) $method->document_types, true)) {
                throw new RuntimeException('Selecciona una forma de pago activa y habilitada para ventas.');
            }
            $accounts = app(AccountResolver::class);
            $accountId = $accounts->paymentMethod($method);
            $account = Account::query()->where('active', true)->where('transactional', true)->find($accountId);
            if (! $account || (str_starts_with((string) $account->code, '1305') !== ($data['payment_means'] === '2'))) {
                throw new RuntimeException('La cuenta de la forma de pago no corresponde al medio de pago de la factura o no está activa.');
            }
            if ($data['payment_means'] === '2' && $data['due_date'] && $data['due_date'] !== $data['date'] && ! $method->due_date) {
                throw new RuntimeException('La forma de pago debe permitir vencimiento para conservar la fecha de la factura.');
            }
            $payments[] = ['method_id' => $method->id, 'value' => (float) $data['totals']['total'], 'due_date' => $data['due_date'] ?: $data['date']];
        }
        $form = ['doc' => $document->document_class, 'purchase' => false, 'payments' => true];
        if ($related) {
            $form['related'] = 'ventas';
        }
        $values = [
            'document_type' => $types->first()->id, 'date' => $data['date'], 'related_id' => $related?->id,
            'items' => $items, 'credit' => $credit, 'payments' => $payments,
            'due_date' => $data['due_date'] ?: $data['date'], 'currency' => $currency, 'exchange_rate' => $rate,
            'observations' => 'Documento importado de otro sistema. CUFE/CUDE '.$document->cufe,
            'historical_adjustments' => $adjustments,
        ];
        $retentions = [];
        foreach ($data['withholdings'] as $withholding) {
            $taxes = Tax::query()->where('active', true)->where('fixed_value', false)
                ->where('dian_code', $withholding['scheme'])
                ->whereIn('type', ['Retefuente', 'ReteIVA', 'ReteICA'])->get()
                ->filter(fn (Tax $tax) => abs(Tax::percent($tax->type, $tax->percentage) - (float) $withholding['percent']) < 0.00001);
            if ($taxes->count() !== 1) {
                throw new RuntimeException('Una retención del XML no tiene una coincidencia local única y activa.');
            }
            $tax = $taxes->first();
            $this->assertTaxAccount($tax, $document->document_class);
            if (isset($retentions[$tax->type])) {
                throw new RuntimeException('Hay varias retenciones del mismo tipo y requieren revisión contable manual.');
            }
            $retentions[$tax->type] = $withholding;
            $values['summary_retentions'][$tax->type] = $tax->id;
        }
        if ($adjustmentLines) {
            $values['historical_line_taxes'] = [];
            foreach ($data['lines'] as $index => $sourceLine) {
                $values['historical_line_taxes'][] = isset($adjustmentLines[$index]) ? [
                    'tax' => (float) $sourceLine['tax'],
                    'extra_taxes' => array_map(fn ($extra) => (float) $extra['amount'], $sourceLine['extra_taxes']),
                ] : null;
            }
        }
        $calculated = $this->registrar->calculate($values, false, true);
        foreach ($calculated['lines'] as $index => $line) {
            $source = $data['lines'][$index];
            if (isset($adjustmentLines[$index])) {
                $sourceBase = round((float) $source['subtotal'], 2);
                $expectedTax = $line['charge']
                    ? TradeRegistrar::split($sourceBase, (float) $line['charge']->percentage / 100, false)[1] - $sourceBase
                    : 0.0;
                if (abs((float) $source['tax'] - $expectedTax) > 0.01) {
                    throw new RuntimeException('La base o impuesto del ítem '.($index + 1).' no coincide con el XML.');
                }
            }
            if ((! isset($adjustmentLines[$index]) && abs((float) $line['base'] - (float) $source['subtotal']) > 0.001)
                || abs((float) $line['tax'] - (float) $source['tax']) > 0.001) {
                throw new RuntimeException('La base o impuesto del ítem '.($index + 1).' no coincide con el XML.');
            }
            foreach ($line['extra_taxes'] as $extraIndex => $extra) {
                $sourceExtra = $source['extra_taxes'][$extraIndex];
                if (isset($adjustmentLines[$index])
                    && (abs((float) $sourceExtra['base'] - (float) $source['subtotal']) > 0.001
                        || abs((float) $sourceExtra['amount'] - round((float) $source['subtotal'] * (float) $extra['tax']->percentage / 100, 2)) > 0.01)) {
                    throw new RuntimeException('La base o el valor de un impuesto adicional del ítem '.($index + 1).' no coincide con el XML.');
                }
                if ((! isset($adjustmentLines[$index]) && abs((float) $line['base'] - (float) $sourceExtra['base']) > 0.001)
                    || abs((float) $extra['value'] - (float) $sourceExtra['amount']) > 0.001) {
                    throw new RuntimeException('La base o el valor de un impuesto adicional del ítem '.($index + 1).' no coincide con el XML.');
                }
            }
        }
        $precisionAdjustments = [];
        foreach (array_keys($adjustmentLines) as $index) {
            $sourceLine = $data['lines'][$index];
            $calculatedLine = $calculated['lines'][$index];
            $amount = round((float) $sourceLine['subtotal'] - (float) $calculatedLine['base'], 2);
            if ($amount === 0.0) {
                continue;
            }
            $category = $amount > 0 ? 'Ingresos' : 'Gastos';
            $account = Account::query()->where('name', 'like', '%Ajuste al Peso%')
                ->where('category', $category)->where('active', true)->where('transactional', true)
                ->orderBy('id')->first();
            if (! $account) {
                throw new RuntimeException('La cantidad o precio del ítem '.($index + 1).' no se puede registrar sin pérdida de precisión y no existe cuenta de Ajuste al Peso para '.$category);
            }
            $precisionAdjustments[] = [
                'kind' => 'ajuste_peso', 'description' => 'Ajuste al Peso - ítem '.($index + 1),
                'amount' => $amount, 'account_id' => $account->id,
            ];
        }
        if ($precisionAdjustments) {
            $values['historical_adjustments'] = [...$values['historical_adjustments'], ...$precisionAdjustments];
            $calculated = $this->registrar->calculate($values, false, true);
        }
        if (abs((float) $calculated['total'] - (float) $data['totals']['total']) > 0.001) {
            throw new RuntimeException('El total calculado no coincide con el documento DIAN.');
        }
        foreach ($calculated['summary'] as $summary) {
            $withholding = $retentions[$summary['tax']->type];
            if (abs((float) $summary['base'] - (float) $withholding['base']) > 0.001
                || abs((float) $summary['value'] - (float) $withholding['amount']) > 0.001) {
                throw new RuntimeException('La base o el valor de una retención no coincide con el XML; requiere revisión contable manual.');
            }
        }

        return ['form' => $form, 'data' => $values];
    }

    /** @param array<int,array{source_key:string,type:string,id:int}> $overrides */
    public function cause(DianSalesInboxDocument $document, array $overrides = [], ?int $typeId = null, ?int $paymentId = null, string $mode = 'manual', ?float $exchangeRate = null, array $adjustmentAccounts = [], ?\Closure $authorize = null): SalesDocument
    {
        $original = $this->draft($document)['document'];
        $confirmed = $this->verification->verify($document->cufe);
        $trusted = $this->parser->parse($confirmed['xml']);
        $this->assertDocument($document, $trusted);
        if ($this->comparable($original) !== $this->comparable($trusted)) {
            throw new RuntimeException('El XML importado difiere del XML recuperado de la DIAN; revisa el documento antes de causarlo.');
        }
        $path = 'dian/emitidos/'.CurrentCompany::id().'/confirmados/'.Str::uuid();
        $disk = Storage::disk('local');
        if (! $disk->put($path.'.xml', $confirmed['xml']) || ! $disk->put($path.'.respuesta.xml', $confirmed['response'])) {
            $disk->delete([$path.'.xml', $path.'.respuesta.xml']);
            throw new RuntimeException('No fue posible guardar el XML y la confirmación de la DIAN.');
        }
        try {
            return DB::transaction(function () use ($document, $trusted, $overrides, $typeId, $paymentId, $confirmed, $path, $mode, $exchangeRate, $adjustmentAccounts, $authorize) {
                DB::table('companies')->where('id', CurrentCompany::id())->lockForUpdate()->first();
                $locked = DianSalesInboxDocument::query()->lockForUpdate()->findOrFail($document->id);
                $authorize?->__invoke();
                if ($mode === 'masiva' && ($locked->mass_excluded || ! $locked->mass_ready_at)) {
                    throw new RuntimeException('El documento dejó de estar habilitado para causación masiva.');
                }
                $prepared = $this->prepare($locked, $trusted, $overrides, $typeId, $paymentId, $exchangeRate, $adjustmentAccounts);
                $existing = SalesDocument::query()->whereRaw('LOWER(cufe) = ?', [mb_strtolower($locked->cufe)])->lockForUpdate()->exists();
                if ($existing) {
                    throw new RuntimeException('Ya existe una venta con este CUFE/CUDE; vuelve a importar para enlazarla.');
                }
                $contact = $this->customer($trusted['customer']);
                $prepared['data']['contact_id'] = $contact->id;
                $sale = $this->registrar->register($prepared['form'], $prepared['data'], [], $locked->number);
                $sale->forceFill([
                    'source' => 'dian', 'cufe' => $locked->cufe, 'dian_status' => 'Accepted',
                    'dian_message' => mb_substr($confirmed['message'], 0, 500),
                    'xml_path' => $path.'.xml', 'dian_response_path' => $path.'.respuesta.xml',
                ])->save();
                $locked->update(['status' => 'Causada', 'sales_document_id' => $sale->id, 'causation_mode' => $mode, 'mass_ready_at' => null, 'mass_message' => null]);

                return $sale;
            });
        } catch (Throwable $e) {
            $disk->delete([$path.'.xml', $path.'.respuesta.xml']);
            throw $e;
        }
    }

    private function assertDocument(DianSalesInboxDocument $document, array $data): void
    {
        $company = Company::query()->findOrFail(CurrentCompany::id());
        $direction = app(InboxDirection::class)->classify($data, (string) $company->nit);
        $type = $data['document_class'] === 'FC' ? 'FV' : $data['document_class'];
        if ($direction !== 'ventas' || $type !== $document->document_class
            || strcasecmp(trim((string) $data['cufe']), $document->cufe) !== 0
            || $data['number'] !== $document->number
            || SupplierIdentifier::normalize($data['customer']['nit']) !== $document->customer_identification
            || abs((float) $data['totals']['total'] - (float) $document->total) > 0.001) {
            throw new RuntimeException('El XML no coincide con los datos importados del documento.');
        }
    }

    private function comparable(array $data): array
    {
        $data['cufe'] = mb_strtolower(trim((string) $data['cufe']));
        $data['related_cufe'] = mb_strtolower(trim((string) $data['related_cufe']));
        unset($data['supplier']['contact_id'], $data['supplier']['exists']);

        return array_intersect_key($data, array_flip([
            'document_class', 'type_code', 'related_cufe', 'number', 'cufe', 'date', 'due_date', 'payment_means',
            'currency', 'exchange_rates', 'supplier', 'customer', 'lines', 'withholdings', 'charges', 'totals',
        ]));
    }

    private function adjustments(array $data): array
    {
        $adjustments = [];
        foreach ($data['charges'] as $charge) {
            $amount = (float) $charge['amount'];
            $description = trim((string) $charge['reason']) ?: 'Cargo del documento';
            if (! is_finite($amount) || $amount <= 0 || abs($amount - round($amount, 2)) > 0.0000001 || mb_strlen($description) > 500) {
                throw new RuntimeException('Un cargo del XML no tiene un valor o descripción válidos.');
            }
            $adjustments[] = ['kind' => 'cargo', 'description' => $description, 'amount' => $amount];
        }
        $rounding = (float) $data['totals']['rounding'];
        if ($rounding !== 0.0) {
            $adjustments[] = ['kind' => 'redondeo', 'description' => 'Redondeo del documento', 'amount' => $rounding];
        }

        return $adjustments;
    }

    private function adjustmentAccount(DianSalesInboxDocument $document, string $kind): ?Account
    {
        $key = $kind === 'cargo' ? 'charge' : 'rounding';
        $rule = DianSalesCustomerRule::query()->where('customer_identification', $document->customer_identification)
            ->where('source_key', $key)->where('active', true)->first();
        if (! $rule) {
            return null;
        }
        $account = $rule->target_type === 'Cuenta contable'
            ? Account::query()->whereKey($rule->account_id)->where('active', true)->where('transactional', true)->first()
            : null;
        if (! $account) {
            throw new RuntimeException('La cuenta de la regla de cargos o redondeo no está activa o ya no existe.');
        }

        return $account;
    }

    /** @return array{string, float} */
    private function currency(array $data, ?float $manualRate): array
    {
        $currency = strtoupper(trim((string) $data['currency']));
        if (! array_key_exists($currency, config('erp.currencies', ['COP' => 'Peso colombiano']))) {
            throw new RuntimeException("La moneda {$currency} no está habilitada en el sistema.");
        }
        if ($currency === 'COP') {
            if ($manualRate !== null && $manualRate !== 1.0) {
                throw new RuntimeException('Una factura en COP debe tener tasa de cambio 1.');
            }
            return ['COP', 1.0];
        }
        $rates = $data['exchange_rates'];
        if (count($rates) > 1) {
            throw new RuntimeException('El XML contiene varias tasas de cambio y requiere revisión manual.');
        }
        if ($rates) {
            $exchange = $rates[0];
            if (strtoupper($exchange['source']) !== $currency || strtoupper($exchange['target']) !== 'COP'
                || ($exchange['source_base'] !== '' && (! is_numeric($exchange['source_base']) || (float) $exchange['source_base'] !== 1.0))
                || ($exchange['target_base'] !== '' && (! is_numeric($exchange['target_base']) || (float) $exchange['target_base'] !== 1.0))
                || ! is_numeric($exchange['rate'])) {
                throw new RuntimeException('La tasa del XML no representa una conversión directa de la moneda del documento a COP.');
            }
            $rate = (float) $exchange['rate'];
            if ($manualRate !== null && abs($manualRate - $rate) > 0.00000001) {
                throw new RuntimeException('La tasa ingresada no coincide con la tasa del XML confirmado.');
            }
        } else {
            if ($manualRate === null) {
                throw new RuntimeException('El XML no incluye tasa de cambio; debes ingresarla en la causación manual.');
            }
            $rate = $manualRate;
        }
        if (! is_finite($rate) || $rate <= 0 || $rate >= 10000000000 || abs($rate - round($rate, 4)) > 0.00000001) {
            throw new RuntimeException('La tasa de cambio debe ser positiva y tener máximo cuatro decimales.');
        }

        return [$currency, $rate];
    }

    private function validateTarget(array $target): array
    {
        $id = (int) ($target['id'] ?? 0);
        $type = $target['type'] ?? '';
        $valid = match ($type) {
            'Producto' => Product::query()->where('active', true)->whereKey($id)->exists(),
            'Cuenta contable' => Account::query()->where('active', true)->where('transactional', true)->whereKey($id)->exists(),
            default => false,
        };
        if (! $valid) {
            throw new RuntimeException('El destino seleccionado no existe o no está activo en esta empresa.');
        }

        return ['type' => $type, 'id' => $id];
    }

    private function assertTaxAccount(Tax $tax, string $kind): void
    {
        $id = $kind === 'NC' ? $tax->sales_return_account_id : $tax->sales_account_id;
        if (! $id || ! Account::query()->whereKey($id)->where('active', true)->where('transactional', true)->exists()) {
            throw new RuntimeException("El impuesto {$tax->name} no tiene una cuenta de ventas activa para este documento.");
        }
    }

    private function customer(array $party): Contact
    {
        $id = SupplierIdentifier::normalize($party['nit']);
        $contacts = Contact::query()->whereIn('identification', array_unique([$party['nit'], $id]))->limit(2)->get();
        if ($contacts->count() > 1) {
            throw new RuntimeException('Hay varios clientes con la misma identificación; resuelve el duplicado antes de causar.');
        }
        $contact = $contacts->first();
        if (! $contact) {
            return Contact::create([
                'is_customer' => true, 'person_type' => $party['person_type'], 'identification_type' => $party['id_type'] ?: '31',
                'identification' => $id, 'dv' => $party['dv'] !== '' ? substr($party['dv'], 0, 1) : null,
                'first_name' => $party['person_type'] === 'natural' ? $party['name'] : null,
                'business_name' => $party['person_type'] === 'juridica' ? $party['name'] : null,
                'email' => $party['email'] ?: null, 'phone' => $party['phone'] ?: null, 'address' => $party['address'] ?: null,
                'municipality_code' => strlen($party['municipality_code']) === 5 ? $party['municipality_code'] : null,
                'department_code' => strlen($party['municipality_code']) === 5 ? substr($party['municipality_code'], 0, 2) : null,
                'vat_responsible' => $party['vat'],
            ]);
        }
        if (! $contact->is_customer) {
            $contact->update(['is_customer' => true]);
        }

        return $contact;
    }
}
