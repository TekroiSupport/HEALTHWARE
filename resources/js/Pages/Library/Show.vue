<script setup>
/**
 * A Library item: its versions, opening and pinning it, keeping it up to date, and sharing it with
 * a doctor who agreed to that channel (docs/SPEC.md section 23.6).
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from '../../Components/Field.vue';
import { field } from '../../field.js';

const props = defineProps({
    item: { type: Object, required: true },
    shares: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
    canShare: { type: Boolean, required: true },
    shared: { type: Object, default: null },
    maxMb: { type: Number, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const i = computed(() => props.item);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';

function pin() {
    router[i.value.pinned ? 'delete' : 'post'](`/library/${i.value.id}/pin`, {}, { preserveScroll: true });
}
function retire(on) {
    if (!on || confirm('Retire this item? No one else will see it, and links shared with doctors stop working.')) {
        router.post(`/library/${i.value.id}/retire`, { retire: on }, { preserveScroll: true });
    }
}

const versionOpen = ref(false);
const vform = useForm({ version: '', notes: '', file: null });
function upload() {
    vform.post(`/library/${i.value.id}/versions`, { forceFormData: true, preserveScroll: true, onSuccess: () => { versionOpen.value = false; vform.reset(); } });
}

// sharing
const search = ref('');
const found = ref([]);
const doctor = ref(null);
const channel = ref('');
let timer;
watch(search, (q) => {
    clearTimeout(timer);
    if (q.trim().length < 2) {
        found.value = [];
        return;
    }
    timer = setTimeout(async () => {
        const r = await fetch(`/library/doctors?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
        found.value = r.ok ? await r.json() : [];
    }, 250);
});
function pick(d) {
    doctor.value = d;
    channel.value = d.whatsapp ? 'whatsapp' : d.email ? 'email' : '';
    search.value = '';
    found.value = [];
}
function share() {
    router.post(`/library/${i.value.id}/share`, { doctor_id: doctor.value?.id ?? null, channel: channel.value }, { preserveScroll: true, onSuccess: () => (doctor.value = null) });
}
async function copy(text) {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        // the message stays on screen to copy by hand
    }
}
</script>

<template>
    <Head :title="i.title" />
    <Link href="/library" class="text-sm text-muted underline">‹ Library</Link>
    <p class="mt-2 text-sm text-muted">{{ i.typeLabel }} · {{ i.version }}<span v-if="i.retired" class="text-bad"> · Retired</span></p>
    <h1 class="text-2xl font-semibold">{{ i.title }}</h1>
    <p class="mt-1 text-muted">{{ [i.principal, i.size, i.languages, `updated ${i.updated}`, `${i.downloads.toLocaleString('en-IN')} ${i.downloads === 1 ? 'download' : 'downloads'}`].filter(Boolean).join(' · ') }}</p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-4 flex flex-wrap gap-2">
        <a v-if="field.online || i.pinned" :href="i.url" target="_blank" rel="noopener" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Open</a>
        <button type="button" class="rounded-lg border px-4 py-2" :class="i.pinned ? 'border-brand bg-chip text-brand' : 'border-line'" :disabled="!field.online" @click="pin">{{ i.pinned ? '★ Pinned offline' : '☆ Pin for offline' }}</button>
        <template v-if="canManage">
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="versionOpen = !versionOpen">New version</button>
            <button v-if="!i.retired" type="button" class="rounded-lg border border-bad px-4 py-2 text-bad" @click="retire(true)">Retire</button>
            <button v-else type="button" class="rounded-lg border border-line px-4 py-2" @click="retire(false)">Bring back</button>
        </template>
    </div>

    <form v-if="versionOpen" class="mt-4 grid max-w-2xl gap-3 rounded-xl border border-line bg-card p-4 sm:grid-cols-2" novalidate @submit.prevent="upload">
        <Field id="v-label" label="Version" :error="vform.errors.version" required hint="Everyone opens the newest version; earlier ones stay listed.">
            <input id="v-label" v-model="vform.version" :class="input" maxlength="20" />
        </Field>
        <Field id="v-file" label="File" :error="vform.errors.file" required :hint="`Up to ${maxMb} MB`">
            <input id="v-file" type="file" :class="input" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.mp4,.mov,.webm,.png,.jpg,.jpeg" @input="vform.file = $event.target.files[0]" />
        </Field>
        <Field id="v-notes" label="What changed" :error="vform.errors.notes" class="sm:col-span-2">
            <input id="v-notes" v-model="vform.notes" :class="input" maxlength="500" />
        </Field>
        <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="vform.processing">Upload</button>
    </form>

    <section v-if="canShare" class="mt-6 max-w-2xl rounded-xl border border-line bg-card p-4">
        <h2 class="font-semibold">Share with a doctor</h2>
        <p class="mt-1 text-sm text-muted">Only to a doctor who agreed to that channel. You send it from your own WhatsApp or email; the link works for a limited time and counts as a download when opened.</p>
        <div v-if="shared" class="mt-3 space-y-2 rounded-lg border border-brand bg-bg p-3 text-sm" role="status">
            <p class="font-medium">Ready to send to {{ shared.doctor }}</p>
            <p class="break-words">{{ shared.message }}</p>
            <div class="flex flex-wrap gap-2">
                <a :href="shared.open" target="_blank" rel="noopener" class="rounded-lg bg-brand px-3 py-1.5 font-medium text-brand-ink">{{ shared.channel === 'whatsapp' ? 'Send on WhatsApp' : 'Send by email' }}</a>
                <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="copy(shared.message)">Copy the message</button>
            </div>
        </div>
        <div class="mt-3 grid gap-3 text-sm">
            <div>
                <label for="share-doctor" class="font-medium">Doctor <span class="text-bad" aria-hidden="true">*</span></label>
                <div v-if="doctor" class="mt-1 flex items-center justify-between gap-2 rounded-lg border border-brand bg-card px-3 py-2">
                    <span>{{ doctor.name }} <span class="text-muted">· {{ doctor.sub }}</span></span>
                    <button type="button" class="text-muted underline" @click="doctor = null">Change</button>
                </div>
                <template v-else>
                    <input id="share-doctor" v-model="search" type="search" :class="input" class="mt-1" placeholder="Type the doctor's name" autocomplete="off" />
                    <ul v-if="found.length" class="mt-1 divide-y divide-line rounded-lg border border-line bg-card" role="listbox">
                        <li v-for="d in found" :key="d.id">
                            <button type="button" class="w-full px-3 py-2 text-left" @click="pick(d)">
                                {{ d.name }} <span class="text-muted">· {{ d.sub }} · {{ d.whatsapp || d.email ? [d.whatsapp ? 'WhatsApp' : '', d.email ? 'email' : ''].filter(Boolean).join(', ') + ' OK' : 'no consent on file' }}</span>
                            </button>
                        </li>
                    </ul>
                </template>
                <p v-if="errors.doctor_id" class="mt-1 text-bad">{{ errors.doctor_id }}</p>
            </div>
            <fieldset v-if="doctor">
                <legend class="font-medium">Send by</legend>
                <div class="mt-1 flex flex-wrap gap-3">
                    <label class="flex items-center gap-2" :class="doctor.whatsapp ? '' : 'text-muted'"><input v-model="channel" type="radio" value="whatsapp" :disabled="!doctor.whatsapp" /> WhatsApp</label>
                    <label class="flex items-center gap-2" :class="doctor.email ? '' : 'text-muted'"><input v-model="channel" type="radio" value="email" :disabled="!doctor.email" /> Email</label>
                </div>
                <p v-if="!doctor.whatsapp && !doctor.email" class="mt-1 text-bad">No consent and contact on file for either. Record the doctor's consent first.</p>
            </fieldset>
            <p v-if="errors.channel || errors.item" class="text-bad">{{ errors.channel ?? errors.item }}</p>
            <button type="button" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="!doctor || !channel || !field.online" @click="share">Make the link</button>
        </div>
    </section>

    <section class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Versions</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="v in i.versions" :key="v.id" class="flex flex-wrap justify-between gap-2 px-4 py-2">
                <span><span class="font-medium">{{ v.version }}</span><span v-if="v.current" class="text-brand"> · current</span> · {{ v.file }} · {{ v.size }}<template v-if="v.notes"> · {{ v.notes }}</template></span>
                <span class="text-muted">{{ v.by }} · {{ v.at }} · <a :href="v.url" target="_blank" rel="noopener" class="text-brand underline">Open</a></span>
            </li>
        </ul>
    </section>

    <section v-if="shares.length" class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">{{ canManage ? 'Shared with doctors' : 'You shared it with' }}</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="(s, n) in shares" :key="n" class="flex flex-wrap justify-between gap-2 px-4 py-2">
                <span>{{ s.doctor }} · {{ s.channel }} · {{ s.version }}<template v-if="canManage"> · by {{ s.by }}</template></span>
                <span class="text-muted">{{ s.at }} · opened {{ s.opened }} {{ s.opened === 1 ? 'time' : 'times' }}<template v-if="s.expired"> · link expired</template></span>
            </li>
        </ul>
    </section>
</template>
