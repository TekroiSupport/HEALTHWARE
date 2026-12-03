<script setup>
import { Link, router } from '@inertiajs/vue3';
import AdminFrame from './AdminFrame.vue';

const props = defineProps({ tab: String, tiles: Array, rows: Array, pages: Object, filters: Object, kinds: Array, people: Array });
function go(params) {
    router.get('/admin/audit', { ...props.filters, ...params }, { preserveState: true });
}
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Audit log">
        <div class="mt-4 flex flex-wrap gap-2 text-sm">
            <select class="rounded-lg border border-line bg-card px-2 py-1.5" :value="filters.kind" aria-label="Kind" @change="go({ kind: $event.target.value || undefined, page: undefined })">
                <option value="">Everything</option><option v-for="k in kinds" :key="k" :value="k">{{ k }}</option>
            </select>
            <select class="rounded-lg border border-line bg-card px-2 py-1.5" :value="filters.who ?? ''" aria-label="Who" @change="go({ who: $event.target.value || undefined, page: undefined })">
                <option value="">Everyone</option><option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
        </div>
        <p v-if="!rows.length" class="mt-4 text-muted">Nothing recorded yet.</p>
        <ul class="mt-3 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="a in rows" :key="a.id" class="px-4 py-2">
                <p><span class="text-muted">{{ a.when }}</span> · <span class="font-medium">{{ a.who }}</span> · {{ a.action }} · {{ a.kind }} · <span class="font-medium">{{ a.target }}</span></p>
                <p v-if="a.detail" class="break-words text-muted">{{ a.detail }}</p>
            </li>
        </ul>
        <div v-if="pages.last > 1" class="mt-3 flex items-center gap-3 text-sm">
            <Link v-if="pages.prev" :href="pages.prev" class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Newer</Link>
            <span class="text-muted">Page {{ pages.current }} of {{ pages.last }}</span>
            <Link v-if="pages.next" :href="pages.next" class="rounded-lg border border-line bg-card px-3 py-1.5">Older ›</Link>
        </div>
    </AdminFrame>
</template>
