<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import DocSearch from '../../Components/Forms/DocSearch.vue';
import Pager from '../../Components/Pager.vue';
import { confirmDialog } from '../../composables/dialog';

const props = defineProps({
    rules: Object, payments: Object, filters: Object, mappingFilters: Object, paymentFilters: Object,
    selectedSupplier: Object, origins: Object, canManage: Boolean,
});
const f = reactive({ supplier_nit: '', ...props.filters });
const mappingFilter = reactive({ item: '', origen: '', estado: '', ...props.mappingFilters });
const paymentFilter = reactive({ payment_q: '', payment_estado: '', ...props.paymentFilters });
const supplierLabel = ref(props.selectedSupplier?.label ?? '');
const supplierName = ref(props.selectedSupplier?.name ?? '');
const editingId = ref(null);
const sourceIsDefault = ref(true);
const paymentOpen = ref(false);
const ruleOpen = ref(false);
const activeList = ref('mapping');
const massChallenges = reactive({ mapping: '', payment: '' });
const challengeErrors = reactive({ mapping: '', payment: '' });
const targetUrls = { Producto: '/api/buscar/productos', 'Cuenta contable': '/api/cuentas', 'Activo fijo': '/api/buscar/activos' };
const ruleForm = useForm({
    supplier_nit: '', supplier_name: '', source_key: '', source_code: '', source_description: '',
    target_type: 'Producto', target_id: null, target_label: '', active: true, mass_assign: false, bulk_confirmation: '',
});
const paymentForm = useForm({
    supplier_nit: '', supplier_name: '', payment_method_id: null, payment_method_label: '',
    mass_assign: false, bulk_confirmation: '',
});
const sourceUrl = computed(() => `/bandeja-dian/reglas/items?supplier_nit=${encodeURIComponent(f.supplier_nit)}`);

function moveListTab(event) {
    const tabs = ['mapping', 'payments'];
    const currentIndex = tabs.indexOf(activeList.value);
    let nextIndex;
    if (event.key === 'Home') nextIndex = 0;
    else if (event.key === 'End') nextIndex = tabs.length - 1;
    else if (event.key === 'ArrowRight') nextIndex = (currentIndex + 1) % tabs.length;
    else if (event.key === 'ArrowLeft') nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
    else return;

    event.preventDefault();
    activeList.value = tabs[nextIndex];
    document.getElementById(`${tabs[nextIndex]}-tab`)?.focus();
}

