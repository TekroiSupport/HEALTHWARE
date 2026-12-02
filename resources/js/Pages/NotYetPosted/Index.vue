<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    items: { type: Array, required: true },
    show: { type: String, required: true },
    canRepost: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const failed = computed(() => props.items.filter((i) => i.status === 'failed').length);

function repost(item) {
    router.post(`/not-yet-posted/${item.id}/repost`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Not yet posted" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Not yet posted</h1>
            <p class="mt-1 text-muted">
                Changes on their way to SAP. Failed ones show SAP's own message: fix the data, then
                {{ canRepost ? 'post it again.' : 'ask Sales Support to post it again.' }}
            </p>
        </div>
        <nav class="flex gap-1 rounded-lg bg-chip p-1 text-sm" aria-label="Show">
            <Link
                href="/not-yet-posted"
                class="rounded-md px-3 py-1.5"
                :class="show === 'open' ? 'bg-card font-semibold shadow-sm' : ''"
                :aria-current="show === 'open' ? 'page' : undefined"
            >
                Waiting and failed
            </Link>
            <Link
                href="/not-yet-posted?show=posted"
                class="rounded-md px-3 py-1.5"
                :class="show === 'posted' ? 'bg-card font-semibold shadow-sm' : ''"
                :aria-current="show === 'posted' ? 'page' : undefined"
            >
                Recently posted
            </Link>
        </nav>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="show === 'open' && failed" class="mt-4 text-sm font-medium text-bad">{{ failed }} failed</p>

    <div v-if="items.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">
        {{ show === 'open' ? 'Everything has reached SAP.' : 'Nothing posted yet.' }}
    </div>

    <ul v-else class="mt-4 space-y-3">
        <li v-for="item in items" :key="item.id" class="rounded-xl border bg-card p-4" :class="item.status === 'failed' ? 'border-bad' : 'border-line'">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p class="font-semibold">{{ item.what }} <span class="font-normal text-muted">· {{ item.record }}</span></p>
                    <p class="text-sm text-muted">
                        {{ item.by ?? 'System' }} · queued {{ item.queuedAt }}
                        <template v-if="item.postedAt"> · posted {{ item.postedAt }} · No. {{ item.docNum ?? '—' }}</template>
                    </p>
                </div>
                <span
                    class="rounded-full px-2.5 py-0.5 text-sm font-medium"
                    :class="item.status === 'failed' ? 'bg-bad text-white' : item.status === 'posted' ? 'bg-chip text-brand' : 'bg-chip'"
                >
                    {{ item.statusLabel }}
                </span>
            </div>
            <p v-if="item.error" class="mt-2 rounded-lg bg-bg px-3 py-2 font-mono text-sm break-words">{{ item.error }}</p>
            <p v-if="item.status !== 'posted' && item.status !== 'failed' && item.nextAttemptAt" class="mt-2 text-sm text-muted">
                Trying again at {{ item.nextAttemptAt }} (attempt {{ item.attempts }} of 3 done).
            </p>
            <button
                v-if="canRepost && item.status === 'failed'"
                type="button"
                class="mt-3 rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink"
                @click="repost(item)"
            >
                Post again
            </button>
        </li>
    </ul>
</template>
