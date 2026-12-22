<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import DocSearch from '../../Components/Forms/DocSearch.vue';

const props = defineProps({
    id: { type: Number, required: true },
    number: { type: String, required: true },
    kind: { type: String, required: true },
    customer: { type: String, required: true },
    total: { type: Number, required: true },
    draft: { type: Object, required: true },
});
const form = useForm({
    document_type: props.draft.default_type,
    payment_method_id: props.draft.payment_id,
    exchange_rate: null,
    adjustment_accounts: props.draft.adjustments.map((adjustment) => adjustment.account_id),
    targets: props.draft.lines.map((line) => ({
        source_key: line.source_key, type: line.target?.type ?? 'Producto',
        id: line.target?.id ?? null, label: line.target_label ?? '',
    })),
});
const paymentLabel = ref(props.draft.payment_label ?? '');
const adjustmentLabels = ref(props.draft.adjustments.map((adjustment) => adjustment.account_label ?? ''));
const money = (value) => Number(value || 0).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
function targetUrl(type) {
    return type === 'Producto' ? '/api/buscar/productos' : '/api/cuentas';
}
function submit() {
    form.post(`/bandeja-dian/ventas/${props.id}/causar`, { preserveScroll: true });
}
</script>

<template>
    <Head title="Causar documento de venta importado" />
    <div class="flex items-center justify-between border-b border-line bg-white px-[22px] py-[14px]">
        <h1 class="text-[22px] font-semibold text-ink">Causar {{ kind }} {{ number }}</h1>
        <Link href="/bandeja-dian?pestana=ventas" class="s-btn s-btn-outline">Volver a la bandeja</Link>
    </div>
    <section class="s-card m-4 space-y-3 p-4 md:mx-[22px]">
        <p class="text-[13px] text-muted">El documento se consultará y verificará en la DIAN real. No se volverá a emitir ni se consumirá una numeración electrónica.</p>
        <p class="text-[13px]"><b>Cliente:</b> {{ customer }} · <b>Total:</b> {{ money(total) }} {{ draft.document.currency }}</p>
        <div class="grid gap-3 md:grid-cols-2">
            <label class="flex flex-col gap-1 text-[13px]">Tipo de documento histórico *
                <select v-model="form.document_type" class="s-input">
                    <option :value="null">Selecciona un tipo manual y no electrónico</option>
                    <option v-for="type in draft.types" :key="type.id" :value="type.id">{{ type.code }} - {{ type.name }}</option>
                </select>
                <span v-if="!draft.types.length" class="s-error">Crea un tipo de documento activo, manual y no electrónico para esta clase.</span>
            </label>
            <label v-if="kind === 'FV'" class="flex flex-col gap-1 text-[13px]">Forma de pago *
                <DocSearch v-model="form.payment_method_id" v-model:label="paymentLabel" url="/bandeja-dian/reglas/pagos-venta" placeholder="Buscar forma de pago para ventas" />
            </label>
            <label v-if="draft.document.currency !== 'COP' && !draft.document.exchange_rates?.length" class="flex flex-col gap-1 text-[13px]">Tasa de cambio a COP *
                <input v-model="form.exchange_rate" type="number" min="0.0001" step="0.0001" class="s-input" placeholder="Pesos por unidad de moneda" />
            </label>
            <p v-else-if="draft.document.currency !== 'COP'" class="text-[13px]">Tasa del XML: {{ draft.document.exchange_rates[0].rate }} COP por {{ draft.document.currency }}</p>
        </div>
    </section>
    <section v-if="draft.adjustments.length" class="s-card m-4 space-y-3 p-4 md:mx-[22px]">
        <h2 class="font-semibold">Cargos y redondeos del XML</h2>
        <p class="text-[13px] text-muted">Selecciona la cuenta contable correspondiente a cada valor.</p>
        <div v-for="(adjustment, index) in draft.adjustments" :key="index" class="grid items-center gap-2 md:grid-cols-2">
            <span>{{ adjustment.description }}: {{ money(adjustment.amount) }}<p v-if="adjustment.error" class="s-error">{{ adjustment.error }}</p></span>
            <DocSearch v-model="form.adjustment_accounts[index]" v-model:label="adjustmentLabels[index]" url="/api/cuentas" placeholder="Selecciona cuenta activa" />
        </div>
    </section>
    <section class="s-card m-4 md:mx-[22px]">
        <h2 class="border-b border-line p-4 font-semibold">Revisar productos y cuentas</h2>
        <div class="s-table-wrap">
            <table class="s-table w-full">
                <thead><tr><th>Ítem del XML</th><th>Cantidad</th><th>Base</th><th>Impuesto</th><th>Destino local</th></tr></thead>
                <tbody>
                    <tr v-for="(line, index) in draft.lines" :key="index">
                        <td>{{ line.code }} {{ line.description }}<p v-if="line.error" class="s-error">{{ line.error }}</p></td>
                        <td>{{ line.quantity }}</td><td>{{ money(line.subtotal) }}</td><td>{{ money(line.tax) }}</td>
                        <td class="min-w-[260px]">
                            <select v-model="form.targets[index].type" class="s-input mb-1" @change="form.targets[index].id = null; form.targets[index].label = ''">
                                <option>Producto</option><option>Cuenta contable</option>
                            </select>
                            <DocSearch v-model="form.targets[index].id" v-model:label="form.targets[index].label" :url="targetUrl(form.targets[index].type)" placeholder="Selecciona destino activo" />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="space-y-2 border-t border-line p-4">
            <p v-for="error in Object.values(form.errors)" :key="error" class="s-error" role="alert">{{ error }}</p>
            <button type="button" class="s-btn s-btn-primary" :disabled="form.processing || !form.document_type || (kind === 'FV' && !form.payment_method_id) || form.targets.some((target) => !target.id) || form.adjustment_accounts.some((id) => !id)" @click="submit">
                {{ form.processing ? 'Verificando…' : 'Verificar y causar' }}
            </button>
        </div>
    </section>
</template>
