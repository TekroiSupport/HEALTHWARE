<script setup>
/**
 * The Library (docs/SPEC.md section 23.6; prototype "Library"). Pinned items are kept on the
 * phone and open without signal.
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import Field from '../../Components/Field.vue';
import { field } from '../../field.js';

const props = defineProps({
    items: { type: Array, required: true },
    total: { type: Number, required: true },
    more: { type: Boolean, required: true },
    chips: { type: Array, required: true },
    filters: { type: Object, required: true },
    pins: { type: Array, required: true },
    visibleCount: { type: Number, required: true },
    principals: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
    options: { type: Object, default: null },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const q = ref(props.filters.q ?? '');
const tones = { PRICE_LIST: 'bg-warn-soft text-warn', DEALER_PRICE_LIST: 'bg-warn-soft text-warn', COMPETITOR_SHEET: 'bg-bad/10 text-bad', CLINICAL_PAPER: 'bg-chip text-brand' };
const plural = (n, one, many) => `${n.toLocaleString('en-IN')} ${n === 1 ? one : many}`;

/** The phone keeps the pinned files (and this page) for working without signal. Plain data only: a service worker cannot take Vue's reactive objects. */
function keep(pins) {
    const sw = navigator.serviceWorker?.controller;
    if (navigator.onLine && sw) {
        sw.postMessage({ type: 'keep-library', pins: pins.map((p) => ({ url: p.url, version: p.version })) });
        sw.postMessage('keep-today');
    }
}
onMounted(() => keep(props.pins));

function go(params) {
    router.get('/library', { ...props.filters, limit: undefined, ...params }, { preserveState: true, preserveScroll: true });
}
function pin(item) {
    router[item.pinned ? 'delete' : 'post'](`/library/${item.id}/pin`, {}, {
        preserveScroll: true,
        onSuccess: () => keep(page.props.pins),
    });
}

// adding an item
const adding = ref(false);
const form = useForm({ type: '', title: '', principal_id: '', product: '', languages: ['EN'], version: 'v1', notes: '', file: null });
function toggleLang(code) {
    form.languages = form.languages.includes(code) ? form.languages.filter((l) => l !== code) : [...form.languages, code];
}
function add() {
    form.transform((d) => ({ ...d, principal_id: d.principal_id || null, product: d.product || null })).post('/library', { forceFormData: true });
}
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
</script>

