<script setup>
import { Link, router } from '@inertiajs/vue3';
import { reactive, ref, watch } from 'vue';
import { money } from '../../money.js';
import AdminFrame from './AdminFrame.vue';

const props = defineProps({ tab: String, tiles: Array, items: Array, pages: Object, counts: Object, filters: Object, principals: Array, options: Object });
const q = ref(props.filters.q);
const rows = reactive({});
watch(() => props.items, (items) => {
    for (const i of items) rows[i.code] = { gst_rate: i.gst ?? '', product: i.product ?? '' };
}, { immediate: true });
function go(params) {
    router.get('/admin/catalog', { ...props.filters, q: q.value || undefined, ...params }, { preserveState: true, preserveScroll: true });
}
function save(i) {
    const r = rows[i.code];
    router.put(`/admin/catalog/${encodeURIComponent(i.code)}`, { gst_rate: r.gst_rate === '' ? null : r.gst_rate, product: r.product || null }, { preserveScroll: true });
}
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Product catalog">
        <p class="mt-4 text-sm text-muted">Items as copied from SAP every 15 minutes. MRP and MSP are SAP's (its MRP and MSP price lists) and change there; the GST rate and product category are the CRM's. Changes apply to new quotation versions.</p>
        <div class="mt-3 flex flex-wrap gap-2 text-sm">
            <form class="flex min-w-0 flex-1 gap-2" @submit.prevent="go({ page: undefined })"><input v-model="q" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-1.5" placeholder="Code, name or part number" aria-label="Search items" /></form>
            <select class="rounded-lg border border-line bg-card px-2 py-1.5" :value="filters.principal" aria-label="Principal" @change="go({ principal: $event.target.value || undefined, page: undefined })">
                <option value="">All principals</option><option v-for="p in principals" :key="p.code" :value="p.code">{{ p.name }}</option>
            </select>
        </div>
        <div class="mt-2 flex flex-wrap gap-2 text-sm">
            <button v-for="[k, label, n] in [['no_msp', 'No MSP in SAP', counts.noMsp], ['no_gst', 'No GST rate', counts.noGst], ['no_product', 'No product category', counts.noProduct]]" :key="k" type="button"
                class="rounded-full border px-3 py-1" :class="filters.only === k ? 'border-brand bg-brand text-brand-ink' : n ? 'border-warn text-warn' : 'border-line'" @click="go({ only: filters.only === k ? undefined : k, page: undefined })">{{ label }} · {{ n }}</button>
        </div>
        <p class="mt-3 text-sm text-muted">{{ pages.total }} {{ pages.total === 1 ? 'item' : 'items' }}</p>
        <ul class="mt-2 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="i in items" :key="i.code" class="flex flex-wrap items-center gap-2 px-4 py-2">
                <div class="min-w-0 flex-1">
                    <p><span class="font-medium">{{ i.name }}</span> <span class="text-muted">· {{ i.code }}<template v-if="i.partNumber"> · {{ i.partNumber }}</template> · {{ i.principal ?? '—' }}</span></p>
                    <p class="text-muted">MRP {{ money(i.mrp) }} · <span :class="i.msp === null ? 'text-warn' : ''">MSP {{ i.msp === null ? 'not in SAP' : money(i.msp) }}</span><template v-if="i.gap !== null"> · {{ i.gap }}% below MRP</template></p>
                </div>
                <select v-model="rows[i.code].gst_rate" class="rounded-lg border border-line bg-card px-2 py-1" :aria-label="`GST rate of ${i.code}`"><option value="">GST?</option><option v-for="g in options.gst" :key="g" :value="g">{{ g }}%</option></select>
                <select v-model="rows[i.code].product" class="max-w-48 rounded-lg border border-line bg-card px-2 py-1" :aria-label="`Product category of ${i.code}`"><option value="">Product?</option><option v-for="p in options.products" :key="p.code" :value="p.code">{{ p.label }}</option></select>
                <button type="button" class="rounded-lg border border-line px-2 py-1" @click="save(i)">Save</button>
            </li>
        </ul>
        <div v-if="pages.last > 1" class="mt-3 flex items-center gap-3 text-sm">
            <Link v-if="pages.prev" :href="pages.prev" class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Previous</Link>
            <span class="text-muted">Page {{ pages.current }} of {{ pages.last }}</span>
            <Link v-if="pages.next" :href="pages.next" class="rounded-lg border border-line bg-card px-3 py-1.5">Next ›</Link>
        </div>
    </AdminFrame>
</template>
