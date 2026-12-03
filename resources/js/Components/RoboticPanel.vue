<script setup>
/**
 * The robotic tab of an opportunity: the C1 to C5 fields and the milestones the gates need
 * (docs/SPEC.md section 7.4).
 */
import { Link, useForm } from '@inertiajs/vue3';
import { money } from '../money.js';

const props = defineProps({
    opportunityId: { type: Number, required: true },
    panel: { type: Object, required: true },
});
const f = props.panel.fields;
const form = useForm({ ...f, competition: [...(f.competition ?? [])], conviction_confirmed: !!f.conviction_confirmed });
const save = () =>
    form
        .transform((d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v])))
        .put(`/opportunities/${props.opportunityId}/robotic`, { preserveScroll: true });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2 disabled:bg-bg disabled:text-muted';
const err = (k) => form.errors[k];
const toggle = (code) => {
    const i = form.competition.indexOf(code);
    i === -1 ? form.competition.push(code) : form.competition.splice(i, 1);
};
</script>

<template>
    <section class="rounded-xl border border-line bg-card">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
            <h2 class="font-semibold">Robotic system</h2>
            <Link v-if="panel.programme" :href="`/toumai/${panel.programme}`" class="text-sm font-medium text-brand underline">Toumai programme ›</Link>
        </div>
        <form class="space-y-5 p-4 text-sm" novalidate @submit.prevent="save">
            <fieldset class="grid gap-3 sm:grid-cols-2" :disabled="!panel.canEdit">
                <legend class="mb-2 font-medium">C1 Lead</legend>
                <label class="grid gap-1"><span class="text-muted">Country</span><input v-model="form.country" maxlength="60" :class="input" /><span v-if="err('country')" class="text-bad">{{ err('country') }}</span></label>
                <label class="grid gap-1"><span class="text-muted">City</span><input v-model="form.city" maxlength="80" :class="input" /><span v-if="err('city')" class="text-bad">{{ err('city') }}</span></label>
                <label class="grid gap-1"><span class="text-muted">City type</span>
                    <select v-model="form.city_type" :class="input"><option :value="null">—</option><option v-for="o in panel.options.cityTypes" :key="o.code" :value="o.code">{{ o.label }}</option></select></label>
                <label class="grid gap-1"><span class="text-muted">Hotspot</span>
                    <select v-model="form.hotspot" :class="input"><option :value="null">—</option><option :value="true">Yes</option><option :value="false">No</option></select></label>
                <label class="grid gap-1"><span class="text-muted">Leader</span>
                    <select v-model="form.leader_id" :class="input"><option :value="null">—</option><option v-for="u in panel.options.leaders" :key="u.id" :value="u.id">{{ u.name }}</option></select></label>
                <p class="grid gap-1"><span class="text-muted">Region · Cluster · Account type</span><span class="py-2">{{ panel.region }} · {{ panel.accountType }}</span></p>
            </fieldset>

            <fieldset class="grid gap-3 sm:grid-cols-2" :disabled="!panel.canEdit">
                <legend class="mb-2 font-medium">C2 Prospect</legend>
                <label class="grid gap-1"><span class="text-muted">Surgeon discussion or presentation on</span><input v-model="form.surgeon_discussion_on" type="date" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">What was discussed</span><input v-model="form.surgeon_discussion_note" maxlength="500" :class="input" /><span v-if="err('surgeon_discussion_note')" class="text-bad">{{ err('surgeon_discussion_note') }}</span></label>
                <label class="grid gap-1"><span class="text-muted">User</span><input v-model="form.user_name" maxlength="120" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">Influencer</span><input v-model="form.influencer" maxlength="120" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">Gatekeeper</span><input v-model="form.gatekeeper" maxlength="120" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">Decision maker</span><input v-model="form.decision_maker" maxlength="120" :class="input" /></label>
                <div class="grid gap-1 sm:col-span-2"><span class="text-muted">Competition</span>
                    <div class="flex flex-wrap gap-2">
                        <label v-for="c in panel.options.competitors" :key="c.code" class="flex items-center gap-1.5 rounded-lg border border-line px-2 py-1">
                            <input type="checkbox" :checked="form.competition.includes(c.code)" @change="toggle(c.code)" /> {{ c.label }}
                        </label>
                    </div>
                </div>
                <label class="grid gap-1"><span class="text-muted">Risk appetite</span>
                    <select v-model="form.risk_appetite" :class="input"><option :value="null">—</option><option v-for="o in panel.options.ratings" :key="o.code" :value="o.code">{{ o.label }}</option></select></label>
                <label class="grid gap-1"><span class="text-muted">Financial capability</span>
                    <select v-model="form.financial_capability" :class="input"><option :value="null">—</option><option v-for="o in panel.options.ratings" :key="o.code" :value="o.code">{{ o.label }}</option></select></label>
            </fieldset>

            <fieldset class="grid gap-3 sm:grid-cols-2" :disabled="!panel.canEdit">
                <legend class="mb-2 font-medium">C3 Mentally convinced</legend>
                <label class="grid gap-1"><span class="text-muted">Demo, case video or CoE visit on</span><input v-model="form.conviction_on" type="date" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">Which</span>
                    <select v-model="form.conviction_kind" :class="input"><option :value="null">—</option><option v-for="o in panel.options.conviction" :key="o.code" :value="o.code">{{ o.label }}</option></select>
                    <span v-if="err('conviction_kind')" class="text-bad">{{ err('conviction_kind') }}</span></label>
                <label class="grid gap-1"><span class="text-muted">DoI curve</span>
                    <select v-model="form.doi" :class="input"><option :value="null">—</option><option v-for="o in panel.options.doi" :key="o.code" :value="o.code">{{ o.label }}</option></select></label>
                <label class="flex items-center gap-2 self-end py-2"><input v-model="form.conviction_confirmed" type="checkbox" /> Confirmed by the Sales Exec<span v-if="panel.confirmedBy" class="text-muted"> ({{ panel.confirmedBy }})</span></label>
                <p v-if="err('conviction_confirmed')" class="text-bad sm:col-span-2">{{ err('conviction_confirmed') }}</p>
            </fieldset>

            <fieldset class="grid gap-3 sm:grid-cols-3" :disabled="!panel.canEdit">
                <legend class="mb-2 font-medium">C4 Stakeholder negotiations</legend>
                <label class="grid gap-1"><span class="text-muted">With the surgeon on</span><input v-model="form.nego_surgeon_on" type="date" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">With purchase on</span><input v-model="form.nego_purchase_on" type="date" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">With finance on</span><input v-model="form.nego_finance_on" type="date" :class="input" /></label>
                <label class="grid gap-1"><span class="text-muted">Probability %</span><input v-model="form.probability" type="number" min="1" max="100" :class="input" /><span v-if="err('probability')" class="text-bad">{{ err('probability') }}</span></label>
                <label class="grid gap-1"><span class="text-muted">Month of purchase</span><input v-model="form.purchase_month" type="month" :class="input" /></label>
            </fieldset>

            <div v-if="panel.advanceReceipts.length" class="rounded-lg bg-chip px-3 py-2">
                <p class="font-medium">Advances received in SAP</p>
                <p v-for="r in panel.advanceReceipts" :key="`${r.kind}${r.docNum}`">{{ r.kind }} {{ r.docNum }} · {{ r.date }} · {{ money(r.amount) }}</p>
            </div>
            <p v-for="e in Object.entries(form.errors).filter(([k]) => !['country', 'city', 'surgeon_discussion_note', 'conviction_kind', 'conviction_confirmed', 'probability'].includes(k))" :key="e[0]" class="text-bad">{{ e[1] }}</p>
            <button v-if="panel.canEdit" type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Save robotic details</button>
        </form>
    </section>
</template>
