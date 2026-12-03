<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { money } from '../../money.js';

defineProps({
    dealer: { type: Object, required: true },
    counts: { type: Array, required: true },
    recent: { type: Array, required: true },
    endUserPos: { type: Number, required: true },
    account: { type: Object, default: null },
    priceList: { type: String, default: null },
    sapError: { type: String, default: null },
});
</script>

<template>
    <Head title="Dealer home" />
    <h1 class="text-2xl font-semibold">{{ dealer.name }}</h1>
    <p class="mt-1 text-muted">{{ dealer.city }}<span v-if="dealer.city"> · </span>Dealer of Healthware</p>

    <div class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div v-for="c in counts" :key="c.label" class="rounded-xl border border-line bg-card p-4">
            <p class="text-2xl font-semibold">{{ c.value }}</p>
            <p class="text-sm text-muted">{{ c.label }}</p>
        </div>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-[1fr_22rem]">
        <section class="min-w-0 rounded-xl border border-line bg-card">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <h2 class="font-semibold">Recent orders</h2>
                <Link href="/dealer/orders" class="text-sm text-brand underline">All orders ›</Link>
            </div>
            <p v-if="!recent.length" class="p-4 text-muted">No orders yet.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="o in recent" :key="o.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                    <div class="min-w-0">
                        <Link :href="`/dealer-orders/${o.id}`" class="font-medium hover:text-brand">{{ o.ref }} · PO {{ o.poNumber }}</Link>
                        <p class="text-muted">{{ o.at }}</p>
                    </div>
                    <div class="ml-auto text-right"><p class="font-medium">{{ money(o.total) }}</p><p class="text-muted">{{ o.orderNumber ? `Sales order ${o.orderNumber}` : o.status }}</p></div>
                </li>
            </ul>
        </section>

        <aside class="min-w-0 space-y-4">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">Quick actions</h2>
                <div class="mt-3 flex flex-col gap-2">
                    <Link href="/dealer-orders/new" class="rounded-lg bg-brand px-3 py-2 text-center font-semibold text-brand-ink">New order</Link>
                    <Link href="/end-user-pos/new" class="rounded-lg border border-line px-3 py-2 text-center">Record an end-user PO</Link>
                    <Link href="/dealer/prices" class="rounded-lg border border-line px-3 py-2 text-center">Price list</Link>
                </div>
                <p class="mt-3 text-muted">{{ endUserPos }} end-user PO{{ endUserPos === 1 ? '' : 's' }} recorded.</p>
            </section>

            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">Your account with Healthware</h2>
                <p v-if="sapError" class="mt-2 rounded-lg bg-warn-soft px-3 py-2" role="alert">{{ sapError }}</p>
                <template v-else-if="account">
                    <p class="mt-2">{{ money(account.ageing.total) }} outstanding<template v-if="account.ageing.overdue > 0"> · <span class="font-medium text-bad">{{ money(account.ageing.overdue) }} overdue</span></template></p>
                    <ul v-if="account.invoices.length" class="mt-2 divide-y divide-line">
                        <li v-for="i in account.invoices" :key="i.docNum" class="flex justify-between gap-2 py-1.5">
                            <span>Invoice {{ i.docNum }}<span v-if="i.daysOverdue > 0" class="text-bad"> · {{ i.daysOverdue }} days overdue</span></span>
                            <span>{{ money(i.balance) }}</span>
                        </li>
                    </ul>
                    <p v-else class="mt-1 text-muted">No open invoices.</p>
                </template>
                <p class="mt-3 text-muted">Price list: {{ priceList ?? 'not set yet. Ask your Healthware contact.' }}</p>
            </section>
        </aside>
    </div>
</template>
