<script setup>
import { money } from '../money.js';

/**
 * Account 360 → Financials, read live from SAP (docs/SPEC.md section 8.1).
 * `data` is AccountController::financials(), or null before it has loaded.
 */
defineProps({
    data: { type: Object, default: null },
    loading: { type: Boolean, default: false },
});
const date = (ymd) => new Date(ymd + 'T00:00:00Z').toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
</script>

<template>
    <div class="mt-6 space-y-6">
        <p v-if="loading && !data" class="rounded-xl border border-line bg-card p-6 text-muted">Reading SAP…</p>
        <p v-else-if="data?.error" class="rounded-xl border border-bad bg-card p-6 text-bad" role="alert">{{ data.error }}</p>

        <template v-else-if="data">
            <section class="rounded-xl border border-line bg-card p-4">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="font-semibold">Receivables</h2>
                    <p class="text-sm text-muted">
                        {{ money(data.ageing.total) }} outstanding<template v-if="data.ageing.overdue > 0"> · <span class="font-medium text-bad">{{ money(data.ageing.overdue) }} overdue</span>, oldest {{ data.ageing.oldestDays }} days</template>
                        <template v-if="data.credits > 0"> · {{ money(data.credits) }} credit not yet used</template>
                    </p>
                </div>
                <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-5">
                    <div v-for="(amount, bucket) in data.ageing.buckets" :key="bucket" class="rounded-lg p-3" :class="bucket === 'Not due' || amount === 0 ? 'bg-chip' : 'bg-warn-soft'">
                        <p class="text-xs text-muted">{{ bucket }}</p>
                        <p class="font-semibold" :class="bucket === 'Over 90 days' && amount > 0 ? 'text-bad' : ''">{{ money(amount) }}</p>
                    </div>
                </div>
                <p v-if="data.openInvoices.length === 0" class="mt-3 text-sm text-muted">No open invoices.</p>
                <!-- phones: one card per invoice, balance and age always in view -->
                <ul v-if="data.openInvoices.length" class="mt-3 divide-y divide-line text-sm sm:hidden">
                    <li v-for="i in data.openInvoices" :key="i.docNum" class="py-2">
                        <p class="flex justify-between gap-3">
                            <span class="font-medium">Invoice {{ i.docNum }}</span>
                            <span class="font-semibold">{{ money(i.balance) }}</span>
                        </p>
                        <p v-if="i.ref" class="truncate text-muted">{{ i.ref }}</p>
                        <p class="flex justify-between gap-3 text-muted">
                            <span>Due {{ date(i.due) }} · of {{ money(i.total) }}</span>
                            <span :class="i.daysOverdue > 90 ? 'font-medium text-bad' : ''">{{ i.daysOverdue ? `${i.daysOverdue} d overdue` : 'not due' }}</span>
                        </p>
                    </li>
                </ul>
                <div v-if="data.openInvoices.length" class="mt-3 hidden overflow-x-auto sm:block">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs tracking-wide text-muted uppercase">
                            <tr>
                                <th class="py-2 pr-3 font-medium">Invoice</th>
                                <th class="py-2 pr-3 font-medium">Date</th>
                                <th class="py-2 pr-3 font-medium">Due</th>
                                <th class="py-2 pr-3 text-right font-medium">Total</th>
                                <th class="py-2 pr-3 text-right font-medium">Balance</th>
                                <th class="py-2 text-right font-medium">Overdue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="i in data.openInvoices" :key="i.docNum" class="border-t border-line">
                                <td class="py-2 pr-3 whitespace-nowrap">{{ i.docNum }}<span v-if="i.ref" class="text-muted"> · {{ i.ref }}</span></td>
                                <td class="py-2 pr-3 whitespace-nowrap">{{ date(i.date) }}</td>
                                <td class="py-2 pr-3 whitespace-nowrap">{{ date(i.due) }}</td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap">{{ money(i.total) }}</td>
                                <td class="py-2 pr-3 text-right font-medium whitespace-nowrap">{{ money(i.balance) }}</td>
                                <td class="py-2 text-right whitespace-nowrap" :class="i.daysOverdue > 90 ? 'font-medium text-bad' : ''">{{ i.daysOverdue ? `${i.daysOverdue} d` : '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="grid gap-6 lg:grid-cols-2">
                <section class="rounded-xl border border-line bg-card">
                    <h2 class="border-b border-line px-4 py-3 font-semibold">Open orders</h2>
                    <p v-if="data.openOrders.length === 0" class="p-4 text-sm text-muted">No open orders.</p>
                    <ul v-else class="divide-y divide-line text-sm">
                        <li v-for="o in data.openOrders" :key="o.docNum" class="flex justify-between gap-3 px-4 py-3">
                            <span>Order {{ o.docNum }}<span v-if="o.ref" class="text-muted"> · PO {{ o.ref }}</span><span class="block text-muted">{{ date(o.date) }} · delivery {{ date(o.due) }}</span></span>
                            <span class="font-medium whitespace-nowrap">{{ money(o.total) }}</span>
                        </li>
                    </ul>
                </section>

                <section class="rounded-xl border border-line bg-card">
                    <h2 class="border-b border-line px-4 py-3 font-semibold">Invoiced by year (April to March)</h2>
                    <p v-if="data.years.length === 0" class="p-4 text-sm text-muted">Never invoiced.</p>
                    <ul v-else class="divide-y divide-line text-sm">
                        <li v-for="y in data.years" :key="y.year" class="flex justify-between gap-3 px-4 py-2">
                            <span>{{ y.year }} <span class="text-muted">· {{ y.count }} {{ y.count === 1 ? 'invoice' : 'invoices' }}</span></span>
                            <span class="font-medium whitespace-nowrap">{{ money(y.total) }}</span>
                        </li>
                    </ul>
                </section>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <section class="rounded-xl border border-line bg-card">
                    <h2 class="border-b border-line px-4 py-3 font-semibold">What they buy · last 3 years</h2>
                    <p v-if="data.topItems.length === 0" class="p-4 text-sm text-muted">Nothing invoiced in the last 3 years.</p>
                    <ul v-else class="divide-y divide-line text-sm">
                        <li v-for="t in data.topItems" :key="t.itemCode" class="flex justify-between gap-3 px-4 py-2">
                            <span class="min-w-0">{{ t.name }} <span class="text-muted">· {{ t.itemCode }} · × {{ t.quantity }} · last {{ date(t.last) }}</span></span>
                            <span class="font-medium whitespace-nowrap">{{ money(t.value) }}</span>
                        </li>
                    </ul>
                </section>

                <section class="rounded-xl border border-line bg-card">
                    <h2 class="border-b border-line px-4 py-3 font-semibold">Latest invoices</h2>
                    <p v-if="data.invoices.length === 0" class="p-4 text-sm text-muted">No invoices.</p>
                    <ul v-else class="divide-y divide-line text-sm">
                        <li v-for="i in data.invoices" :key="i.docNum" class="flex justify-between gap-3 px-4 py-2">
                            <span>Invoice {{ i.docNum }} <span class="text-muted">· {{ date(i.date) }}<template v-if="i.open"> · open</template></span></span>
                            <span class="font-medium whitespace-nowrap">{{ money(i.total) }}</span>
                        </li>
                    </ul>
                </section>
            </div>
            <p class="text-xs text-muted">Read from SAP just now. Read-only: orders, invoices and payments are made in SAP.</p>
        </template>
    </div>
</template>
