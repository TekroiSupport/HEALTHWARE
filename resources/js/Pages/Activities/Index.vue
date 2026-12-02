<script setup>
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    days: { type: Array, required: true },
    overdue: { type: Array, required: true },
    week: { type: Object, required: true },
    who: { type: String, required: true },
    canSeeTeam: { type: Boolean, required: true },
    planned: { type: Number, required: true },
    done: { type: Number, required: true },
});

function go(params) {
    router.get('/activities', { week: props.week.start, who: props.who === 'team' ? 'team' : undefined, ...params }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Activities" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Activities</h1>
            <p class="mt-1 text-muted">{{ week.label }} · {{ planned }} planned · {{ done }} done · plan new ones from a lead, opportunity, account or doctor</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <nav v-if="canSeeTeam" class="flex gap-1 rounded-lg bg-chip p-1" aria-label="Whose">
                <button type="button" class="rounded-md px-3 py-1.5" :class="who === 'mine' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="who === 'mine'" @click="go({ who: undefined })">Mine</button>
                <button type="button" class="rounded-md px-3 py-1.5" :class="who === 'team' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="who === 'team'" @click="go({ who: 'team' })">Team</button>
            </nav>
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go({ week: week.prev })">‹ Previous week</button>
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go({ week: undefined })">This week</button>
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go({ week: week.next })">Next week ›</button>
        </div>
    </div>

    <section v-if="overdue.length" class="mt-6 rounded-xl border border-bad bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold text-bad">Overdue · {{ overdue.length }}</h2>
        <ul class="divide-y divide-line">
            <li v-for="a in overdue" :key="a.id">
                <Link :href="`/activities/${a.id}`" class="flex justify-between gap-3 p-3 text-sm hover:bg-bg">
                    <span><span class="font-medium">{{ a.subject }}</span> <span class="text-muted">· {{ a.about }}</span></span>
                    <span class="whitespace-nowrap text-muted">{{ a.date }} {{ a.time }}</span>
                </Link>
            </li>
        </ul>
    </section>

    <div class="mt-6 grid gap-3 md:grid-cols-7">
        <section v-for="d in days" :key="d.date" class="rounded-xl border bg-card md:min-h-32" :class="d.today ? 'border-brand' : 'border-line'">
            <h2 class="border-b border-line px-3 py-2 text-sm font-semibold" :class="d.today ? 'text-brand' : ''">{{ d.label }}<span v-if="d.today" class="font-normal"> · today</span></h2>
            <ul class="space-y-1 p-2">
                <li v-for="a in d.items" :key="a.id">
                    <Link
                        :href="`/activities/${a.id}`"
                        class="block rounded-lg px-2 py-1.5 text-sm hover:bg-bg"
                        :class="a.status === 'COMPLETED' ? 'text-muted line-through decoration-1' : a.overdue ? 'bg-bad/10' : 'bg-chip'"
                    >
                        <span class="font-medium no-underline">{{ a.time }}</span> {{ a.subject }}
                        <span class="block text-xs text-muted no-underline">{{ a.type }}<template v-if="who === 'team'"> · {{ a.owner }}</template></span>
                    </Link>
                </li>
                <li v-if="d.items.length === 0" class="px-2 py-1 text-xs text-muted">Nothing</li>
            </ul>
        </section>
    </div>
</template>
