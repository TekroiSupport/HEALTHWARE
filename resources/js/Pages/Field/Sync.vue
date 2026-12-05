<script setup>
/**
 * The sync queue (prototype "Sync"): what was done on the phone, in the order it was done, and
 * where each change stands. A conflict or a failure waits for the user; nothing is dropped silently.
 */
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, onMounted, reactive } from 'vue';
import { field, resolve, sync, useField } from '../../field.js';

const page = usePage();
useField(page.props.auth?.user?.id ?? null);
onMounted(() => sync());

const items = computed(() => [...field.queue].reverse());
/** a lead saved despite a possible duplicate needs a reason, as on the Leads page */
const reasons = reactive({});
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false }) : '');
const states = {
    waiting: ['Waiting to sync', 'bg-chip'],
    synced: ['Synced', 'bg-brand text-brand-ink'],
    conflict: ['Conflict', 'bg-bad text-white'],
    failed: ['Not saved', 'bg-bad text-white'],
};
</script>

<template>
    <Head title="Sync" />
    <div class="mx-auto max-w-2xl">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold">Sync</h1>
                <p class="mt-1 text-sm text-muted">
                    <template v-if="!field.online">No signal: changes are sent when the phone is back online.</template>
                    <template v-else-if="field.lastSync">Last sync {{ when(field.lastSync) }}</template>
                </p>
            </div>
            <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="!field.online || field.syncing" @click="sync()">
                {{ field.syncing ? 'Sending…' : 'Sync now' }}
            </button>
        </div>

        <p v-if="field.signInNeeded" class="mt-4 rounded-lg bg-bad/10 px-3 py-2 text-sm text-bad" role="alert">
            Your session has ended. <a href="/login" class="font-medium underline">Sign in</a> to send these changes. They stay on this phone until then.
        </p>

        <div v-if="!items.length" class="mt-6 rounded-xl border border-line bg-card p-6 text-center">
            <p class="font-semibold">Everything is synced</p>
            <p class="mt-1 text-sm text-muted">What you do without signal appears here in the order you did it.</p>
        </div>

        <ul v-else class="mt-6 space-y-3">
            <li v-for="q in items" :key="q.id" class="rounded-xl border bg-card p-4" :class="q.state === 'conflict' || q.state === 'failed' ? 'border-bad' : 'border-line'">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium">{{ q.label }}</p>
                        <p class="text-sm text-muted">Done on the phone {{ when(q.madeAt) }}<template v-if="q.syncedAt"> · synced {{ when(q.syncedAt) }}</template></p>
                    </div>
                    <span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="states[q.state][1]">{{ states[q.state][0] }}</span>
                </div>
                <p v-if="q.message && q.state !== 'synced'" class="mt-2 text-sm">{{ q.message }}</p>
                <p v-else-if="q.message" class="mt-1 text-sm text-muted">{{ q.message }} <a v-if="q.leadId" :href="`/leads/${q.leadId}`" class="text-brand underline">Open the lead</a></p>
                <template v-if="q.state === 'conflict' && q.needsReason">
                    <ul class="mt-2 space-y-1 rounded-lg bg-bg p-2 text-sm">
                        <li v-for="(m, i) in q.matches" :key="i"><span class="font-medium">{{ m.name }}</span> <span class="text-muted">· {{ m.detail }}</span></li>
                    </ul>
                    <form class="mt-3 grid gap-2 text-sm" @submit.prevent="reasons[q.id]?.trim() && resolve(q, 'keep', { duplicate_reason: reasons[q.id].trim() })">
                        <label :for="`why-${q.id}`" class="font-medium">Not the same? Say why, and it is saved</label>
                        <input :id="`why-${q.id}`" v-model="reasons[q.id]" maxlength="250" class="rounded-lg border border-line bg-card px-3 py-2" placeholder="e.g. a different doctor at the same hospital" />
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="rounded-lg bg-brand px-3 py-1.5 font-medium text-brand-ink" :disabled="!reasons[q.id]?.trim()">Save anyway</button>
                            <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="resolve(q, 'discard')">Discard mine</button>
                        </div>
                    </form>
                </template>
                <div v-else-if="q.state === 'conflict'" class="mt-3 flex flex-wrap gap-2 text-sm">
                    <button v-if="q.canKeepMine" type="button" class="rounded-lg bg-brand px-3 py-1.5 font-medium text-brand-ink" @click="resolve(q, 'keep')">Keep mine as a separate activity</button>
                    <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="resolve(q, 'discard')">{{ q.canKeepMine ? 'Discard mine' : 'OK, discard mine' }}</button>
                </div>
                <div v-else-if="q.state === 'failed'" class="mt-3 flex flex-wrap gap-2 text-sm">
                    <button type="button" class="rounded-lg border border-brand px-3 py-1.5 font-medium text-brand" @click="resolve(q, 'retry')">Try again</button>
                    <Link v-if="q.activityId || q.payload.activity_id" :href="`/activities/${q.activityId || q.payload.activity_id}`" class="rounded-lg border border-line px-3 py-1.5">Open the activity</Link>
                    <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="resolve(q, 'discard')">Discard</button>
                </div>
            </li>
        </ul>
        <p class="mt-4 text-xs text-muted">Changes are sent one at a time, oldest first. Nothing is lost if the app closes while sending.</p>
    </div>
</template>
