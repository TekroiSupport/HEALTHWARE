<script setup>
/**
 * Admin · Messages (docs/SPEC.md sections 17 and 23.8): the templates HWPL approved for email and
 * WhatsApp, and the log of every message sent with its delivery status.
 */
import { router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AdminFrame from './AdminFrame.vue';

const props = defineProps({
    tab: String, tiles: Array, driver: String, templates: Array, log: Array, counts: Object, filters: Object,
    channels: Object, purposes: Object, statuses: Object,
});
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const blank = () => ({ id: null, code: '', title: '', channel: 'whatsapp', purpose: 'customer', subject: '', body: '', provider_name: '', language: 'en' });
const editing = ref(null);
const form = reactive(blank());
function open(t) {
    Object.assign(form, t ? { id: t.id, code: t.code, title: t.title, channel: t.channel, purpose: t.purpose, subject: t.subject ?? '', body: t.body, provider_name: t.providerName ?? '', language: t.language } : blank());
    editing.value = t ? t.id : 'new';
}
function save() {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    form.id ? router.put(`/admin/messages/templates/${form.id}`, form, opts) : router.post('/admin/messages/templates', form, opts);
}
const approve = (t, on) => router.put(`/admin/messages/templates/${t.id}/approval`, { active: on }, { preserveScroll: true });
const test = (t) => router.post(`/admin/messages/templates/${t.id}/test`, {}, { preserveScroll: true });

const f = reactive({ ...props.filters });
const filter = () => router.get('/admin/messages', Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true, preserveScroll: true });
const shown = ref(null);
const tone = (s) => ({ failed: 'text-bad', queued: 'text-muted', read: 'text-brand', delivered: 'text-brand' })[s] ?? '';
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Messages">
        <p v-if="driver === 'log'" class="mt-4 rounded-lg border border-line bg-chip px-3 py-2 text-sm">
            WhatsApp is not connected yet [D14]: WhatsApp messages are written to the server log, not sent. Emails go out as set on the server.
        </p>

        <section class="mt-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold">Templates</h2>
                <button type="button" class="rounded-lg border border-line px-3 py-1.5 text-sm font-semibold" @click="open(null)">Add template</button>
            </div>
            <p class="mt-1 text-sm text-muted">Only approved templates are sent. Messages to customers also need the doctor's consent for that channel. A WhatsApp template must match the one approved in WhatsApp Business, placeholders in the same order.</p>
            <p v-if="errors.test" class="mt-2 text-sm text-bad" role="alert">{{ errors.test }}</p>

            <form v-if="editing" class="mt-3 grid gap-3 rounded-xl border border-line bg-card p-4 text-sm sm:grid-cols-2" @submit.prevent="save">
                <label class="grid gap-1">Title<input v-model="form.title" class="rounded-lg border border-line bg-card px-2 py-1.5" required /></label>
                <label class="grid gap-1">Code<input v-model="form.code" class="rounded-lg border border-line bg-card px-2 py-1.5" :disabled="!!form.id" placeholder="follow_up_quotation" /><span v-if="errors.code" class="text-bad">{{ errors.code }}</span></label>
                <label class="grid gap-1">Channel
                    <select v-model="form.channel" class="rounded-lg border border-line bg-card px-2 py-1.5" :disabled="!!form.id"><option v-for="(l, k) in channels" :key="k" :value="k">{{ l }}</option></select>
                </label>
                <label class="grid gap-1">For
                    <select v-model="form.purpose" class="rounded-lg border border-line bg-card px-2 py-1.5" :disabled="form.code === 'staff_notification'"><option v-for="(l, k) in purposes" :key="k" :value="k">{{ l }}</option></select>
                    <span v-if="errors.purpose" class="text-bad">{{ errors.purpose }}</span>
                </label>
                <label v-if="form.channel === 'email'" class="grid gap-1 sm:col-span-2">Subject<input v-model="form.subject" class="rounded-lg border border-line bg-card px-2 py-1.5" /><span v-if="errors.subject" class="text-bad">{{ errors.subject }}</span></label>
                <template v-else>
                    <label class="grid gap-1">Name in WhatsApp Business<input v-model="form.provider_name" class="rounded-lg border border-line bg-card px-2 py-1.5" /><span v-if="errors.provider_name" class="text-bad">{{ errors.provider_name }}</span></label>
                    <label class="grid gap-1">Language<input v-model="form.language" class="rounded-lg border border-line bg-card px-2 py-1.5" placeholder="en" /><span v-if="errors.language" class="text-bad">{{ errors.language }}</span></label>
                </template>
                <label class="grid gap-1 sm:col-span-2">Message
                    <textarea v-model="form.body" rows="5" class="rounded-lg border border-line bg-card px-2 py-1.5" placeholder="Dear {{doctor}}, ..." />
                    <span class="text-muted">Placeholders look like {{ '{' + '{doctor}' + '}' }}.</span>
                    <span v-if="errors.body" class="text-bad">{{ errors.body }}</span>
                </label>
                <div class="flex gap-2 sm:col-span-2">
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Save</button>
                    <button type="button" class="rounded-lg px-3 py-2 text-muted underline" @click="editing = null">Cancel</button>
                </div>
            </form>

            <ul class="mt-3 divide-y divide-line rounded-xl border border-line bg-card text-sm">
                <li v-if="!templates.length" class="px-4 py-3 text-muted">No templates yet.</li>
                <li v-for="t in templates" :key="t.id" class="flex flex-wrap items-start gap-3 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ t.title }} <span class="font-normal text-muted">· {{ channels[t.channel] }} · {{ purposes[t.purpose] }}</span></p>
                        <p class="whitespace-pre-line text-muted">{{ t.subject ? t.subject + ' — ' : '' }}{{ t.body }}</p>
                        <p class="text-xs" :class="t.active ? 'text-brand' : 'text-muted'">{{ t.approved ?? 'Not approved: not sent' }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="open(t)">Edit</button>
                        <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="test(t)">Send me a test</button>
                        <button v-if="!t.active" type="button" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" @click="approve(t, true)">Approve</button>
                        <button v-else type="button" class="rounded-lg border border-line px-3 py-1.5 text-bad" @click="approve(t, false)">Switch off</button>
                    </div>
                </li>
            </ul>
        </section>

        <section class="mt-6">
            <h2 class="text-lg font-semibold">Sent</h2>
            <p class="mt-1 text-sm text-muted">Last 30 days: {{ counts.sent }} sent, {{ counts.failed }} failed, {{ counts.queued }} waiting. The latest 200 are below.</p>
            <form class="mt-2 flex flex-wrap gap-2 text-sm" @submit.prevent="filter">
                <select v-model="f.channel" class="rounded-lg border border-line bg-card px-2 py-1.5" aria-label="Channel" @change="filter"><option value="">All channels</option><option v-for="(l, k) in channels" :key="k" :value="k">{{ l }}</option></select>
                <select v-model="f.status" class="rounded-lg border border-line bg-card px-2 py-1.5" aria-label="Status" @change="filter"><option value="">Any status</option><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select>
                <input v-model="f.q" class="w-48 rounded-lg border border-line bg-card px-2 py-1.5" placeholder="Name, number or email" aria-label="Search" />
                <button type="submit" class="rounded-lg border border-line px-3 py-1.5">Search</button>
            </form>
            <div class="mt-2 overflow-x-auto rounded-xl border border-line bg-card">
                <table class="w-full text-left text-sm">
                    <thead class="text-muted"><tr><th class="px-3 py-2 font-medium">When</th><th class="px-3 py-2 font-medium">To</th><th class="px-3 py-2 font-medium">Channel</th><th class="px-3 py-2 font-medium">Template</th><th class="px-3 py-2 font-medium">Status</th></tr></thead>
                    <tbody class="divide-y divide-line">
                        <tr v-if="!log.length"><td colspan="5" class="px-3 py-3 text-muted">Nothing sent yet.</td></tr>
                        <template v-for="m in log" :key="m.id">
                            <tr class="cursor-pointer hover:bg-chip" @click="shown = shown === m.id ? null : m.id">
                                <td class="px-3 py-2 whitespace-nowrap">{{ m.when }}</td>
                                <td class="px-3 py-2">{{ m.to }} <span class="text-muted">· {{ m.kind }} · {{ m.address }}</span></td>
                                <td class="px-3 py-2">{{ m.channel }}</td>
                                <td class="px-3 py-2">{{ m.template }}</td>
                                <td class="px-3 py-2 whitespace-nowrap" :class="tone(m.status)">{{ m.statusLabel }}<span v-if="m.statusAt" class="text-muted"> · {{ m.statusAt }}</span></td>
                            </tr>
                            <tr v-if="shown === m.id"><td colspan="5" class="bg-chip/50 px-3 py-2 whitespace-pre-line">{{ m.body }}<p v-if="m.error" class="mt-1 text-bad">{{ m.error }}</p><p v-if="m.by" class="mt-1 text-muted">Sent by {{ m.by }}</p></td></tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminFrame>
</template>
