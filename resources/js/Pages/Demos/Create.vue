<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    opportunity: { type: Object, required: true },
    units: { type: Array, required: true },
    items: { type: Array, required: true },
    today: { type: String, required: true },
});

const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const form = useForm({ unit_id: null, starts_on: '', ends_on: '', site: props.opportunity.site, reason: '', lines: [] });
const unit = computed(() => props.units.find((u) => u.id === form.unit_id) ?? null);

// Dates as Y-m-d strings: they compare in order, and no time zone gets in the way.
function addDays(ymd, n) {
    const [y, m, d] = ymd.split('-').map(Number);
    const t = new Date(Date.UTC(y, m - 1, d + n));
    return t.toISOString().slice(0, 10);
}
const show = (ymd) => new Date(ymd + 'T00:00:00Z').toLocaleDateString('en-IN', { day: 'numeric', month: 'short', timeZone: 'UTC' });

// six weeks from today, Monday first
const days = computed(() => {
    const first = new Date(props.today + 'T00:00:00Z');
    const back = (first.getUTCDay() + 6) % 7;
    return Array.from({ length: 42 + back }, (_, i) => addDays(props.today, i - back));
});
function blockOn(ymd) {
    return unit.value?.blocks.find((b) => ymd >= b.from && ymd <= b.to) ?? null;
}
function cell(ymd) {
    const u = unit.value;
    const chosen = form.starts_on && ymd >= form.starts_on && ymd <= (form.ends_on || form.starts_on);
    const blocked = blockOn(ymd);
    if (ymd < props.today) return { cls: 'invisible', title: '' };
    if (u && ymd < u.earliest) return { cls: 'bg-bg text-muted', title: 'Too soon: ultrasound needs 3 days' };
    if (chosen && blocked) return { cls: 'bg-bad text-white', title: `Clash: ${blocked.no} · ${blocked.holder}` };
    if (chosen) return { cls: 'bg-brand text-brand-ink', title: 'Your dates' };
    if (blocked) return { cls: 'bg-warn-soft text-warn', title: `${blocked.no} · ${blocked.holder} · ${blocked.location}` + (ymd > blocked.end ? ' · return and 7-day buffer' : '') };
    return { cls: 'bg-chip', title: 'Free' };
}
function pick(ymd) {
    if (!unit.value || ymd < unit.value.earliest) return;
    if (!form.starts_on || form.ends_on || ymd < form.starts_on) {
        form.starts_on = ymd;
        form.ends_on = '';
    } else {
        form.ends_on = ymd;
    }
}

// the unit's own blocks overlapping the chosen dates plus 7 days: shown before sending
const clash = computed(() => {
    if (!unit.value || !form.starts_on) return null;
    const end = addDays(form.ends_on || form.starts_on, 7);
    return unit.value.blocks.find((b) => form.starts_on <= b.to && end >= b.from) ?? null;
});

watch(
    () => form.unit_id,
    () => {
        const u = unit.value;
        if (form.starts_on && u && form.starts_on < u.earliest) {
            form.starts_on = '';
            form.ends_on = '';
        }
        if (u?.itemCode && props.items.some((i) => i.code === u.itemCode) && form.lines.length === 0) {
            form.lines.push({ item_code: u.itemCode, quantity: 1 });
        }
    },
);

function submit() {
    form.post(`/opportunities/${props.opportunity.id}/demos`);
}
</script>

