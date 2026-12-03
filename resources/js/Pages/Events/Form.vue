<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import Field from '../../Components/Field.vue';

const props = defineProps({
    event: { type: Object, default: null },
    options: { type: Object, required: true },
});
const e = props.event ?? {};
const form = useForm({
    name: e.name ?? '', type: e.type ?? '', starts_on: e.starts_on ?? '', ends_on: e.ends_on ?? '', city: e.city ?? '',
    venue: e.venue ?? '', organiser: e.organiser ?? '', products: e.products ?? [], cost: e.cost ?? '', remarks: e.remarks ?? '',
});
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
function submit() {
    const blank = (d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]));
    props.event ? form.transform(blank).put(`/events/${props.event.id}`) : form.transform(blank).post('/events');
}
</script>

<template>
    <Head :title="event ? 'Edit event' : 'New event'" />
    <Link :href="event ? `/events/${event.id}` : '/events'" class="text-sm text-muted underline">‹ {{ event ? event.name : 'Events' }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ event ? 'Edit event' : 'New event' }}</h1>

    <form class="mt-6 grid max-w-3xl gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2" novalidate @submit.prevent="submit">
        <Field id="name" label="Name" :error="form.errors.name" required class="sm:col-span-2">
            <input id="name" v-model="form.name" :class="input" maxlength="150" placeholder="USICON 2027" />
        </Field>
        <Field id="type" label="Type" :error="form.errors.type" required>
            <select id="type" v-model="form.type" :class="input">
                <option value="" disabled>Choose</option>
                <option v-for="t in options.types" :key="t.code" :value="t.code">{{ t.label }}</option>
            </select>
        </Field>
        <Field id="city" label="City" :error="form.errors.city" required>
            <input id="city" v-model="form.city" :class="input" maxlength="80" />
        </Field>
        <Field id="starts_on" label="First day" :error="form.errors.starts_on" required>
            <input id="starts_on" v-model="form.starts_on" type="date" :class="input" />
        </Field>
        <Field id="ends_on" label="Last day" :error="form.errors.ends_on" required>
            <input id="ends_on" v-model="form.ends_on" type="date" :min="form.starts_on" :class="input" />
        </Field>
        <Field id="venue" label="Venue" :error="form.errors.venue">
            <input id="venue" v-model="form.venue" :class="input" maxlength="150" />
        </Field>
        <Field id="organiser" label="Organiser" :error="form.errors.organiser">
            <input id="organiser" v-model="form.organiser" :class="input" maxlength="150" placeholder="Urological Society of India" />
        </Field>
        <Field id="cost" label="Cost (₹)" :error="form.errors.cost" hint="Gives cost per lead and per order">
            <input id="cost" v-model="form.cost" type="number" min="0" step="1" :class="input" />
        </Field>
        <fieldset class="sm:col-span-2">
            <legend class="text-sm font-medium">Products featured</legend>
            <div class="mt-2 grid gap-1 sm:grid-cols-2">
                <label v-for="p in options.products" :key="p.code" class="flex items-center gap-2 text-sm"><input v-model="form.products" type="checkbox" :value="p.code" /> {{ p.label }}</label>
            </div>
        </fieldset>
        <Field id="remarks" label="Remarks" :error="form.errors.remarks" class="sm:col-span-2">
            <textarea id="remarks" v-model="form.remarks" :class="input" rows="2" maxlength="2000" />
        </Field>
        <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Save</button>
    </form>
</template>
