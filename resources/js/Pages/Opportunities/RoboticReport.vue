<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { money } from '../../money.js';

defineProps({
    rows: { type: Array, required: true },
    totals: { type: Object, required: true },
});
const cols = [
    ['system', 'Product / system'], ['hcp', 'HCP'], ['city', 'City'], ['cityType', 'City type'], ['hotspot', 'Hotspot'], ['region', 'Region'], ['cluster', 'Cluster'],
    ['leader', 'Leader'], ['accountType', 'Account type'], ['competition', 'Competition'], ['doi', 'DoI'], ['riskAppetite', 'Risk appetite'],
    ['financialCapability', 'Financial capability'], ['user', 'User'], ['influencer', 'Influencer'], ['gatekeeper', 'Gatekeeper'], ['decisionMaker', 'Decision maker'], ['owner', 'Owner'],
];
</script>

<template>
    <Head title="Robotic report" />
    <Link href="/opportunities?pipeline=robotic" class="text-sm text-muted underline">‹ Robotic pipeline</Link>
    <div class="mt-2 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Robotic opportunity report</h1>
            <p class="mt-1 text-muted">R11 · C1 to C5 · {{ totals.count }} {{ totals.count === 1 ? 'opportunity' : 'opportunities' }} · {{ money(totals.open) }} open · {{ money(totals.weighted) }} weighted</p>
        </div>
        <a href="/opportunities/robotic-report?format=csv" class="rounded-lg border border-line bg-card px-3 py-2 text-sm">Download CSV</a>
    </div>

    <div class="mt-4 grid grid-cols-3 gap-2 sm:grid-cols-6">
        <div v-for="s in totals.byStage" :key="s.stage" class="rounded-xl border border-line bg-card p-3">
            <p class="text-xs text-muted">{{ s.stage }} {{ s.label }}</p>
            <p class="font-semibold">{{ s.count }}</p>
            <p class="text-xs text-muted">{{ money(s.value) }}</p>
        </div>
    </div>

    <p v-if="!rows.length" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">No robotic opportunities yet.</p>
    <div v-else class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
        <table class="w-full min-w-[110rem] text-left text-sm">
            <thead class="border-b border-line text-xs text-muted">
                <tr>
                    <th class="sticky left-0 bg-card px-3 py-2 font-medium">Opportunity · account</th>
                    <th class="px-3 py-2 font-medium">Stage</th><th class="px-3 py-2 text-right font-medium">Prob.</th><th class="px-3 py-2 font-medium">Month</th>
                    <th class="px-3 py-2 text-right font-medium">Value</th><th class="px-3 py-2 text-right font-medium">Weighted</th>
                    <th v-for="c in cols" :key="c[0]" class="px-3 py-2 font-medium">{{ c[1] }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                <tr v-for="r in rows" :key="r.id">
                    <td class="sticky left-0 bg-card px-3 py-2"><Link :href="`/opportunities/${r.id}`" class="font-medium hover:text-brand">{{ r.title }}</Link><span class="block text-muted">{{ r.account }}</span></td>
                    <td class="px-3 py-2 whitespace-nowrap">{{ r.stage }} {{ r.stageLabel }}</td>
                    <td class="px-3 py-2 text-right">{{ r.probability }}%</td>
                    <td class="px-3 py-2">{{ r.month ?? '—' }}</td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">{{ money(r.value) }}</td>
                    <td class="px-3 py-2 text-right whitespace-nowrap">{{ money(r.weighted) }}</td>
                    <td v-for="c in cols" :key="c[0]" class="px-3 py-2">{{ r[c[0]] || '—' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
