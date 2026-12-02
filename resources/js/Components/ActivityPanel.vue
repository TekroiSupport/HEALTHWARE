<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import Field from './Field.vue';
import { localDate } from '../dates.js';

/**
 * Activities of one lead, opportunity, account or doctor, with "Plan activity".
 * `panel` comes from ActivityController::panel().
 */
const props = defineProps({
    panel: { type: Object, required: true },
    canPlan: { type: Boolean, default: true },
    defaultSubject: { type: String, default: '' },
});

const planning = ref(false);
const tomorrow10 = localDate(1) + 'T10:00';
const form = useForm({ type: 'CALL', subject: props.defaultSubject, starts_at: tomorrow10, duration_minutes: 30, remarks: '', ...props.panel.link });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';

function plan() {
    form.transform((d) => ({ ...d, remarks: d.remarks || null })).post('/activities', {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('remarks');
            planning.value = false;
        },
    });
}
</script>

<template>
    <section class="rounded-xl border border-line bg-card">
        <div class="flex items-center justify-between border-b border-line px-4 py-3">
            <h2 class="font-semibold">Activity</h2>
            <button v-if="canPlan && !planning" type="button" class="text-sm font-medium text-brand underline" @click="planning = true">+ Plan activity</button>
        </div>

        <form v-if="planning" class="grid gap-3 border-b border-line p-4 sm:grid-cols-2" novalidate @submit.prevent="plan">
            <Field id="act-type" label="Type" :error="form.errors.type" required>
                <select id="act-type" v-model="form.type" :class="input">
                    <option v-for="t in panel.options.types" :key="t.code" :value="t.code">{{ t.label }}</option>
                </select>
            </Field>
            <Field id="act-when" label="When" :error="form.errors.starts_at" required>
                <input id="act-when" v-model="form.starts_at" type="datetime-local" :class="input" />
            </Field>
            <Field id="act-subject" label="Subject" :error="form.errors.subject" required class="sm:col-span-2">
                <input id="act-subject" v-model="form.subject" :class="input" maxlength="150" />
            </Field>
            <Field id="act-remarks" label="Notes" :error="form.errors.remarks" class="sm:col-span-2">
                <textarea id="act-remarks" v-model="form.remarks" :class="input" rows="2" maxlength="2000" />
            </Field>
            <p v-if="form.errors.links" class="text-sm text-bad sm:col-span-2">{{ form.errors.links }}</p>
            <div class="flex gap-3 sm:col-span-2">
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Plan</button>
                <button type="button" class="px-3 py-2 text-muted underline" @click="planning = false">Cancel</button>
            </div>
        </form>

        <p v-if="panel.items.length === 0" class="p-4 text-muted">No activities yet.</p>
        <ul v-else class="divide-y divide-line">
            <li v-for="a in panel.items" :key="a.id">
                <Link :href="`/activities/${a.id}`" class="flex items-start justify-between gap-3 p-4 hover:bg-bg">
                    <div>
                        <p class="font-medium">{{ a.subject }}</p>
                        <p class="text-sm text-muted">{{ a.type }} · {{ a.date }} {{ a.time }} · {{ a.owner }}</p>
                    </div>
                    <span
                        class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap"
                        :class="a.overdue ? 'bg-bad text-white' : a.status === 'PLANNED' ? 'bg-chip' : 'bg-bg text-muted'"
                    >
                        {{ a.statusLabel }}
                    </span>
                </Link>
            </li>
        </ul>
    </section>
</template>