<template>
    <Head title="Request a demo" />
    <Link :href="`/opportunities/${opportunity.id}`" class="text-sm text-muted underline">‹ {{ opportunity.title }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">Request a demo</h1>
    <p class="mt-1 text-muted">{{ opportunity.account }} · {{ opportunity.principal }}</p>

    <form class="mt-6 grid max-w-5xl gap-6 lg:grid-cols-2" novalidate @submit.prevent="submit">
        <section class="rounded-xl border border-line bg-card p-4">
            <h2 class="font-semibold">1. Demo unit</h2>
            <p v-if="form.errors.unit_id" class="mt-2 text-sm text-bad" role="alert">{{ form.errors.unit_id }}</p>
            <p v-if="units.length === 0" class="mt-2 text-muted">No demo units are set up yet. Ask the CRM Admin to load them.</p>
            <ul class="mt-3 max-h-96 space-y-2 overflow-y-auto pr-1">
                <li v-for="u in units" :key="u.id">
                    <label class="flex cursor-pointer gap-3 rounded-lg border p-3" :class="form.unit_id === u.id ? 'border-brand' : 'border-line'">
                        <input v-model="form.unit_id" type="radio" name="unit" :value="u.id" class="mt-1" />
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap justify-between gap-2">
                                <span class="font-medium">{{ u.serial }} · {{ u.model }}</span>
                                <span class="text-sm" :class="u.state === 'FREE' ? 'text-brand' : 'text-warn'">{{ u.stateLabel }}</span>
                            </span>
                            <span class="block text-sm text-muted">
                                {{ u.location }}<template v-if="u.holder"> · with {{ u.holder }}</template> · next free {{ u.nextFree }}<template v-if="u.ultrasound"> · ultrasound: 3 days' notice</template>
                            </span>
                        </span>
                    </label>
                </li>
            </ul>
        </section>

        <section class="rounded-xl border border-line bg-card p-4">
            <h2 class="font-semibold">2. Dates</h2>
            <p class="mt-1 text-sm text-muted">Tap the first day, then the last. A booking holds the unit until 7 days after it ends.</p>
            <p v-if="!unit" class="mt-4 text-muted">Choose a unit to see when it is free.</p>
            <template v-else>
                <div class="mt-3 grid grid-cols-7 gap-1 text-center text-xs" role="grid" :aria-label="`Calendar for ${unit.serial}`">
                    <span v-for="d in ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']" :key="d" class="text-muted">{{ d }}</span>
                    <button
                        v-for="d in days"
                        :key="d"
                        type="button"
                        class="h-9 rounded-md"
                        :class="cell(d).cls"
                        :title="cell(d).title"
                        :aria-label="`${show(d)}: ${cell(d).title}`"
                        :disabled="d < today"
                        @click="pick(d)"
                    >
                        {{ Number(d.slice(8)) }}<span v-if="d.slice(8) === '01'" class="block text-[10px] leading-none">{{ show(d).split(' ')[1] }}</span>
                    </button>
                </div>
                <p class="mt-2 flex flex-wrap gap-3 text-xs text-muted">
                    <span><span class="inline-block size-3 rounded bg-chip align-middle"></span> free</span>
                    <span><span class="inline-block size-3 rounded bg-warn-soft align-middle"></span> booked</span>
                    <span><span class="inline-block size-3 rounded bg-brand align-middle"></span> your dates</span>
                    <span><span class="inline-block size-3 rounded bg-bad align-middle"></span> clash</span>
                </p>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <Field id="starts_on" label="First day" :error="form.errors.starts_on" required>
                        <input id="starts_on" v-model="form.starts_on" type="date" :min="unit.earliest" :class="input" />
                    </Field>
                    <Field id="ends_on" label="Last day" :error="form.errors.ends_on" required>
                        <input id="ends_on" v-model="form.ends_on" type="date" :min="form.starts_on || unit.earliest" :class="input" />
                    </Field>
                </div>
                <p v-if="clash" class="mt-2 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn" role="status">
                    {{ unit.serial }} is held by {{ clash.holder }} ({{ clash.no }}) at {{ clash.location }} until {{ show(clash.to) }}. Choose other dates or another unit.
                </p>
            </template>
        </section>

        <section class="rounded-xl border border-line bg-card p-4 lg:col-span-2">
            <h2 class="font-semibold">3. Where, why and what goes with it</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <Field id="site" label="Site" :error="form.errors.site" required hint="Hospital, department, address">
                    <input id="site" v-model="form.site" :class="input" maxlength="250" />
                </Field>
                <Field id="reason" label="Why the customer needs it" :error="form.errors.reason" required>
                    <textarea id="reason" v-model="form.reason" :class="input" rows="2" maxlength="2000" />
                </Field>
            </div>

            <h3 class="mt-4 text-sm font-medium">Bill of material</h3>
            <p v-if="form.errors.lines" class="text-sm text-bad">{{ form.errors.lines }}</p>
            <ul class="mt-2 space-y-2">
                <li v-for="(l, i) in form.lines" :key="i" class="flex flex-wrap items-start gap-2">
                    <div class="min-w-0 flex-1">
                        <label :for="`line-${i}`" class="sr-only">Item {{ i + 1 }}</label>
                        <select :id="`line-${i}`" v-model="l.item_code" :class="input">
                            <option value="" disabled>Choose an item</option>
                            <option v-for="it in items" :key="it.code" :value="it.code">{{ it.name }} ({{ it.code }})</option>
                        </select>
                        <p v-if="form.errors[`lines.${i}.item_code`]" class="text-sm text-bad">{{ form.errors[`lines.${i}.item_code`] }}</p>
                    </div>
                    <div class="w-24">
                        <label :for="`qty-${i}`" class="sr-only">Quantity {{ i + 1 }}</label>
                        <input :id="`qty-${i}`" v-model="l.quantity" type="number" min="1" :class="input" />
                    </div>
                    <button type="button" class="px-2 py-2 text-sm text-muted underline" @click="form.lines.splice(i, 1)">Remove</button>
                </li>
            </ul>
            <button type="button" class="mt-2 text-sm font-medium text-brand underline" @click="form.lines.push({ item_code: '', quantity: 1 })">+ Add item</button>

            <div class="mt-6 flex flex-wrap items-center gap-3">
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Send for approval</button>
                <span class="text-sm text-muted">The Demo Approver approves it and allocates the Clinical Apps Engineer.</span>
            </div>
        </section>
    </form>
</template>
