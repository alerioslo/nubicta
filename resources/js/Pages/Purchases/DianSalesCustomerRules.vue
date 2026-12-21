<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import DianRuleSelect from './DianRuleSelect.vue';
import Pager from '../../Components/Pager.vue';
import { confirmDialog } from '../../composables/dialog';

const props = defineProps({
    section: { type: String, required: true },
    rules: { type: Object, required: true },
    payments: { type: Object, required: true },
    customerFilter: { type: String, default: '' },
    customerName: { type: String, default: '' },
    canManage: { type: Boolean, default: false },
    mappingStatus: { type: String, default: '' },
    paymentStatus: { type: String, default: '' },
});
const customer = ref(props.customerFilter);
const customerLabel = ref(props.customerName ? `${props.customerFilter} - ${props.customerName}` : props.customerFilter);
const mappingStatus = ref(props.mappingStatus);
const paymentStatus = ref(props.paymentStatus);
const sourceMode = ref('default');
const sourceLabel = ref('');
const targetLabel = ref('');
const paymentLabel = ref('');
const editingPayment = ref(false);
const rule = useForm({ customer: '', source_key: 'default', target_type: 'Producto', target_id: null, active: true });
const payment = useForm({ customer: '', payment_method_id: null });
const sourceUrl = computed(() => `/bandeja-dian/reglas/items-venta?customer=${encodeURIComponent(customer.value || '')}`);
const targetUrl = computed(() => rule.target_type === 'Producto' ? '/api/buscar/productos' : '/api/cuentas');

function selectCustomer(item) {
    customer.value = item?.id ?? '';
    customerLabel.value = item?.label ?? '';
    rule.reset();
    payment.reset();
    editingPayment.value = false;
    sourceLabel.value = '';
    targetLabel.value = '';
    paymentLabel.value = '';
    sourceMode.value = 'default';
    router.get('/bandeja-dian/reglas', {
        direccion: 'ventas', lista: props.section === 'payments' ? 'pagos' : 'reglas', customer: customer.value,
        estado: mappingStatus.value, payment_estado: paymentStatus.value,
    }, { only: ['salesRules', 'salesPayments', 'customerFilter'], preserveState: true, preserveScroll: true, replace: true });
}
function updateStatus() {
    router.get('/bandeja-dian/reglas', {
        direccion: 'ventas', lista: props.section === 'payments' ? 'pagos' : 'reglas', customer: customer.value,
        estado: mappingStatus.value, payment_estado: paymentStatus.value,
    }, { only: ['salesRules', 'salesPayments'], preserveState: true, preserveScroll: true, replace: true });
}
function saveRule() {
    rule.customer = customer.value;
    if (sourceMode.value !== 'item') rule.source_key = sourceMode.value;
    rule.post('/bandeja-dian/reglas/clientes', {
        preserveScroll: true,
        onSuccess: () => { rule.reset(); sourceMode.value = 'default'; sourceLabel.value = ''; targetLabel.value = ''; },
    });
}
function savePayment() {
    payment.customer = customer.value;
    payment.post('/bandeja-dian/reglas/pagos-venta', {
        preserveScroll: true,
        onSuccess: () => { payment.reset(); paymentLabel.value = ''; editingPayment.value = false; },
    });
}
function editPayment(row) {
    customer.value = String(row.customer_identification);
    customerLabel.value = `${row.customer_identification} - ${row.customer_name ?? ''}`;
    rule.reset();
    payment.reset();
    payment.payment_method_id = row.payment_method_id;
    paymentLabel.value = row.method ?? '';
    sourceLabel.value = '';
    targetLabel.value = '';
    sourceMode.value = 'default';
    editingPayment.value = true;
    router.get('/bandeja-dian/reglas', {
        direccion: 'ventas', lista: 'pagos', customer: customer.value, estado: mappingStatus.value, payment_estado: paymentStatus.value,
    }, { only: ['salesRules', 'salesPayments', 'customerFilter'], preserveState: true, preserveScroll: true, replace: true });
}
function cancelPaymentEdit() {
    payment.reset();
    paymentLabel.value = '';
    editingPayment.value = false;
}
async function remove(path, label) {
    if (await confirmDialog(`¿Eliminar ${label}?`)) router.delete(path, { preserveScroll: true });
}
</script>

