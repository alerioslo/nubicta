<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    modelValue: { type: [String, Number], default: null },
    label: { type: String, default: '' },
    url: { type: String, required: true },
    placeholder: { type: String, default: 'Seleccionar' },
});
const emit = defineEmits(['update:modelValue', 'update:label', 'pick']);
const root = ref(null);
const searchInput = ref(null);
const open = ref(false);
const query = ref('');
const items = ref([]);
const error = ref('');
const loading = ref(false);
const activeIndex = ref(-1);
const selectedLabel = computed(() => props.label || items.value.find((item) => String(item.id) === String(props.modelValue))?.label || '');
const selectedItem = computed(() => items.value.find((item) => String(item.id) === String(props.modelValue)) ?? null);
const visibleItems = computed(() => {
    if (props.modelValue === null || props.modelValue === '' || selectedItem.value) return items.value;
    return [{ id: props.modelValue, label: selectedLabel.value || String(props.modelValue) }, ...items.value];
});
let timer;
let request;
let generation = 0;

async function load() {
    const current = ++generation;
    request?.abort();
    request = new AbortController();
    loading.value = true;
    error.value = '';
    try {
        const separator = props.url.includes('?') ? '&' : '?';
        const response = await fetch(`${props.url}${separator}q=${encodeURIComponent(query.value)}&limite=50`, {
            headers: { Accept: 'application/json' },
            signal: request.signal,
        });
        if (!response.ok) throw new Error('No se pudieron cargar las opciones.');
        const result = await response.json();
        if (!Array.isArray(result)) throw new Error('La respuesta de opciones no es válida.');
        if (current === generation) {
            items.value = result;
            const selectedIndex = visibleItems.value.findIndex((item) => String(item.id) === String(props.modelValue));
            activeIndex.value = selectedIndex >= 0 ? selectedIndex + 1 : 0;
        }
    } catch (exception) {
        if (exception.name !== 'AbortError' && current === generation) {
            items.value = [];
            error.value = exception.message;
        }
    } finally {
        if (current === generation) loading.value = false;
    }
}

function openSearch() {
    open.value = true;
    query.value = '';
    load();
    requestAnimationFrame(() => searchInput.value?.focus());
}

function closeSearch() {
    open.value = false;
    query.value = '';
    activeIndex.value = -1;
    clearTimeout(timer);
    generation++;
    request?.abort();
    loading.value = false;
}

function choose(item) {
    emit('update:modelValue', item?.id ?? null);
    emit('update:label', item?.label ?? '');
    emit('pick', item);
    closeSearch();
}

function moveActive(event) {
    if (event.key === 'Escape') {
        event.preventDefault();
        closeSearch();
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const length = visibleItems.value.length;
        if (length) activeIndex.value = (activeIndex.value + (event.key === 'ArrowDown' ? 1 : -1) + length) % length;
    } else if (event.key === 'Enter' && visibleItems.value[activeIndex.value]) {
        event.preventDefault();
        choose(visibleItems.value[activeIndex.value]);
    } else if (event.key === 'Tab') {
        closeSearch();
    }
}

function onOutsideClick(event) {
    if (open.value && !root.value?.contains(event.target)) closeSearch();
}

watch(query, () => {
    if (!open.value) return;
    clearTimeout(timer);
    generation++;
    request?.abort();
    items.value = [];
    activeIndex.value = -1;
    loading.value = true;
    error.value = '';
    timer = setTimeout(load, 250);
});

watch(() => props.url, () => {
    items.value = [];
    if (open.value) load();
});

onMounted(() => document.addEventListener('mousedown', onOutsideClick));
onBeforeUnmount(() => {
    document.removeEventListener('mousedown', onOutsideClick);
    clearTimeout(timer);
    generation++;
    request?.abort();
});
</script>