function filter(section = 'all') {
    const params = {
        ...f,
        ...mappingFilter,
        ...paymentFilter,
        rules_per_page: props.rules.per_page,
        payments_per_page: props.payments.per_page,
    };
    Object.keys(params).forEach((key) => {
        if (params[key] === '') delete params[key];
    });
    if (section !== 'payments') params.rules_page = 1;
    if (section !== 'mapping') params.payments_page = 1;
    router.get('/bandeja-dian/reglas', params, {
        only: ['rules', 'payments', 'filters', 'mappingFilters', 'paymentFilters', 'selectedSupplier'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}
function selectSupplier(supplier) {
    f.supplier_nit = String(supplier?.id ?? '');
    supplierLabel.value = supplier?.label ?? '';
    supplierName.value = supplier?.name ?? '';
    editingId.value = null;
    sourceIsDefault.value = true;
    paymentOpen.value = false;
    ruleOpen.value = false;
    massChallenges.payment = '';
    massChallenges.mapping = '';
    challengeErrors.payment = '';
    challengeErrors.mapping = '';
    ruleForm.reset();
    ruleForm.clearErrors();
    paymentForm.reset();
    paymentForm.clearErrors();
    syncSupplierForms();
    filter();
}
async function toggleMassAssignment(kind, event) {
    const form = kind === 'mapping' ? ruleForm : paymentForm;
    const enabled = event.target.checked;
    form.mass_assign = enabled;
    form.bulk_confirmation = '';
    challengeErrors[kind] = '';
    massChallenges[kind] = '';
    if (!enabled) return;

    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.content
            ?? decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const response = await fetch('/bandeja-dian/reglas/confirmacion-masiva', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
            body: JSON.stringify({ kind }),
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message ?? 'No se pudo generar la confirmación masiva.');
        massChallenges[kind] = data.code;
    } catch (error) {
        form.mass_assign = false;
        event.target.checked = false;
        challengeErrors[kind] = error.message;
    }
}
function syncSupplierForms() {
    const supplierNit = String(f.supplier_nit ?? '');
    ruleForm.supplier_nit = supplierNit;
    ruleForm.supplier_name = supplierName.value;
    paymentForm.supplier_nit = supplierNit;
    paymentForm.supplier_name = supplierName.value;
}
function setSource(item) {
    ruleForm.mass_assign = false;
    ruleForm.bulk_confirmation = '';
    massChallenges.mapping = '';
    sourceIsDefault.value = false;
    ruleForm.source_key = item?.id ?? '';
    ruleForm.source_code = item?.source_code ?? '';
    ruleForm.source_description = item?.description ?? '';
}
function setRuleSourceMode() {
    ruleForm.source_key = '';
    ruleForm.source_code = '';
    ruleForm.source_description = '';
    if (!sourceIsDefault.value) {
        ruleForm.mass_assign = false;
        ruleForm.bulk_confirmation = '';
        massChallenges.mapping = '';
        challengeErrors.mapping = '';
    }
}
function setTargetType() {
    ruleForm.target_id = null;
    ruleForm.target_label = '';
}
function clearRule() {
    editingId.value = null;
    ruleForm.reset();
    ruleForm.clearErrors();
    sourceIsDefault.value = true;
    ruleOpen.value = false;
    massChallenges.mapping = '';
    challengeErrors.mapping = '';
    syncSupplierForms();
}
function saveRule() {
    syncSupplierForms();
    ruleForm.source_key = sourceIsDefault.value ? '' : ruleForm.source_key;
    const options = { preserveScroll: true, onSuccess: clearRule };
    if (editingId.value) ruleForm.put(`/bandeja-dian/reglas/${editingId.value}`, options);
    else ruleForm.post('/bandeja-dian/reglas', options);
}
function editRule(rule) {
    if (String(f.supplier_nit) !== String(rule.supplier_nit)) {
        f.supplier_nit = String(rule.supplier_nit);
        supplierLabel.value = `${rule.supplier_nit} - ${rule.supplier_name ?? ''}`;
        supplierName.value = rule.supplier_name ?? '';
        filter();
    }
    syncSupplierForms();
    editingId.value = rule.pending ? null : rule.id;
    sourceIsDefault.value = rule.source_key === 'default';
    ruleForm.source_key = sourceIsDefault.value ? '' : rule.source_key;
    ruleForm.source_code = rule.source_code ?? '';
    ruleForm.source_description = rule.source_description ?? '';
    ruleForm.target_type = rule.target_type ?? 'Producto';
    ruleForm.target_id = rule.product_id ?? rule.account_id ?? rule.fixed_asset_id ?? null;
    ruleForm.target_label = rule.target_label === 'Pendiente' ? '' : (rule.target_label ?? '');
    ruleForm.active = rule.pending ? true : rule.active;
    ruleForm.clearErrors();
    ruleOpen.value = true;
    paymentOpen.value = false;
}
async function deleteRule(rule) {
    if (await confirmDialog(`¿Eliminar la regla de ${rule.supplier_name}?`)) {
        router.delete(`/bandeja-dian/reglas/${rule.id}`, { preserveScroll: true });
    }
}
async function deletePayment(payment) {
    if (await confirmDialog(`¿Eliminar la forma de pago de ${payment.supplier_name}?`)) {
        router.delete(`/bandeja-dian/reglas/formas-pago/${payment.id}`, { preserveScroll: true });
    }
}
function editPayment(payment) {
    if (String(f.supplier_nit) !== String(payment.supplier_nit)) {
        f.supplier_nit = String(payment.supplier_nit);
        supplierLabel.value = `${payment.supplier_nit} - ${payment.supplier_name ?? ''}`;
        supplierName.value = payment.supplier_name ?? '';
        filter();
    }
    syncSupplierForms();
    paymentForm.payment_method_id = payment.payment_method_id;
    paymentForm.payment_method_label = payment.payment_method ?? '';
    paymentForm.clearErrors();
    paymentOpen.value = true;
    ruleOpen.value = false;
}
function savePayment() {
    syncSupplierForms();
    paymentForm.post('/bandeja-dian/reglas/forma-pago', {
        preserveScroll: true,
        onSuccess: () => {
            clearPayment();
        },
    });
}
function clearPayment() {
    paymentForm.reset();
    paymentForm.clearErrors();
    paymentOpen.value = false;
    massChallenges.payment = '';
    challengeErrors.payment = '';
    syncSupplierForms();
}
</script>

<template>
    <Head title="Reglas de causación DIAN" />
    <div class="flex items-center justify-between border-b border-line bg-white px-[22px] py-[14px]">
        <div>
            <h1 class="text-[24px] font-semibold text-ink">Reglas de causación DIAN</h1>
            <p class="mt-1 text-[13px] text-muted">Las reglas de IA quedan inactivas hasta que un usuario las revise y active.</p>
        </div>
        <Link href="/bandeja-dian" class="s-btn s-btn-outline">Volver a la bandeja</Link>
    </div>

    <section class="s-card mt-4 md:mx-[22px]">
        <form class="flex flex-wrap items-end gap-3 p-4" @submit.prevent="filter()">
            <label class="flex min-w-[260px] flex-1 flex-col text-[12px] text-ink">Tercero
                <DocSearch
                    v-model="f.supplier_nit"
                    v-model:label="supplierLabel"
                    url="/bandeja-dian/reglas/proveedores"
                    placeholder="Todos los terceros"
                    @pick="selectSupplier"
                />
            </label>
        </form>
    </section>
    <section v-if="canManage && f.supplier_nit" class="s-card mt-4 space-y-2 p-4 md:mx-[22px]">
            <section class="rounded border border-line">
                <button type="button" class="flex w-full items-center justify-between p-3 text-left font-semibold text-ink" @click="ruleOpen = !ruleOpen; paymentOpen = false; syncSupplierForms()">
                    <span>Crear/Editar Regla de mapeo de productos</span><span>{{ ruleOpen ? '−' : '+' }}</span>
                </button>
                <form v-if="ruleOpen" class="flex flex-col gap-3 border-t border-line p-3" @submit.prevent="saveRule">
                    <p class="text-[12px] text-muted">Tercero seleccionado: {{ supplierLabel }}.</p>
                    <div class="grid grid-cols-1 gap-3 lg:grid-cols-[minmax(190px,0.9fr)_minmax(170px,0.8fr)_minmax(250px,1.5fr)_auto_auto] lg:items-end">
                        <label class="flex min-w-0 flex-col text-[12px] text-ink">Regla
                            <span class="flex min-h-9 items-center gap-2"><input v-model="sourceIsDefault" type="checkbox" @change="setRuleSourceMode" /> Regla predeterminada del tercero</span>
                            <DocSearch v-if="!sourceIsDefault" :key="f.supplier_nit" :url="sourceUrl" v-model="ruleForm.source_key" v-model:label="ruleForm.source_description" placeholder="Buscar ítem pendiente o ya mapeado" @pick="setSource" />
                        </label>
                        <label class="flex min-w-0 flex-col text-[12px] text-ink">Tipo de destino
                            <select v-model="ruleForm.target_type" class="s-input" @change="setTargetType">
                                <option>Producto</option><option>Cuenta contable</option><option>Activo fijo</option>
                            </select>
                        </label>
                        <label class="flex min-w-0 flex-col text-[12px] text-ink">Destino
                            <DocSearch v-model="ruleForm.target_id" v-model:label="ruleForm.target_label" :url="targetUrls[ruleForm.target_type]" placeholder="Buscar destino activo" />
                        </label>
                        <label class="flex min-h-9 items-center gap-2 whitespace-nowrap text-[13px] text-ink">
                            <input v-model="ruleForm.active" type="checkbox" />
                            Regla activa
                        </label>
                        <div class="flex gap-2 lg:pb-0.5">
                            <button type="submit" class="s-btn s-btn-primary" :disabled="ruleForm.processing || !ruleForm.target_id || (!sourceIsDefault && !ruleForm.source_key) || (ruleForm.mass_assign && (!massChallenges.mapping || ruleForm.bulk_confirmation.toUpperCase() !== massChallenges.mapping))">Guardar regla</button>
                            <button type="button" class="s-btn s-btn-outline" @click="clearRule">Cancelar</button>
                        </div>
                    </div>
                    <div class="border-t border-line pt-3">
                        <label class="flex items-start gap-2 text-[13px] text-ink">
                            <input :checked="ruleForm.mass_assign" type="checkbox" :disabled="!sourceIsDefault" @change="toggleMassAssignment('mapping', $event)" />
                            Asignar esta regla a todos los terceros que tengan documentos pendientes y aún no tengan esta regla
                        </label>
                        <p v-if="ruleForm.mass_assign && massChallenges.mapping" class="mt-2 rounded border border-yellow-300 bg-yellow-100 p-3 text-[13px] text-yellow-950">
                            Acción masiva: se aplicará esta regla de mapeo a todos los terceros con documentos pendientes que no tengan configurado {{ sourceIsDefault ? 'un mapeo predeterminado' : 'este ítem' }}. Para continuar, escribe las letras <strong>{{ massChallenges.mapping }}</strong>.
                        </p>
                        <label v-if="ruleForm.mass_assign && massChallenges.mapping" class="mt-2 flex max-w-xs flex-col text-[12px] text-ink">Confirmación de acción masiva
                            <input v-model="ruleForm.bulk_confirmation" class="s-input uppercase" maxlength="6" autocomplete="off" />
                        </label>
                        <p v-if="challengeErrors.mapping" class="s-error mt-2">{{ challengeErrors.mapping }}</p>
                    </div>
                    <p v-for="error in Object.values(ruleForm.errors)" :key="error" class="s-error">{{ error }}</p>
                    <p class="text-[12px] text-muted">La regla específica del ítem tiene prioridad sobre la regla predeterminada. Las reglas de IA se crean inactivas.</p>
                </form>
            </section>
            <section class="rounded border border-line">
                <button type="button" class="flex w-full items-center justify-between p-3 text-left font-semibold text-ink" @click="paymentOpen = !paymentOpen; ruleOpen = false; syncSupplierForms()">
                    <span>Forma de pago por tercero</span><span>{{ paymentOpen ? '−' : '+' }}</span>
                </button>
                <form v-if="paymentOpen" class="grid grid-cols-1 gap-3 border-t border-line p-3 md:grid-cols-2" @submit.prevent="savePayment">
                    <p class="text-[12px] text-muted md:col-span-2">Tercero seleccionado: {{ supplierLabel }}. Se aplicará una sola forma de pago al total del documento.</p>
                    <label class="flex flex-col text-[12px] text-ink">Forma de pago habilitada para compras
                        <DocSearch v-model="paymentForm.payment_method_id" v-model:label="paymentForm.payment_method_label" url="/bandeja-dian/reglas/formas-pago" placeholder="Buscar forma de pago" />
                    </label>
                    <div class="flex items-end gap-2">
                        <button type="submit" class="s-btn s-btn-primary" :disabled="paymentForm.processing || !paymentForm.payment_method_id || (paymentForm.mass_assign && (!massChallenges.payment || paymentForm.bulk_confirmation.toUpperCase() !== massChallenges.payment))">Guardar forma de pago</button>
                        <button type="button" class="s-btn s-btn-outline" @click="clearPayment">Cancelar</button>
                    </div>
                    <div class="border-t border-line pt-3 md:col-span-2">
                        <label class="flex items-start gap-2 text-[13px] text-ink">
                            <input :checked="paymentForm.mass_assign" type="checkbox" @change="toggleMassAssignment('payment', $event)" />
                            Asignar esta forma de pago a todos los terceros que tengan documentos pendientes y aún no tengan una forma de pago válida
                        </label>
                        <p v-if="paymentForm.mass_assign && massChallenges.payment" class="mt-2 rounded border border-yellow-300 bg-yellow-100 p-3 text-[13px] text-yellow-950">
                            Acción masiva: se establecerá esta forma de pago a todos los terceros con documentos pendientes que no tienen una forma de pago válida. Para continuar, escribe las letras <strong>{{ massChallenges.payment }}</strong>.
                        </p>
                        <label v-if="paymentForm.mass_assign && massChallenges.payment" class="mt-2 flex max-w-xs flex-col text-[12px] text-ink">Confirmación de acción masiva
                            <input v-model="paymentForm.bulk_confirmation" class="s-input uppercase" maxlength="6" autocomplete="off" />
                        </label>
                        <p v-if="challengeErrors.payment" class="s-error mt-2">{{ challengeErrors.payment }}</p>
                    </div>
                    <p v-for="error in Object.values(paymentForm.errors)" :key="error" class="s-error md:col-span-2">{{ error }}</p>
                </form>
            </section>
    </section>

    <nav class="mt-4 flex gap-[4px] border-b border-line md:mx-[22px]" role="tablist" aria-label="Listas de reglas DIAN">
        <button id="mapping-tab" type="button" role="tab" aria-controls="mapping-panel" :aria-selected="activeList === 'mapping'"
            :tabindex="activeList === 'mapping' ? 0 : -1" class="px-[12px] pb-[10px] text-[13px]"
            :class="activeList === 'mapping' ? 'border-b-2 border-primary font-semibold text-primary' : 'text-ink'"
            @click="activeList = 'mapping'" @keydown="moveListTab">Reglas de mapeo</button>
        <button id="payments-tab" type="button" role="tab" aria-controls="payments-panel" :aria-selected="activeList === 'payments'"
            :tabindex="activeList === 'payments' ? 0 : -1" class="px-[12px] pb-[10px] text-[13px]"
            :class="activeList === 'payments' ? 'border-b-2 border-primary font-semibold text-primary' : 'text-ink'"
            @click="activeList = 'payments'" @keydown="moveListTab">Formas de pago por tercero</button>
    </nav>

    <section v-if="activeList === 'mapping'" id="mapping-panel" class="s-card mt-0 md:mx-[22px]" role="tabpanel" aria-labelledby="mapping-tab">
        <h2 class="border-b border-line px-4 py-3 text-[15px] font-semibold text-ink">Reglas de mapeo</h2>
        <form class="flex flex-wrap items-end gap-3 border-b border-line p-4" @submit.prevent="filter('mapping')">
            <label class="flex min-w-[220px] flex-1 flex-col text-[12px] text-ink">Buscar ítem o destino
                <input v-model="mappingFilter.item" class="s-input" placeholder="Código, descripción o destino" />
            </label>
            <label class="flex flex-col text-[12px] text-ink">Origen
                <select v-model="mappingFilter.origen" class="s-input" @change="filter('mapping')">
                    <option value="">Todos</option>
                    <option v-for="(label, key) in origins" :key="key" :value="key">{{ label }}</option>
                </select>
            </label>
            <label class="flex flex-col text-[12px] text-ink">Estado
                <select v-model="mappingFilter.estado" class="s-input" @change="filter('mapping')">
                    <option value="">Todos</option><option value="activa">Activas</option>
                    <option value="inactiva">Inactivas</option><option value="pendiente">Pendientes</option>
                </select>
            </label>
            <button type="submit" class="s-btn s-btn-outline">Filtrar reglas</button>
        </form>
        <div class="s-table-wrap">
            <table class="s-table dian-rule-list w-full">
                <thead><tr><th>Tercero</th><th>Regla</th><th>Destino</th><th>Origen</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="rule in rules.data" :key="rule.id">
                        <td>{{ rule.supplier_nit }} - {{ rule.supplier_name }}</td>
                        <td>{{ rule.scope_label }}</td>
                        <td>{{ rule.pending ? '' : `${rule.target_type} · ` }}{{ rule.target_label }}</td>
                        <td><span v-if="rule.origin" class="s-badge" :class="rule.origin === 'ia' ? 's-badge-warn' : 's-badge-ok'">{{ rule.origin === 'ia' ? 'IA' : 'Usuario' }}</span></td>
                        <td><span class="s-badge" :class="rule.pending ? 's-badge-warn' : rule.active ? 's-badge-ok' : 's-badge-warn'">{{ rule.pending ? 'Pendiente' : rule.active ? 'Activa' : 'Inactiva' }}</span></td>
                        <td class="whitespace-nowrap">
                            <template v-if="canManage">
                                <button v-if="rule.pending" type="button" class="mr-3 font-semibold text-primary hover:underline" @click="editRule(rule)">Crear regla</button>
                                <template v-else>
                                    <button type="button" class="mr-3 font-semibold text-primary hover:underline" @click="editRule(rule)">Editar</button>
                                    <button type="button" class="font-semibold text-danger hover:underline" @click="deleteRule(rule)">Eliminar regla</button>
                                </template>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!rules.data.length"><td colspan="6" class="py-6 text-center text-muted">No hay reglas con estos filtros.</td></tr>
                </tbody>
            </table>
        </div>
        <Pager v-if="rules.data.length" :paginator="rules" page-param="rules_page" per-page-param="rules_per_page" preserve-viewport />
    </section>

    <section v-if="activeList === 'payments'" id="payments-panel" class="s-card mt-0 md:mx-[22px]" role="tabpanel" aria-labelledby="payments-tab">
        <h2 class="border-b border-line px-4 py-3 text-[15px] font-semibold text-ink">Formas de pago por tercero</h2>
        <form class="flex flex-wrap items-end gap-3 border-b border-line p-4" @submit.prevent="filter('payments')">
            <label class="flex min-w-[220px] flex-1 flex-col text-[12px] text-ink">Buscar forma de pago
                <input v-model="paymentFilter.payment_q" class="s-input" placeholder="Nombre de la forma de pago" />
            </label>
            <label class="flex flex-col text-[12px] text-ink">Estado
                <select v-model="paymentFilter.payment_estado" class="s-input" @change="filter('payments')">
                    <option value="">Todos</option><option value="activa">Activas</option><option value="inactiva">Inactivas</option><option value="pendiente">Pendientes</option>
                </select>
            </label>
            <button type="submit" class="s-btn s-btn-outline">Filtrar formas de pago</button>
        </form>
        <div class="s-table-wrap">
            <table class="s-table dian-rule-list w-full">
                <thead><tr><th>Tercero</th><th>Regla</th><th>Destino</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="payment in payments.data" :key="payment.id">
                        <td>{{ payment.supplier_nit }} - {{ payment.supplier_name }}</td>
                        <td>Forma de pago del tercero</td>
                        <td>{{ payment.payment_method || 'Pendiente' }}</td>
                        <td><span class="s-badge" :class="payment.row_status === 'activa' ? 's-badge-ok' : 's-badge-warn'">{{ payment.row_status === 'activa' ? 'Activa' : payment.row_status === 'inactiva' ? 'Inactiva' : 'Pendiente' }}</span></td>
                        <td>
                            <template v-if="canManage">
                                <button type="button" class="mr-3 font-semibold text-primary hover:underline" @click="editPayment(payment)">{{ payment.row_type === 'pendiente' ? 'Configurar' : 'Editar' }}</button>
                                <button v-if="payment.row_type !== 'pendiente'" type="button" class="font-semibold text-danger hover:underline" @click="deletePayment(payment)">Eliminar forma de pago</button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!payments.data.length"><td colspan="5" class="py-6 text-center text-muted">No hay formas de pago con estos filtros.</td></tr>
                </tbody>
            </table>
        </div>
        <Pager v-if="payments.data.length" :paginator="payments" page-param="payments_page" per-page-param="payments_per_page" preserve-viewport />
    </section>
</template>
