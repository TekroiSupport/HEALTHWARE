<script setup>
/**
 * Follow-ups (docs/SPEC.md section 14): drafts made overnight for quiet leads and opportunities.
 * The owner edits, then sends or plans each one, or dismisses it with a reason. Nothing is sent
 * without them.
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({ view: String, manages: Boolean, drafts: Array, pendingTeam: Number, defaultNext: String, today: String });
const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const forms = reactive({});
const busy = ref(null);
const dismissing = ref(null);
const why = ref(null);
watch(() => props.drafts, (ds) => {
    for (const d of ds) {
        if (!forms[d.id]) forms[d.id] = { subject: d.subject, message: d.message, when: ['call', 'meeting'].includes(d.kind) ? props.today : props.defaultNext, dismiss_reason: '' };
    }
}, { immediate: true });
const pending = computed(() => props.drafts.filter((d) => d.status === 'pending'));
const done = computed(() => props.drafts.filter((d) => d.status !== 'pending'));

function action(d) {
    if (d.kind === 'call') return 'Plan the call';
    if (d.kind === 'meeting') return 'Plan the meeting';
    if (d.sendsFromHealthware) return 'Send';
    return d.kind === 'whatsapp' ? 'Open in my WhatsApp' : 'Open in my email';
}
function send(d) {
    busy.value = d.id;
    const f = forms[d.id];
    router.post(`/follow-ups/${d.id}/send`, { subject: f.subject, message: f.message, when: f.when }, {
        preserveScroll: true,
        onSuccess: (p) => { if (p.props.flash?.open) window.location.href = p.props.flash.open; },
        onFinish: () => (busy.value = null),
    });
}
function dismiss(d) {
    busy.value = d.id;
    router.post(`/follow-ups/${d.id}/dismiss`, { dismiss_reason: forms[d.id].dismiss_reason }, { preserveScroll: true, onSuccess: () => (dismissing.value = null), onFinish: () => (busy.value = null) });
}
const err = (d, key) => (busy.value === null && errors.value[key] && lastId.value === d.id ? errors.value[key] : null);
const lastId = ref(null);
watch(busy, (v) => { if (v !== null) lastId.value = v; });
</script>

<template>
    <Head title="Follow-ups" />
    <div class="flex flex-wrap items-end justify-between gap-2">
        <div>
            <h1 class="text-2xl font-semibold">Follow-ups</h1>
            <p class="mt-1 text-muted">Drafted overnight for leads and opportunities with no contact for a while. Nothing is sent until you choose.</p>
        </div>
        <nav v-if="manages" class="flex gap-1 text-sm" aria-label="Whose">
            <Link href="/follow-ups" class="rounded-lg px-3 py-1.5" :class="view === 'mine' ? 'bg-chip font-semibold text-brand' : 'text-muted'">Mine</Link>
            <Link href="/follow-ups?view=team" class="rounded-lg px-3 py-1.5" :class="view === 'team' ? 'bg-chip font-semibold text-brand' : 'text-muted'">Team<span v-if="pendingTeam"> · {{ pendingTeam }}</span></Link>
        </nav>
    </div>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <template v-if="view === 'team'">
        <p v-if="!drafts.length" class="mt-4 text-sm text-muted">Nothing waiting in your team.</p>
        <ul v-else class="mt-4 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="d in drafts" :key="d.id" class="px-4 py-3">
                <p class="font-medium"><Link :href="d.href" class="text-brand underline">{{ d.about }}</Link></p>
                <p class="text-muted">{{ d.owner }} · {{ d.kindLabel }} · drafted {{ d.drafted }} · {{ d.daysQuiet }} days without contact<span v-if="d.escalated" class="text-bad"> · overdue</span></p>
            </li>
        </ul>
    </template>

    <template v-else>
        <p v-if="!pending.length" class="mt-4 text-sm text-muted">No follow-ups waiting. New ones are drafted each night.</p>
        <article v-for="d in pending" :key="d.id" class="mt-4 rounded-xl border border-line bg-card p-4 text-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="min-w-0">
                    <p class="font-medium"><Link :href="d.href" class="text-brand underline">{{ d.about }}</Link></p>
                    <p class="text-muted">{{ d.kindLabel }}<template v-if="d.to"> to {{ d.to }}</template> · {{ d.daysQuiet }} days without contact</p>
                </div>
                <span class="rounded-full bg-chip px-2 py-0.5 text-xs" :title="d.byAi ? 'Written by AI from the facts below. Check it before sending.' : 'Written from a standard text.'">{{ d.byAi ? 'AI draft' : 'Standard draft' }}</span>
            </div>
            <form class="mt-3 grid gap-2" @submit.prevent="send(d)">
                <label v-if="d.kind !== 'whatsapp'" class="grid gap-1">{{ ['call', 'meeting'].includes(d.kind) ? 'What to do' : 'Subject' }}
                    <input v-model="forms[d.id].subject" maxlength="150" class="rounded-lg border border-line bg-card px-2 py-1.5" />
                </label>
                <label class="grid gap-1">{{ ['call', 'meeting'].includes(d.kind) ? 'Talking points' : 'Message' }}
                    <textarea v-model="forms[d.id].message" :rows="d.kind === 'email' ? 7 : 4" maxlength="2000" class="rounded-lg border border-line bg-card px-2 py-1.5" />
                    <span v-if="err(d, 'message')" class="text-bad" role="alert">{{ err(d, 'message') }}</span>
                    <span v-if="err(d, 'channel')" class="text-bad" role="alert">{{ err(d, 'channel') }}</span>
                    <span v-if="err(d, 'template')" class="text-bad" role="alert">{{ err(d, 'template') }}</span>
                    <span v-if="err(d, 'draft')" class="text-bad" role="alert">{{ err(d, 'draft') }}</span>
                </label>
                <label class="grid w-56 gap-1">{{ ['call', 'meeting'].includes(d.kind) ? 'On' : 'Next follow-up on' }}
                    <input v-model="forms[d.id].when" type="date" :min="today" class="rounded-lg border border-line bg-card px-2 py-1.5" />
                    <span v-if="err(d, 'when')" class="text-bad" role="alert">{{ err(d, 'when') }}</span>
                </label>
                <p v-if="['whatsapp', 'email'].includes(d.kind) && !d.sendsFromHealthware" class="text-muted">It opens in your own {{ d.kind === 'whatsapp' ? 'WhatsApp' : 'email' }}, ready to send; the CRM logs it.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="busy === d.id">{{ action(d) }}</button>
                    <button type="button" class="rounded-lg px-3 py-2 text-muted underline" @click="dismissing = dismissing === d.id ? null : d.id">Not needed</button>
                    <button type="button" class="rounded-lg px-3 py-2 text-muted underline" :aria-expanded="why === d.id" @click="why = why === d.id ? null : d.id">Why this draft</button>
                </div>
            </form>
            <form v-if="dismissing === d.id" class="mt-2 flex flex-wrap items-end gap-2" @submit.prevent="dismiss(d)">
                <label class="grid min-w-0 flex-1 gap-1">Why is it not needed?
                    <input v-model="forms[d.id].dismiss_reason" maxlength="250" class="rounded-lg border border-line bg-card px-2 py-1.5" placeholder="e.g. Spoke on the phone yesterday" />
                    <span v-if="err(d, 'dismiss_reason')" class="text-bad" role="alert">{{ err(d, 'dismiss_reason') }}</span>
                </label>
                <button type="submit" class="rounded-lg border border-line px-3 py-2" :disabled="busy === d.id">Dismiss</button>
            </form>
            <dl v-if="why === d.id" class="mt-3 grid grid-cols-[minmax(0,10rem)_1fr] gap-x-3 gap-y-1 rounded-lg bg-chip/60 p-3">
                <template v-for="(v, k) in d.facts" :key="k"><dt class="text-muted">{{ k }}</dt><dd class="min-w-0 break-words">{{ v }}</dd></template>
            </dl>
        </article>

        <template v-if="done.length">
            <h2 class="mt-6 text-lg font-semibold">Last 14 days</h2>
            <ul class="mt-2 divide-y divide-line rounded-xl border border-line bg-card text-sm">
                <li v-for="d in done" :key="d.id" class="px-4 py-2.5">
                    <p><Link :href="d.href" class="text-brand underline">{{ d.about }}</Link></p>
                    <p class="text-muted">{{ d.kindLabel }} · {{ d.status === 'sent' ? (['call', 'meeting'].includes(d.kind) ? 'planned' : 'sent') : 'dismissed: ' + d.dismissReason }} · {{ d.decided }}</p>
                </li>
            </ul>
        </template>
    </template>
</template>
