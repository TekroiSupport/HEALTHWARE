<script setup>
/**
 * Log how an activity went, on the phone. Emits {outcome, next_action, follow_up_on, remarks};
 * the caller queues it. The same rules as on the activity page: an outcome, a next action, and a
 * follow-up date after today unless the next action is None.
 */
import { computed, reactive, ref } from 'vue';

const props = defineProps({ options: { type: Object, required: true }, idFor: { type: String, required: true } });
const emit = defineEmits(['save', 'cancel']);
const f = reactive({ outcome: '', next_action: '', follow_up_on: '', remarks: '' });
const errors = ref({});
const pad = (n) => String(n).padStart(2, '0');
const day = (plus) => {
    const d = new Date();
    d.setDate(d.getDate() + plus);
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
};
const quick = computed(() => [
    { label: 'Tomorrow', value: day(1) },
    { label: 'In 3 days', value: day(3) },
    { label: 'In a week', value: day(7) },
]);
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';

function save() {
    const e = {};
    if (!f.outcome) e.outcome = 'Choose the outcome.';
    else if (f.outcome === 'OTHER' && !f.remarks.trim()) e.remarks = 'Say what the outcome was.';
    if (!f.next_action) e.next_action = 'Choose the next action, or None.';
    else if (f.next_action !== 'NONE' && !f.follow_up_on) e.follow_up_on = 'Set the follow-up date.';
    else if (f.next_action !== 'NONE' && f.follow_up_on <= day(0)) e.follow_up_on = 'The follow-up date must be after today.';
    errors.value = e;
    if (Object.keys(e).length) return;
    emit('save', { outcome: f.outcome, next_action: f.next_action, follow_up_on: f.next_action === 'NONE' ? null : f.follow_up_on, remarks: f.remarks.trim() || null });
}
</script>

<template>
    <form class="mt-3 grid gap-3 rounded-lg border border-line bg-bg p-3 text-sm" novalidate @submit.prevent="save">
        <label :for="`outcome-${idFor}`" class="grid gap-1">
            <span class="font-medium">Outcome <span class="text-bad" aria-hidden="true">*</span></span>
            <select :id="`outcome-${idFor}`" v-model="f.outcome" :class="input">
                <option value="" disabled>Choose</option>
                <option v-for="o in options.outcomes" :key="o.code" :value="o.code">{{ o.label }}</option>
            </select>
            <span v-if="errors.outcome" class="text-bad">{{ errors.outcome }}</span>
        </label>
        <fieldset>
            <legend class="font-medium">Next action <span class="text-bad" aria-hidden="true">*</span></legend>
            <div class="mt-1 flex flex-wrap gap-2">
                <button v-for="o in options.nextActions" :key="o.code" type="button" class="rounded-full border px-3 py-1" :class="chip(f.next_action === o.code)" :aria-pressed="f.next_action === o.code" @click="f.next_action = o.code">{{ o.label }}</button>
            </div>
            <span v-if="errors.next_action" class="text-bad">{{ errors.next_action }}</span>
        </fieldset>
        <fieldset v-if="f.next_action && f.next_action !== 'NONE'">
            <legend class="font-medium">Follow-up date <span class="text-bad" aria-hidden="true">*</span></legend>
            <div class="mt-1 flex flex-wrap items-center gap-2">
                <button v-for="q in quick" :key="q.value" type="button" class="rounded-full border px-3 py-1" :class="chip(f.follow_up_on === q.value)" @click="f.follow_up_on = q.value">{{ q.label }}</button>
                <input v-model="f.follow_up_on" type="date" :min="day(1)" class="rounded-lg border border-line bg-card px-2 py-1" aria-label="Pick a date" />
            </div>
            <span v-if="errors.follow_up_on" class="text-bad">{{ errors.follow_up_on }}</span>
        </fieldset>
        <label :for="`remarks-${idFor}`" class="grid gap-1">
            <span class="font-medium">Remarks</span>
            <textarea :id="`remarks-${idFor}`" v-model="f.remarks" rows="2" maxlength="2000" :class="input" placeholder="Optional" />
            <span v-if="errors.remarks" class="text-bad">{{ errors.remarks }}</span>
        </label>
        <div class="flex gap-2">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Save</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="emit('cancel')">Cancel</button>
        </div>
    </form>
</template>
