<script setup>
import { onMounted, onUnmounted, reactive, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import DianRuleSelect from './DianRuleSelect.vue';
import Pager from '../../Components/Pager.vue';
import { confirmDialog } from '../../composables/dialog';

const props = defineProps({
    products: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    canManage: { type: Boolean, default: false },
    canCreate: { type: Boolean, default: false },
    direction: { type: String, default: 'compras' },
});
const filters = reactive({ product_q: '', product_estado: '', ...props.filters });
const selected = ref(null);
const awaitingCreation = ref(false);
const form = useForm({ line_id: null, product_id: null, product_label: '' });

function filter() {
    router.get('/bandeja-dian/reglas', { direccion: props.direction, lista: 'productos', product_q: filters.product_q, product_estado: filters.product_estado, products_per_page: props.products.per_page },
        { only: ['salesProducts', 'productFilters'], preserveState: true, preserveScroll: true, replace: true });
}
function edit(row, suggested = false) {
    if (!row.line_id) return;
    selected.value = row.id;
    form.clearErrors();
    form.line_id = row.line_id;
    form.product_id = suggested ? row.suggestion?.id : row.product_id;
    form.product_label = suggested ? row.suggestion?.label : row.product_label;
}
function save() {
    form.post('/bandeja-dian/reglas/productos-venta', {
        preserveScroll: true,
        onSuccess: () => { selected.value = null; form.reset(); },
    });
}
async function remove(row) {
    if (await confirmDialog('¿Eliminar este mapeo general de producto?')) {
        router.delete(`/bandeja-dian/reglas/productos-venta/${row.mapping_id}`, { preserveScroll: true });
    }
}
function refreshAfterCreation() {
    if (!awaitingCreation.value) return;
    awaitingCreation.value = false;
    router.reload({ only: ['salesProducts'], preserveScroll: true });
}
onMounted(() => window.addEventListener('focus', refreshAfterCreation));
onUnmounted(() => window.removeEventListener('focus', refreshAfterCreation));
</script>

<template>
    <section class="s-card mt-0 md:mx-[22px]">
        <h2 class="border-b border-line px-4 py-3 text-[15px] font-semibold text-ink">Mapeo de productos de ventas</h2>
        <p class="px-4 pt-3 text-[12px] text-muted">El mapeo es general y no depende del cliente. Las sugerencias requieren confirmación.</p>
        <form class="flex flex-wrap items-end gap-3 border-b border-line p-4" @submit.prevent="filter">
            <label class="flex min-w-[220px] flex-1 flex-col text-[12px] text-ink">Buscar producto de origen
                <input v-model="filters.product_q" class="s-input" placeholder="Código o descripción" />
            </label>
            <label class="flex flex-col text-[12px] text-ink">Estado
                <select v-model="filters.product_estado" class="s-input" @change="filter">
                    <option value="">Todos</option><option value="activa">Activas</option><option value="inactiva">Inactivas</option>
                    <option value="pendiente">Pendientes</option><option value="origen_inexistente">Origen inexistente</option>
                    <option value="destino_inexistente">Destino inexistente</option>
                </select>
            </label>
            <button type="submit" class="s-btn s-btn-outline">Filtrar</button>
        </form>
        <div class="s-table-wrap">
            <table class="s-table w-full">
                <thead><tr><th>Código de origen</th><th>Descripción</th><th>Producto local</th><th>Estado</th><th>Documentos / líneas</th><th>Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="row in products.data" :key="row.source_key">
                        <td>{{ row.source_code || '—' }}</td>
                        <td>{{ row.description }}</td>
                        <td>
                            <template v-if="selected === row.id">
                                <DianRuleSelect v-model="form.product_id" v-model:label="form.product_label" url="/api/buscar/productos" placeholder="Seleccionar producto activo" />
                                <p v-for="error in Object.values(form.errors)" :key="error" class="s-error">{{ error }}</p>
                            </template>
                            <template v-else-if="row.product_id">{{ row.product_label }}<span v-if="!row.product_active" class="s-badge s-badge-warn ml-2">Inactivo</span></template>
                            <template v-else-if="row.suggestion">Sugerido: {{ row.suggestion.label }}</template>
                            <template v-else-if="row.ambiguous">Varias coincidencias; selecciona un producto.</template>
                            <span v-else class="text-muted">Sin mapear</span>
                        </td>
                        <td>
                            <span class="s-badge" :class="row.source_missing || row.target_missing || !row.mapping_id ? 's-badge-warn' : row.active ? 's-badge-ok' : 's-badge-warn'">
                                {{ row.source_missing ? 'Origen inexistente' : row.target_missing ? 'Destino inexistente' : !row.mapping_id ? 'Pendiente' : row.active ? 'Activa' : 'Inactiva' }}
                            </span>
                            <p v-if="row.validation_message" class="mt-1 text-[11px] text-danger">{{ row.validation_message }}</p>
                        </td>
                        <td>{{ row.occurrences }}</td>
                        <td>
                            <template v-if="canManage">
                                <template v-if="selected === row.id">
                                    <button type="button" class="mr-3 font-semibold text-primary" :disabled="form.processing || !form.product_id" @click="save">Guardar</button>
                                    <button type="button" class="mr-3 text-muted" @click="selected = null">Cancelar</button>
                                </template>
                                <template v-else>
                                    <button v-if="row.line_id" type="button" class="mr-3 font-semibold text-primary" @click="edit(row)">{{ row.mapping_id ? 'Cambiar' : 'Elegir' }}</button>
                                    <button v-if="!row.mapping_id && row.suggestion" type="button" class="mr-3 font-semibold text-primary" @click="edit(row, true)">Usar sugerencia</button>
                                    <button v-if="row.mapping_id" type="button" class="mr-3 font-semibold text-danger" @click="remove(row)">Eliminar</button>
                                    <a v-if="canCreate && !row.mapping_id" :href="`/productos/crear?dian_venta_item=${row.id}`" target="_blank" rel="noopener noreferrer" class="font-semibold text-primary" @click="awaitingCreation = true">Crear producto</a>
                                </template>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!products.data.length"><td colspan="6" class="py-6 text-center text-muted">No hay productos de ventas importadas con estos filtros.</td></tr>
                </tbody>
            </table>
        </div>
        <Pager v-if="products.data.length" :paginator="products" page-param="products_page" per-page-param="products_per_page" preserve-viewport />
    </section>
</template>
