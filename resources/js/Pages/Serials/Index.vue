<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    q: { type: String, default: '' },
    chains: { type: Array, required: true },
    sapError: { type: String, default: null },
});
const query = ref(props.q);
const search = () => router.get('/serials', { q: query.value }, { preserveState: true, replace: true });
const price = (v) => (v === null || v === undefined ? '—' : money(v));
</script>

<template>
    <Head title="Serial traceability" />
    <h1 class="text-2xl font-semibold">Serial traceability</h1>
    <p class="mt-1 text-muted">Search by dealer, end user, dealer PO, end-user PO, order, item or part number, serial or installation report.</p>
    <form class="mt-4 flex max-w-2xl gap-2" role="search" @submit.prevent="search">
        <label for="q" class="sr-only">Search</label>
        <input id="q" v-model="query" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2" placeholder="e.g. 1101197602, NEM/HW/77, DO-00012, IR-00004" />
        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Search</button>
    </form>
    <p v-if="sapError" class="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm" role="alert">{{ sapError }}</p>
    <p v-if="q && !chains.length" class="mt-6 text-muted">Nothing matches “{{ q }}”.</p>
    <p v-if="!q" class="mt-6 text-muted">Type at least two characters.</p>

    <section v-for="(c, i) in chains" :key="i" class="mt-6 max-w-5xl rounded-xl border border-line bg-card">
        <div class="border-b border-line px-4 py-3">
            <Link v-if="c.link" :href="c.link" class="font-semibold hover:text-brand">{{ c.title }}</Link>
            <h2 v-else class="font-semibold">{{ c.title }}</h2>
        </div>
        <ol v-if="c.kind !== 'sap'" class="flex flex-wrap gap-x-2 gap-y-1 px-4 py-3 text-sm" aria-label="Chain">
            <li v-if="c.opportunity || c.kind === 'direct'"><span class="text-muted">Opportunity</span> <Link v-if="c.opportunity" :href="`/opportunities/${c.opportunity.id}`" class="text-brand underline">{{ c.opportunity.title }}</Link><span v-else>—</span></li>
            <li v-if="c.quotation || c.opportunity">→ <span class="text-muted">Quotation</span> <Link v-if="c.quotation" :href="`/quotations/${c.quotation.id}`" class="text-brand underline">{{ c.quotation.label }}</Link><span v-else>—</span></li>
            <li v-if="c.kind === 'dealer'">→ <span class="text-muted">Dealer PO</span> {{ c.dealerPo }}</li>
            <li v-if="c.kind === 'dealer'">→ <span class="text-muted">End-user PO</span>{{ ' ' }}
                <template v-if="c.endUserPos.length"><template v-for="(p, j) in c.endUserPos" :key="p.id">{{ j ? ', ' : '' }}<Link :href="`/end-user-pos/${p.id}`" class="text-brand underline">{{ p.poNumber }}</Link> ({{ p.organisation }})</template></template>
                <span v-else>—</span></li>
            <li>→ <span class="text-muted">Order</span> {{ c.order.number ? `Sales order ${c.order.number}` : c.order.status }}</li>
        </ol>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[40rem] text-left text-sm">
                <thead class="border-y border-line text-xs text-muted">
                    <tr><th class="px-4 py-2 font-medium">Serial</th><th class="px-4 py-2 font-medium">Item</th><th class="px-4 py-2 font-medium">Delivery</th><th class="px-4 py-2 font-medium">End user</th>
                        <th class="px-4 py-2 text-right font-medium">Dealer price</th><th class="px-4 py-2 text-right font-medium">End-user price</th><th class="px-4 py-2 font-medium">Installation</th></tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="u in c.units" :key="u.card">
                        <td class="px-4 py-2 font-medium">{{ u.serial || '—' }}<span v-if="u.placeholder" class="block text-xs font-normal text-bad">Placeholder</span></td>
                        <td class="px-4 py-2">{{ u.name }} <span class="text-muted">· {{ u.item }}</span></td>
                        <td class="px-4 py-2 whitespace-nowrap">{{ u.deliveryNo }} · {{ u.deliveredOn }}</td>
                        <td class="px-4 py-2">{{ u.endUser ?? (c.kind === 'dealer' ? 'With the dealer' : '—') }}</td>
                        <td class="px-4 py-2 text-right">{{ price(u.dealerPrice) }}</td>
                        <td class="px-4 py-2 text-right">{{ price(u.endUserPrice) }}</td>
                        <td class="px-4 py-2"><a v-if="u.installation" :href="`/installations/${u.installation.id}/report`" class="text-brand underline">{{ u.installation.ref }}</a><span v-if="u.installation"> · {{ u.installation.on }}</span><span v-else-if="u.installed">In SAP</span><span v-else class="text-muted">Not installed</span></td>
                    </tr>
                    <tr v-if="!c.units.length"><td colspan="7" class="px-4 py-3 text-muted">{{ c.order.number ? 'Nothing delivered with a serial yet.' : 'No sales order in SAP yet.' }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