<template>
    <div ref="root" class="dian-rule-select">
        <div v-if="open" class="dian-rule-select__field">
            <input
                ref="searchInput"
                v-model="query"
                type="search"
                class="s-input dian-rule-select__input"
                :placeholder="`Buscar: ${placeholder}`"
                :aria-label="`Buscar: ${placeholder}`"
                role="combobox"
                aria-autocomplete="list"
                aria-haspopup="listbox"
                :aria-expanded="open"
                @keydown="moveActive"
            />
            <span class="dian-rule-select__arrow dian-rule-select__arrow--open" aria-hidden="true"></span>
        </div>
        <div v-else class="dian-rule-select__closed">
            <button
                type="button"
                class="s-input dian-rule-select__trigger"
                :aria-label="placeholder"
                aria-haspopup="listbox"
                :aria-expanded="open"
                @click="openSearch"
            >
                <span :class="{ 'dian-rule-select__placeholder': !selectedLabel }">{{ selectedLabel || placeholder }}</span>
                <span class="dian-rule-select__arrow" aria-hidden="true"></span>
            </button>
            <button
                v-if="modelValue !== null && modelValue !== ''"
                type="button"
                class="dian-rule-select__clear"
                aria-label="Limpiar selección"
                title="Limpiar selección"
                @click="choose(null)"
            >
                X
            </button>
        </div>

        <div v-if="open" class="dian-rule-select__menu" role="listbox" :aria-label="placeholder">
            <button
                type="button"
                role="option"
                class="dian-rule-select__option"
                :class="{ 'dian-rule-select__option--active': activeIndex === 0, 'dian-rule-select__option--selected': modelValue === null || modelValue === '' }"
                :aria-selected="modelValue === null || modelValue === ''"
                @mouseenter="activeIndex = 0"
                @mousedown.prevent
                @click="choose(null)"
            >
                Todos
            </button>
            <button
                v-for="(item, index) in visibleItems"
                :key="String(item.id)"
                type="button"
                role="option"
                class="dian-rule-select__option"
                :class="{ 'dian-rule-select__option--active': activeIndex === index + 1, 'dian-rule-select__option--selected': String(item.id) === String(modelValue) }"
                :aria-selected="String(item.id) === String(modelValue)"
                @mouseenter="activeIndex = index + 1"
                @mousedown.prevent
                @click="choose(item)"
            >
                {{ item.label }}
            </button>
            <p v-if="loading" class="dian-rule-select__message">Buscando opciones…</p>
            <p v-else-if="error" class="dian-rule-select__message dian-rule-select__error">{{ error }}</p>
            <p v-else-if="!visibleItems.length" class="dian-rule-select__message">Sin resultados.</p>
        </div>
    </div>
</template>

<style scoped>
.dian-rule-select {
    position: relative;
    width: 100%;
}

.dian-rule-select__trigger,
.dian-rule-select__field {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    text-align: left;
}

.dian-rule-select__closed {
    display: flex;
    align-items: center;
    gap: 4px;
}

.dian-rule-select__trigger {
    flex: 1;
    min-width: 0;
    cursor: pointer;
}

.dian-rule-select__clear {
    display: grid;
    width: 34px;
    height: 34px;
    flex: none;
    place-items: center;
    border: 1px solid #ced4da;
    border-radius: 6px;
    color: var(--color-ink-soft);
    font-size: 13px;
    font-weight: 700;
}

.dian-rule-select__clear:hover {
    border-color: var(--color-danger);
    color: var(--color-danger);
}

.dian-rule-select__trigger:focus,
.dian-rule-select__input:focus {
    outline: none;
    border-color: var(--color-primary);
    box-shadow: 0 0 0 2px rgb(0 157 255 / 15%);
}

.dian-rule-select__input {
    min-width: 0;
}

.dian-rule-select__placeholder {
    color: var(--color-placeholder);
}

.dian-rule-select__arrow {
    width: 0;
    height: 0;
    flex: none;
    border-top: 5px solid currentColor;
    border-right: 4px solid transparent;
    border-left: 4px solid transparent;
}

.dian-rule-select__arrow--open {
    position: absolute;
    right: 12px;
    pointer-events: none;
    transform: rotate(180deg);
}

.dian-rule-select__menu {
    position: absolute;
    z-index: 40;
    top: calc(100% + 2px);
    left: 0;
    width: 100%;
    max-height: 260px;
    overflow-y: auto;
    border: 1px solid #ced4da;
    border-radius: 6px;
    background: white;
    box-shadow: 0 4px 10px rgb(0 0 0 / 14%);
}

.dian-rule-select__option {
    display: block;
    width: 100%;
    padding: 8px 10px;
    color: var(--color-ink-soft);
    text-align: left;
}

.dian-rule-select__option:hover,
.dian-rule-select__option--active {
    background: var(--color-primary-light);
}

.dian-rule-select__option--selected {
    font-weight: 600;
}

.dian-rule-select__message {
    padding: 8px 10px;
    color: var(--color-ink-soft);
    font-size: 12px;
}

.dian-rule-select__error {
    color: var(--color-danger);
}
</style>
