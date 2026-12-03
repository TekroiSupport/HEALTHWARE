<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { money } from '../../money.js';

defineProps({
    orders: { type: Array, required: true },
    isFinance: { type: Boolean, required: true },
    customerRequests: { type: Array, default: () => [] },
});
</script>

<template>
    <Head title="Orders" />
    <h1 class="text-2xl font-semibold">Orders</h1>
    <p class="mt-1 text-muted">Customer POs and their sales orders. A PO is recorded on its opportunity.</p>

    <section v-if="isFinance" class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Waiting for Finance</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="c in customerRequests" :key="`c${c.id}`" class="flex flex-wrap justify-between gap-2 px-4 py-3">
                <span>New customer: <Link v-if="c.order" :href="`/orders/${c.order}`" class="font-medium text-brand underline">{{ c.account }}</Link><span v-else class="font-medium">{{ c.account }}</span></span>
                <span class="text-muted">{{ c.by }} · {{ c.at }}</span>
            </li>
            <li v-for="o in orders.filter((x) => x.status === 'CREDIT_HOLD')" :key="`o${o.id}`" class="flex flex-wrap justify-between gap-2 px-4 py-3">
                <span>Credit hold: <Link :href="`/orders/${o.id}`" class="font-medium text-brand underline">{{ o.account }} · PO {{ o.poNumber }}</Link></span>
                <span class="text-muted">{{ money(o.poValue) }}</span>
            </li>
            <li v-if="!customerRequests.length && !orders.some((x) => x.status === 'CREDIT_HOLD')" class="px-4 py-3 text-muted">Nothing is waiting.</li>
        </ul>
    </section>

    <section class="mt-6 rounded-xl border border-line bg-card">
        <p v-if="!orders.length" class="p-4 text-muted">No customer POs yet.</p>
        <ul v-else class="divide-y divide-line text-sm">
            <li v-for="o in orders" :key="o.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                <div class="min-w-0">
                    <Link :href="`/orders/${o.id}`" class="font-medium hover:text-brand">{{ o.account }} · PO {{ o.poNumber }}</Link>
                    <p class="text-muted">{{ o.opportunity.title }} · {{ o.by }} · {{ o.at }}</p>
                </div>
                <div class="text-right">
                    <p class="font-medium">{{ money(o.poValue) }}</p>
                    <p class="text-muted">{{ o.orderNumber ? `Sales order ${o.orderNumber}` : o.statusLabel }}</p>
                </div>
            </li>
        </ul>
    </section>
</template>
