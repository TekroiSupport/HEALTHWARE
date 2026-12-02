<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    waiting: { type: Array, required: true },
    mine: { type: Array, required: true },
    focus: { type: Number, default: null },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const remarks = reactive({});
const busy = reactive({});

function decide(card, action) {
    busy[card.id] = true;
    router.post(`/approvals/${card.id}`, { action, remarks: remarks[card.id] || null }, {
        preserveScroll: true,
        onFinish: () => (busy[card.id] = false),
        onSuccess: () => (remarks[card.id] = ''),
    });
}
</script>

<template>
    <Head title="Approvals" />
    <h1 class="text-2xl font-semibold">Approvals</h1>
    <p class="mt-1 text-muted">
        {{ waiting.length ? `${waiting.length} waiting for you` : 'Nothing waits for you' }} · decisions apply to this version only; any change makes a new version
    </p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <ul class="mt-6 space-y-4">
        <li
            v-for="c in waiting"
            :key="c.id"
            class="rounded-xl border bg-card"
            :class="focus === c.id ? 'border-brand ring-2 ring-brand/30' : 'border-line'"
        >
            <div class="flex flex-wrap items-start justify-between gap-2 border-b border-line p-4">
                <div>
                    <p class="font-semibold">
                        <Link :href="`/quotations/${c.id}`" class="hover:text-brand">{{ c.label }}</Link> · {{ c.category }}
                        <span class="ml-1 rounded-full bg-bad px-2 py-0.5 text-xs font-normal whitespace-nowrap text-white">{{ c.status }}</span>
                    </p>
                    <p class="text-sm text-muted">
                        {{ c.account }} · <Link :href="`/opportunities/${c.opportunity.id}`" class="underline">{{ c.opportunity.title }}</Link> · {{ c.principal }} ·
                        by {{ c.owner ?? '—' }} · {{ c.submittedAt }}
                    </p>
                    <p class="text-sm text-muted">Route {{ c.route }}</p>
                </div>
                <div class="text-right">
                    <p class="text-xl font-semibold">{{ money(c.totalNet) }}</p>
                    <p class="text-sm text-muted">MRP {{ money(c.totalMrp) }}<template v-if="c.marginPercent !== null"> · GM {{ c.marginPercent }}%</template></p>
                    <p v-if="c.previous" class="text-sm text-muted">
                        Previous <Link :href="`/quotations/${c.previous.id}`" class="underline">{{ c.previous.label }}</Link>: {{ money(c.previous.totalNet) }} ({{ c.previous.status }})
                    </p>
                </div>
            </div>

            <!-- phone: one small card per line, so proposed price and MSP are always in view -->
            <ul class="divide-y divide-line sm:hidden">
                <li v-for="(l, i) in c.lines" :key="i" class="px-4 py-3 text-sm">
                    <p class="font-medium">{{ l.name }} <span class="font-normal text-muted">· {{ l.partNumber }} · qty {{ l.quantity }}</span></p>
                    <dl class="mt-1 grid grid-cols-2 gap-x-3 gap-y-0.5">
                        <dt class="text-muted">List</dt><dd class="text-right">{{ money(l.mrp) }}</dd>
                        <dt class="text-muted">Discount</dt><dd class="text-right">{{ l.discountPercent }}%</dd>
                        <dt class="text-muted">Proposed</dt><dd class="text-right font-semibold">{{ money(l.netUnit) }}</dd>
                        <dt class="text-muted">MSP</dt>
                        <dd class="text-right">
                            {{ l.msp ? money(l.msp) : '—' }}
                            <span v-if="l.belowMspPercent" class="ml-1 rounded-full bg-bad px-2 py-0.5 text-xs whitespace-nowrap text-white">{{ l.belowMspPercent }}% below</span>
                        </dd>
                        <template v-if="c.marginPercent !== null"><dt class="text-muted">GM</dt><dd class="text-right">{{ l.marginPercent ?? '—' }}%</dd></template>
                    </dl>
                    <p v-if="l.mspReason" class="mt-1 text-muted">Reason below MSP: {{ l.mspReason }}</p>
                </li>
            </ul>

            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs tracking-wide text-muted uppercase">
                        <tr>
                            <th class="px-4 py-2 font-medium">Item</th>
                            <th class="px-4 py-2 text-right font-medium">Qty</th>
                            <th class="px-4 py-2 text-right font-medium">List</th>
                            <th class="px-4 py-2 text-right font-medium">Disc</th>
                            <th class="px-4 py-2 text-right font-medium">Proposed</th>
                            <th class="px-4 py-2 text-right font-medium">MSP</th>
                            <th v-if="c.marginPercent !== null" class="px-4 py-2 text-right font-medium">GM</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="(l, i) in c.lines" :key="i">
                            <tr class="border-t border-line">
                                <td class="px-4 py-2">{{ l.name }} <span class="text-muted">· {{ l.partNumber }}</span></td>
                                <td class="px-4 py-2 text-right">{{ l.quantity }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">{{ money(l.mrp) }}</td>
                                <td class="px-4 py-2 text-right">{{ l.discountPercent }}%</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">{{ money(l.netUnit) }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">
                                    {{ l.msp ? money(l.msp) : '—' }}
                                    <span v-if="l.belowMspPercent" class="ml-1 rounded-full bg-bad px-2 py-0.5 text-xs text-white">{{ l.belowMspPercent }}% below</span>
                                </td>
                                <td v-if="c.marginPercent !== null" class="px-4 py-2 text-right">{{ l.marginPercent ?? '—' }}%</td>
                            </tr>
                            <tr v-if="l.mspReason"><td :colspan="7" class="px-4 pb-2 text-sm text-muted">Reason below MSP: {{ l.mspReason }}</td></tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <p v-if="c.remarks" class="px-4 pt-2 text-sm">Remarks: {{ c.remarks }}</p>

            <div class="space-y-2 border-t border-line p-4">
                <label :for="`remarks-${c.id}`" class="text-sm font-medium">Remarks <span class="font-normal text-muted">(needed to send back, reject or forward)</span></label>
                <textarea :id="`remarks-${c.id}`" v-model="remarks[c.id]" rows="2" maxlength="1000" class="w-full rounded-lg border border-line bg-card px-3 py-2" />
                <p v-if="errors.remarks" class="text-sm text-bad">{{ errors.remarks }}</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="busy[c.id]" @click="decide(c, 'approve')">Approve</button>
                    <button v-if="c.pendingRole === 'RM'" type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="busy[c.id]" @click="decide(c, 'forward')">Forward to NSM</button>
                    <button type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="busy[c.id]" @click="decide(c, 'send_back')">Send back</button>
                    <button type="button" class="rounded-lg border border-bad px-4 py-2 text-bad disabled:opacity-60" :disabled="busy[c.id]" @click="decide(c, 'reject')">Reject</button>
                </div>
            </div>
        </li>
    </ul>

    <section v-if="mine.length" class="mt-8 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Your submissions · read-only</h2>
        <ul class="divide-y divide-line">
            <li v-for="m in mine" :key="m.id" class="flex flex-wrap items-start justify-between gap-2 p-4 text-sm">
                <div>
                    <Link :href="`/quotations/${m.id}`" class="font-medium hover:text-brand">{{ m.label }}</Link> · {{ m.account }} · {{ m.category }}
                    <p class="text-muted">{{ m.route }}<template v-if="m.lastRemark"> · “{{ m.lastRemark }}”</template></p>
                </div>
                <div class="text-right"><p class="font-medium">{{ money(m.value) }}</p><p class="text-muted">{{ m.status }}</p></div>
            </li>
        </ul>
    </section>
</template>
