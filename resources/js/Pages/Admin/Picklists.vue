<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import AdminFrame from './AdminFrame.vue';

const props = defineProps({ tab: String, tiles: Array, lists: Array, list: Object, items: Array });
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const label = ref('');
const rows = reactive({});
watch(() => props.items, (items) => {
    for (const i of items) rows[i.id] = { label: i.label, sort: i.sort };
}, { immediate: true });
function add() {
    router.post('/admin/picklists', { list: props.list.value, label: label.value }, { preserveScroll: true, onSuccess: () => (label.value = '') });
}
function save(i, active = i.active) {
    router.put(`/admin/picklists/${i.id}`, { label: rows[i.id].label, sort: rows[i.id].sort, active }, { preserveScroll: true });
}
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Picklists">
        <div class="mt-4 grid gap-4 md:grid-cols-[16rem_minmax(0,1fr)]">
            <nav class="max-h-[70vh] overflow-y-auto rounded-xl border border-line bg-card p-2 text-sm" aria-label="Lists">
                <Link v-for="l in lists" :key="l.value" :href="`/admin/picklists?list=${l.value}`" preserve-scroll class="flex justify-between gap-2 rounded-md px-2 py-1.5" :class="l.value === list.value ? 'bg-chip font-semibold text-brand' : 'hover:bg-bg'">
                    <span>{{ l.title }}</span><span class="text-muted">{{ l.count }}</span>
                </Link>
            </nav>
            <section class="min-w-0 rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">{{ list.title }}</h2>
                <p class="text-muted">{{ list.fixed ? 'A fixed list: the CRM’s rules use these values. Rename them; nothing is added or retired.' : 'Retired values stay on the records that use them but are no longer offered. Choosing “Other” makes Remarks mandatory.' }}</p>
                <p v-for="k in ['label', 'active']" v-show="errors[k]" :key="k" class="mt-2 text-bad" role="alert">{{ errors[k] }}</p>
                <ul class="mt-3 divide-y divide-line">
                    <li v-for="i in items" :key="i.id" class="flex flex-wrap items-center gap-2 py-2" :class="i.active ? '' : 'opacity-60'">
                        <input v-model="rows[i.id].label" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-2 py-1" maxlength="100" :aria-label="`Label of ${i.code}`" />
                        <input v-model="rows[i.id].sort" type="number" min="0" class="w-20 rounded-lg border border-line bg-card px-2 py-1" :aria-label="`Order of ${i.label}`" />
                        <span class="w-36 truncate text-xs text-muted" :title="i.code">{{ i.code }}</span>
                        <button type="button" class="rounded-lg border border-line px-2 py-1" @click="save(i)">Save</button>
                        <button v-if="i.active && !i.locked" type="button" class="rounded-lg border border-line px-2 py-1 text-muted" @click="save(i, false)">Retire</button>
                        <button v-else-if="!i.active" type="button" class="rounded-lg border border-brand px-2 py-1 text-brand" @click="save(i, true)">Restore</button>
                        <span v-else class="text-xs text-muted" title="Used by the CRM's own rules">in use by the CRM</span>
                    </li>
                </ul>
                <form v-if="!list.fixed" class="mt-3 flex gap-2" @submit.prevent="add">
                    <input v-model="label" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2" placeholder="New value" maxlength="100" aria-label="New value" />
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Add</button>
                </form>
            </section>
        </div>
    </AdminFrame>
</template>
