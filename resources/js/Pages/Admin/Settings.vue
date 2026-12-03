<script setup>
import { router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import AdminFrame from './AdminFrame.vue';

const props = defineProps({ tab: String, tiles: Array, settings: Array });
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const values = reactive({});
const saving = ref(null);
watch(() => props.settings, (ss) => {
    for (const s of ss) values[s.key] = s.value ?? '';
}, { immediate: true });
function save(s) {
    saving.value = s.key;
    router.put(`/admin/settings/${s.key}`, { value: values[s.key] }, { preserveScroll: true });
}
function reset(s) {
    saving.value = s.key;
    router.put(`/admin/settings/${s.key}`, { reset: true }, { preserveScroll: true });
}
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Settings">
        <p class="mt-4 text-sm text-muted">Business settings, applied at once (the queue worker picks them up when it restarts). Connections to SAP, warehouses and price lists stay with IT in the server's settings.</p>
        <ul class="mt-3 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="s in settings" :key="s.key" class="flex flex-wrap items-center gap-3 px-4 py-3">
                <div class="min-w-0 flex-1">
                    <p class="font-medium">{{ s.label }}</p>
                    <p class="text-muted">{{ s.note }} · default {{ s.default ?? 'none' }}<span v-if="s.changed" class="text-brand"> · changed</span></p>
                    <p v-if="errors.value && saving === s.key" class="text-bad" role="alert">{{ errors.value }}</p>
                </div>
                <input v-model="values[s.key]" :inputmode="s.type === 'int_list' ? 'text' : 'decimal'" class="w-36 rounded-lg border border-line bg-card px-2 py-1.5" :aria-label="s.label" />
                <button type="button" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" @click="save(s)">Save</button>
                <button v-if="s.changed" type="button" class="text-xs text-muted underline" @click="reset(s)">Default</button>
            </li>
        </ul>
    </AdminFrame>
</template>
