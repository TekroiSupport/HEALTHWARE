<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import { money } from '../../money.js';

defineProps({
    orders: { type: Array, required: true },
    waiting: { type: Array, required: true },
    endUserPos: { type: Array, required: true },
    canRaise: { type: Boolean, required: true },
    portal: { type: Boolean, default: false },
});
const tab = ref('orders');
const tabClass = (t) => (tab.value === t ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted');
</script>

<template>
    <Head :title="portal ? 'Orders & end-user POs' : 'Dealer orders'" />
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-semibold">{{ portal ? 'Orders & end-user POs' : 'Dealer orders' }}</h1>
        <div v-if="canRaise" class="flex flex-wrap gap-2">
            <Link href="/dealer-orders/new" class="rounded-lg bg-brand px-3 py-2 text-sm font-semibold text-brand-ink">{{ portal ? '+ New order' : '+ Dealer order' }}</Link>
            <Link href="/end-user-pos/new" class="rounded-lg border border-line bg-card px-3 py-2 text-sm">+ End-user PO</Link>
        </div>
    </div>
    <div v-if="!portal" class="mt-3 flex flex-wrap gap-4 text-sm">
        <Link href="/secondary-sales" class="text-brand underline">Dealers' secondary sales</Link>
        <Link href="/service-requests" class="text-brand underline">Dealers' service requests</Link>
    </div>

    <section v-if="waiting.length" class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Waiting for you</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="o in waiting" :key="o.id" class="flex flex-wrap justify-between gap-2 px-4 py-3">
                <Link :href="`/dealer-orders/${o.id}`" class="font-medium text-brand underline">{{ o.ref }} · {{ o.dealer }}</Link>
                <span class="text-muted">{{ o.statusLabel }} · {{ money(o.total) }} · {{ o.by }}</span>
            </li>
        </ul>
    </section>

    <div class="mt-6 flex gap-4 border-b border-line" role="tablist">
        <button type="button" role="tab" class="-mb-px border-b-2 px-1 py-2" :class="tabClass('orders')" :aria-selected="tab === 'orders'" @click="tab = 'orders'">Dealer orders</button>
        <button type="button" role="tab" class="-mb-px border-b-2 px-1 py-2" :class="tabClass('pos')" :aria-selected="tab === 'pos'" @click="tab = 'pos'">End-user POs</button>
    </div>

    <section v-if="tab === 'orders'" class="mt-4 rounded-xl border border-line bg-card">
        <p v-if="!orders.length" class="p-4 text-muted">No dealer orders yet.</p>
        <ul v-else class="divide-y divide-line text-sm">
            <li v-for="o in orders" :key="o.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                <div class="min-w-0">
                    <Link :href="`/dealer-orders/${o.id}`" class="font-medium hover:text-brand">{{ o.ref }} · {{ o.dealer }}</Link>
                    <p class="text-muted">PO {{ o.poNumber }} · {{ o.by }} · {{ o.at }}</p>
                </div>
                <div class="text-right"><p class="font-medium">{{ money(o.total) }}</p><p class="text-muted">{{ o.orderNumber ? `Sales order ${o.orderNumber}` : o.statusLabel }}</p></div>
            </li>
        </ul>
    </section>
    <section v-else class="mt-4 rounded-xl border border-line bg-card">
        <p v-if="!endUserPos.length" class="p-4 text-muted">No end-user POs yet.</p>
        <ul v-else class="divide-y divide-line text-sm">
            <li v-for="p in endUserPos" :key="p.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                <div class="min-w-0">
                    <Link :href="`/end-user-pos/${p.id}`" class="font-medium hover:text-brand">{{ p.ref }} · {{ p.organisation }}</Link>
                    <p class="text-muted">{{ p.endUser }} · via {{ p.dealer }} · PO {{ p.poNumber }} · {{ p.poDate }}</p>
                </div>
                <div class="text-right"><p class="font-medium">{{ money(p.total) }}</p><p class="text-muted">{{ p.linked }}</p></div>
            </li>
        </ul>
    </section>
</template>