<template>
    <section class="s-card mt-0 md:mx-[22px]">
        <h2 class="border-b border-line px-4 py-3 text-[15px] font-semibold text-ink">
            {{ section === 'mapping' ? 'Reglas de mapeo por cliente' : 'Formas de pago por cliente' }}
        </h2>
        <div class="p-4">
            <label class="flex max-w-lg flex-col gap-1 text-[12px] text-ink">Cliente de las ventas importadas
                <DianRuleSelect v-model="customer" v-model:label="customerLabel" url="/bandeja-dian/reglas/clientes" placeholder="Todos los clientes" @pick="selectCustomer" />
            </label>
            <label class="mt-3 flex max-w-xs flex-col gap-1 text-[12px] text-ink">Estado
                <select v-if="section === 'mapping'" v-model="mappingStatus" class="s-input" @change="updateStatus">
                    <option value="">Todos</option><option value="activa">Activas</option><option value="inactiva">Inactivas</option>
                    <option value="pendiente">Pendientes</option><option value="origen_inexistente">Origen inexistente</option>
                    <option value="destino_inexistente">Destino inexistente</option>
                </select>
                <select v-else v-model="paymentStatus" class="s-input" @change="updateStatus">
                    <option value="">Todos</option><option value="activa">Activas</option><option value="inactiva">Inactivas</option>
                    <option value="pendiente">Pendientes</option><option value="origen_inexistente">Origen inexistente</option>
                    <option value="destino_inexistente">Destino inexistente</option>
                </select>
            </label>
            <p v-if="section === 'mapping'" class="mt-2 text-[12px] text-muted">Prioridad: regla específica del cliente, regla predeterminada del cliente y mapeo general de producto.</p>
        </div>
        <form v-if="canManage && customer && section === 'mapping'" class="grid gap-3 border-t border-line p-4 md:grid-cols-3" @submit.prevent="saveRule">
            <label class="flex flex-col gap-1 text-[12px] text-ink">Ítem de origen
                <select v-model="sourceMode" class="s-input" @change="rule.source_key = sourceMode === 'item' ? '' : sourceMode; sourceLabel = ''; if (['charge', 'rounding'].includes(sourceMode)) { rule.target_type = 'Cuenta contable'; rule.target_id = null; targetLabel = ''; }">
                    <option value="default">Regla predeterminada</option><option value="item">Ítem específico</option>
                    <option value="charge">Todos los cargos del documento</option><option value="rounding">Redondeo del documento</option>
                </select>
                <DianRuleSelect v-if="sourceMode === 'item'" :key="customer" v-model="rule.source_key" v-model:label="sourceLabel" :url="sourceUrl" placeholder="Seleccionar ítem del cliente" />
            </label>
            <label class="flex flex-col gap-1 text-[12px] text-ink">Tipo de destino
                <select v-model="rule.target_type" class="s-input" @change="rule.target_id = null; targetLabel = ''">
                    <option v-if="!['charge', 'rounding'].includes(sourceMode)">Producto</option><option>Cuenta contable</option>
                </select>
                <DianRuleSelect v-model="rule.target_id" v-model:label="targetLabel" :url="targetUrl" placeholder="Seleccionar destino activo" />
            </label>
            <div class="flex items-end gap-3">
                <label class="text-[13px]"><input v-model="rule.active" type="checkbox" /> Activa</label>
                <button class="s-btn s-btn-primary" :disabled="rule.processing || !rule.target_id || (sourceMode === 'item' && !rule.source_key)">Guardar regla</button>
            </div>
            <p v-for="error in Object.values(rule.errors)" :key="error" class="s-error md:col-span-3">{{ error }}</p>
        </form>
        <form v-if="canManage && customer && section === 'payments'" class="flex flex-wrap items-end gap-3 border-t border-line p-4" @submit.prevent="savePayment">
            <label class="flex min-w-[260px] flex-col gap-1 text-[12px] text-ink">Forma de pago habilitada para ventas
                <DianRuleSelect v-model="payment.payment_method_id" v-model:label="paymentLabel" url="/bandeja-dian/reglas/pagos-venta" placeholder="Seleccionar forma de pago" />
            </label>
            <button class="s-btn s-btn-primary" :disabled="payment.processing || !payment.payment_method_id">{{ editingPayment ? 'Actualizar forma de pago' : 'Guardar forma de pago' }}</button>
            <button v-if="editingPayment" type="button" class="s-btn s-btn-outline" :disabled="payment.processing" @click="cancelPaymentEdit">Cancelar</button>
            <p v-for="error in Object.values(payment.errors)" :key="error" class="s-error w-full">{{ error }}</p>
        </form>
        <div class="s-table-wrap">
            <table v-if="section === 'mapping'" class="s-table w-full">
                <thead><tr><th>Cliente</th><th>Regla</th><th>Destino</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="row in rules.data" :key="row.id">
                        <td>{{ row.customer }} - {{ row.customer_name }}</td><td>{{ row.source }}</td>
                        <td>{{ row.target_type }} · {{ row.target }}<p v-if="row.validation_message" class="mt-1 text-[11px] text-danger">{{ row.validation_message }}</p></td>
                        <td>{{ row.source_missing ? 'Origen inexistente' : row.target_missing ? 'Destino inexistente' : row.active ? 'Activa' : 'Inactiva' }}</td>
                        <td><button v-if="canManage" type="button" class="font-semibold text-danger" @click="remove(`/bandeja-dian/reglas/clientes/${row.id}`, 'la regla')">Eliminar</button></td>
                    </tr>
                    <tr v-if="!rules.data.length"><td colspan="5" class="py-6 text-center text-muted">No hay reglas de clientes.</td></tr>
                </tbody>
            </table>
            <table v-else class="s-table w-full">
                <thead><tr><th>Cliente</th><th>Forma de pago</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="row in payments.data" :key="row.id ?? row.customer_identification">
                        <td>{{ row.customer_identification }} - {{ row.customer_name }}</td><td>{{ row.method || 'Pendiente' }}</td>
                        <td>
                            <span>{{ row.source_missing ? 'Origen inexistente' : row.target_missing ? 'Destino inexistente' : row.row_status === 'activa' ? 'Activa' : row.row_status === 'inactiva' ? 'Inactiva' : 'Pendiente' }}</span>
                            <p v-if="row.validation_message" class="mt-1 text-[11px] text-danger">{{ row.validation_message }}</p>
                        </td>
                        <td>
                            <button v-if="canManage" type="button" class="mr-3 font-semibold text-primary" @click="editPayment(row)">{{ row.pending ? 'Configurar' : 'Editar' }}</button>
                            <button v-if="canManage && row.id" type="button" class="font-semibold text-danger" @click="remove(`/bandeja-dian/reglas/pagos-venta/${row.id}`, 'la forma de pago')">Eliminar</button>
                        </td>
                    </tr>
                    <tr v-if="!payments.data.length"><td colspan="4" class="py-6 text-center text-muted">No hay formas de pago configuradas.</td></tr>
                </tbody>
            </table>
        </div>
        <Pager v-if="section === 'mapping' && rules.data.length" :paginator="rules" page-param="sales_rules_page" preserve-viewport />
        <Pager v-if="section === 'payments' && payments.data.length" :paginator="payments" page-param="sales_payments_page" preserve-viewport />
    </section>
</template>
