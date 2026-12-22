<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import SuperadminsSection from '../../Components/Settings/SuperadminsSection.vue';

const props = defineProps({
    superadmins: { type: Array, required: true },
    initialPassword: { type: String, default: null },
    aiDef: { type: Object, required: true },
    aiValues: { type: Object, required: true },
    aiSecretsSet: { type: Array, required: true },
});

const open = ref(null);
const aiForm = useForm({ ...props.aiValues, action: 'save' });

function toggle(section) {
    open.value = open.value === section ? null : section;
}

function submitAi(action = 'save') {
    aiForm.action = action;
    aiForm.put('/configuracion/global/ia', { preserveScroll: true });
}
</script>

<template>
    <Head title="Configuración global" />
    <PageHeader title="Configuración global" back="/configuracion" />

    <div class="mt-[14px] max-w-[900px] border border-line bg-white text-[13px]">
        <button type="button" class="s-form-section" :aria-expanded="open === 'superadmins'" @click="toggle('superadmins')">
            <Icon :icon="open === 'superadmins' ? 'chevron-down' : 'chevron-right'" class="text-[10px]" /> Administrar superadmins
        </button>
        <div v-show="open === 'superadmins'">
            <SuperadminsSection :superadmins="superadmins" :initial-password="initialPassword" />
        </div>

        <button type="button" class="s-form-section" :aria-expanded="open === 'ia'" @click="toggle('ia')">
            <Icon :icon="open === 'ia' ? 'chevron-down' : 'chevron-right'" class="text-[10px]" /> Asistente de inteligencia artificial
        </button>
        <form v-show="open === 'ia'" class="p-[22px]" @submit.prevent="submitAi()">
            <p v-if="aiDef.notice" class="mb-5 rounded-[6px] border border-[#bae6fd] bg-primary-light px-[14px] py-[10px] text-ink">
                {{ aiDef.notice }} Estos parámetros se usan solo cuando la empresa no ha configurado los suyos.
            </p>
            <section v-for="section in aiDef.sections" :key="section.title" class="mb-5 rounded border border-line">
                <h3 class="border-b border-line px-4 py-3 font-semibold text-ink">{{ section.title }}</h3>
                <div class="grid grid-cols-1 gap-x-6 gap-y-4 p-4 md:grid-cols-2">
                    <div v-for="field in section.fields" :key="field.key" :class="{ 'col-span-2': field.type === 'toggle' || field.type === 'textarea' }">
                        <label v-if="field.type === 'toggle'" class="flex items-center gap-[10px]">
                            <span class="s-switch"><input v-model="aiForm[field.key]" type="checkbox" /><span /></span> {{ field.label }}
                        </label>
                        <template v-else>
                            <span class="s-label">{{ field.label }}</span>
                            <input v-model="aiForm[field.key]" :type="field.type === 'password' ? 'password' : field.type === 'number' ? 'number' : 'text'"
                                class="s-input w-full" :min="field.min" :max="field.max" :step="field.step"
                                :placeholder="field.type === 'password' && aiSecretsSet.includes(field.key) ? '•••••••• (guardado, deja vacío para no cambiar)' : ''" autocomplete="off" />
                            <p v-if="aiForm.errors[field.key]" class="s-error">{{ aiForm.errors[field.key] }}</p>
                            <p v-if="field.help" class="mt-[3px] text-[11px] text-muted">{{ field.help }}</p>
                        </template>
                    </div>
                </div>
            </section>
            <div class="flex justify-end gap-[10px]">
                <button v-if="aiDef.test" type="button" class="s-btn s-btn-outline" :disabled="aiForm.processing" @click="submitAi('test')">{{ aiDef.test }}</button>
                <button type="submit" class="s-btn s-btn-primary" :disabled="aiForm.processing">Guardar</button>
            </div>
        </form>
    </div>
</template>

<style scoped>
.s-form-section { display: flex; width: 100%; align-items: center; gap: 10px; border-top: 1px solid #e6e9ec; background: #f5f6f7; padding: 7px 14px; font-size: 13px; color: #36393d; }
.s-form-section:first-child { border-top: 0; }
</style>