<template>
    <Head title="Library" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Library</h1>
            <p class="mt-1 text-muted">{{ plural(visibleCount, 'item', 'items') }} for your role · {{ pins.length }} pinned offline</p>
        </div>
        <button v-if="canManage" type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="adding = !adding">Add an item</button>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="!field.online" class="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn" role="status">No signal: pinned items open; the rest need signal.</p>

    <form v-if="adding && options" class="mt-4 grid gap-3 rounded-xl border border-line bg-card p-4 sm:grid-cols-2" novalidate @submit.prevent="add">
        <Field id="lib-type" label="Type" :error="form.errors.type" required>
            <select id="lib-type" v-model="form.type" :class="input">
                <option value="" disabled>Choose</option>
                <option v-for="t in options.types" :key="t.code" :value="t.code">{{ t.label }}</option>
            </select>
        </Field>
        <Field id="lib-title" label="Title" :error="form.errors.title" required>
            <input id="lib-title" v-model="form.title" :class="input" maxlength="150" />
        </Field>
        <Field id="lib-principal" label="Principal" :error="form.errors.principal_id">
            <select id="lib-principal" v-model="form.principal_id" :class="input">
                <option value="">None</option>
                <option v-for="p in principals" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
        </Field>
        <Field id="lib-product" label="Product" :error="form.errors.product">
            <select id="lib-product" v-model="form.product" :class="input">
                <option value="">None</option>
                <option v-for="p in options.products" :key="p.code" :value="p.code">{{ p.label }}</option>
            </select>
        </Field>
        <fieldset class="sm:col-span-2">
            <legend class="text-sm font-medium">Languages <span class="text-bad" aria-hidden="true">*</span></legend>
            <div class="mt-1 flex flex-wrap gap-2">
                <button v-for="l in options.languages" :key="l.code" type="button" class="rounded-full border px-3 py-1 text-sm" :class="chip(form.languages.includes(l.code))" :aria-pressed="form.languages.includes(l.code)" @click="toggleLang(l.code)">{{ l.label }}</button>
            </div>
            <p v-if="form.errors.languages" class="mt-1 text-sm text-bad">{{ form.errors.languages }}</p>
        </fieldset>
        <Field id="lib-version" label="Version" :error="form.errors.version" required>
            <input id="lib-version" v-model="form.version" :class="input" maxlength="20" />
        </Field>
        <Field id="lib-file" label="File" :error="form.errors.file" required :hint="`PDF, Office, video or image, up to ${options.maxMb} MB`">
            <input id="lib-file" type="file" :class="input" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.mp4,.mov,.webm,.png,.jpg,.jpeg" @input="form.file = $event.target.files[0]" />
        </Field>
        <Field id="lib-notes" label="Notes" :error="form.errors.notes" class="sm:col-span-2">
            <input id="lib-notes" v-model="form.notes" :class="input" maxlength="500" />
        </Field>
        <div class="flex gap-2 sm:col-span-2">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="form.processing">Add to the Library</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="adding = false">Cancel</button>
        </div>
    </form>

    <div class="mt-4 flex flex-wrap gap-2">
        <input v-model="q" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2" placeholder="Search titles" aria-label="Search titles" @keyup.enter="go({ q })" />
        <select class="rounded-lg border border-line bg-card px-3 py-2" :value="filters.principal ?? ''" aria-label="Principal" @change="go({ principal: $event.target.value || undefined })">
            <option value="">All principals</option>
            <option v-for="p in principals" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
    </div>
    <div class="mt-3 flex gap-2 overflow-x-auto pb-1">
        <button type="button" class="rounded-full border px-3 py-1 text-sm whitespace-nowrap" :class="chip(!filters.type)" @click="go({ type: undefined })">All</button>
        <button v-for="c in chips" :key="c.code" type="button" class="rounded-full border px-3 py-1 text-sm whitespace-nowrap" :class="chip(filters.type === c.code)" @click="go({ type: c.code })">{{ c.label }} · {{ c.count }}</button>
    </div>

    <p v-if="!items.length" class="mt-6 text-muted">Nothing here{{ filters.q || filters.type || filters.principal ? ' for these filters' : ' yet' }}.</p>
    <ul class="mt-4 space-y-2">
        <li v-for="x in items" :key="x.id" class="flex flex-wrap items-center gap-3 rounded-xl border border-line bg-card p-3" :class="x.retired ? 'opacity-60' : ''">
            <div class="min-w-0 flex-1">
                <p class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="rounded-full px-2 py-0.5" :class="tones[x.type] ?? 'bg-chip'">{{ x.typeLabel }}</span>
                    <span class="text-muted">{{ x.version }}</span>
                    <span v-if="x.retired" class="text-bad">Retired</span>
                </p>
                <Link :href="`/library/${x.id}`" class="mt-1 block font-medium hover:text-brand">{{ x.title }}</Link>
                <p class="text-sm text-muted">{{ [x.principal, x.size, x.languages, x.updated, plural(x.downloads, 'download', 'downloads')].filter(Boolean).join(' · ') }}</p>
            </div>
            <div class="flex shrink-0 gap-2">
                <a v-if="field.online || x.pinned" :href="x.url" target="_blank" rel="noopener" class="rounded-lg border border-brand px-3 py-1.5 text-sm font-medium text-brand">Open</a>
                <span v-else class="rounded-lg border border-line px-3 py-1.5 text-sm text-muted">Needs signal</span>
                <button type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="x.pinned ? 'border-brand bg-chip text-brand' : 'border-line'" :aria-pressed="x.pinned" :disabled="!field.online" @click="pin(x)">
                    {{ x.pinned ? '★ Offline' : '☆ Pin' }}
                </button>
            </div>
        </li>
    </ul>
    <button v-if="more" type="button" class="mt-4 rounded-lg border border-line bg-card px-4 py-2" @click="go({ limit: filters.limit + 30 })">Show more · {{ items.length }} of {{ total }}</button>
    <p class="mt-6 text-xs text-muted">Pinned items open without signal · price lists depend on your role and are never shared.</p>
</template>
