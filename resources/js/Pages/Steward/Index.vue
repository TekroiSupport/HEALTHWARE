<script setup>
/**
 * The steward queue (docs/SPEC.md section 23.5; prototype Universe "Steward queue"): possible
 * duplicate hospitals and doctors. Merge keeps one and moves everything linked to the other onto
 * it; "Different" stops the pair being offered again.
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

defineProps({ kind: String, total: Number, pairs: Array, recent: Array });
const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const choosing = ref(null);
const keep = ref(null);
const reason = ref('');
const busy = ref(false);
const key = (p) => `${p.a.id}:${p.b.id}`;
function start(p) {
    choosing.value = key(p);
    keep.value = p.a.id;
    reason.value = '';
}
function merge(kind, p) {
    const kept = keep.value;
    const merged = kept === p.a.id ? p.b.id : p.a.id;
    busy.value = true;
    router.post('/universe/steward/merge', { kind, kept, merged, reason: reason.value }, { preserveScroll: true, onSuccess: () => (choosing.value = null), onFinish: () => (busy.value = false) });
}
const different = (kind, p) => router.post('/universe/steward/different', { kind, a: p.a.id, b: p.b.id }, { preserveScroll: true });
</script>

<template>
    <Head title="Steward queue" />
    <Link href="/universe" class="text-sm text-brand underline">‹ Universe</Link>
    <h1 class="mt-2 text-2xl font-semibold">Steward queue</h1>
    <p class="mt-1 text-muted">Possible duplicates. Merging keeps one record and moves everything linked to the other onto it (opportunities, activities, doctors, consents, demos, tenders); its empty details are filled from the other. Every merge is in the audit log.</p>
    <nav class="mt-4 flex gap-1 border-b border-line text-sm" aria-label="Kind">
        <Link href="/universe/steward" class="border-b-2 px-3 py-2" :class="kind === 'account' ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted'">Hospitals</Link>
        <Link href="/universe/steward?kind=doctor" class="border-b-2 px-3 py-2" :class="kind === 'doctor' ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted'">Doctors</Link>
    </nav>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="errors.merge" class="mt-4 rounded-lg border border-bad px-3 py-2 text-sm text-bad" role="alert">{{ errors.merge }}</p>
    <p class="mt-4 text-sm font-medium">{{ total === 0 ? 'No possible duplicates.' : (total === 1 ? '1 possible duplicate' : `${total} possible duplicates`) }}<span v-if="total > pairs.length" class="font-normal text-muted"> · the first {{ pairs.length }} shown</span></p>

    <ul class="mt-3 space-y-3">
        <li v-for="p in pairs" :key="key(p)" class="rounded-xl border border-line bg-card p-4 text-sm">
            <p class="text-xs text-muted">Match: {{ p.reasons.join(' · ') }}</p>
            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                <label v-for="r in [p.a, p.b]" :key="r.id" class="block rounded-lg border p-3" :class="choosing === key(p) && keep === r.id ? 'border-brand bg-chip/40' : 'border-line'">
                    <span class="flex items-start gap-2">
                        <input v-if="choosing === key(p)" v-model="keep" type="radio" :value="r.id" class="mt-1" :aria-label="`Keep ${r.name}`" />
                        <span class="min-w-0">
                            <Link :href="r.href" class="font-semibold text-brand underline">{{ r.name }}</Link>
                            <span v-for="(l, i) in r.lines" :key="i" class="block break-words text-muted">{{ l }}</span>
                        </span>
                    </span>
                </label>
            </div>
            <div v-if="choosing === key(p)" class="mt-3 grid gap-2">
                <p class="font-medium">Keep the one ticked; the other is merged into it.</p>
                <input v-model="reason" maxlength="250" class="rounded-lg border border-line bg-card px-2 py-1.5" placeholder="Note (optional), e.g. same hospital, old name" aria-label="Note" />
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="busy" @click="merge(kind, p)">Merge · keep history</button>
                    <button type="button" class="rounded-lg px-3 py-2 text-muted underline" @click="choosing = null">Cancel</button>
                </div>
            </div>
            <div v-else class="mt-3 flex flex-wrap gap-2">
                <button type="button" class="rounded-lg border border-line px-3 py-1.5 font-medium" @click="start(p)">Merge…</button>
                <button type="button" class="rounded-lg px-3 py-1.5 text-muted underline" @click="different(kind, p)">Different</button>
            </div>
        </li>
    </ul>

    <template v-if="recent.length">
        <h2 class="mt-6 text-lg font-semibold">Recent merges</h2>
        <ul class="mt-2 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="(m, i) in recent" :key="i" class="px-4 py-2">{{ m.merged }} → <Link :href="(kind === 'account' ? '/accounts/' : '/doctors/') + m.keptId" class="text-brand underline">kept record</Link> <span class="text-muted">· {{ m.by }} · {{ m.at }}</span></li>
        </ul>
    </template>
</template>
