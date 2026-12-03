<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import Dashboard from '../Components/Dashboard.vue';

defineProps({
    notifications: { type: Array, default: () => [] },
    today: { type: Array, default: () => [] },
    overdue: { type: Array, default: () => [] },
    followUps: { type: Number, default: 0 },
    digest: { type: Boolean, default: null },
    dashboard: { type: String, default: null },
    crm: { type: Object, default: null },
    sap: { type: Object, default: null },
    period: { type: String, default: '' },
    periods: { type: Array, default: () => [] },
});
const toggleDigest = (on) => router.put('/my-notifications/digest', { on }, { preserveScroll: true });
</script>

<template>
    <Head title="Home" />
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div>
            <h1 class="text-2xl font-semibold">Home</h1>
            <p class="mt-1 text-muted">Your numbers, today's plan and what needs you.</p>
        </div>
        <button v-if="digest !== null" type="button" class="h-8 rounded-lg border border-line px-3 text-sm text-muted" :aria-pressed="digest" title="A summary of your day each morning" @click="toggleDigest(!digest)">
            Daily digest · {{ digest ? 'on' : 'off' }}
        </button>
    </div>
    <p v-if="$page.props.flash?.status" class="mt-3 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ $page.props.flash.status }}</p>

    <Dashboard v-if="dashboard && crm" class="mt-6" :kind="dashboard" :crm="crm" :sap="sap" :period="period" :periods="periods" />

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="rounded-xl border border-line bg-card">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <h2 class="font-semibold">Today</h2>
                <Link href="/activities" class="text-sm text-brand underline">Week view</Link>
            </div>
            <p v-if="today.length === 0" class="p-4 text-muted">Nothing planned today.</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="a in today" :key="a.id">
                    <Link :href="`/activities/${a.id}`" class="flex gap-3 p-4 hover:bg-bg" :class="a.status === 'COMPLETED' ? 'text-muted' : ''">
                        <span class="w-12 shrink-0 font-semibold">{{ a.time }}</span>
                        <span class="min-w-0">
                            <span class="block text-xs tracking-wide text-muted uppercase">{{ a.type }}</span>
                            <span class="block font-medium" :class="a.status === 'COMPLETED' ? 'line-through' : ''">{{ a.subject }}</span>
                            <span class="block text-sm text-muted">{{ a.about }}</span>
                        </span>
                        <span v-if="a.overdue" class="ml-auto h-fit rounded-full bg-bad px-2 py-0.5 text-xs text-white">Overdue</span>
                    </Link>
                </li>
            </ul>
        </section>

        <div class="space-y-6">
            <Link v-if="followUps" href="/follow-ups" class="flex items-center justify-between gap-3 rounded-xl border border-brand bg-card px-4 py-3">
                <span><span class="text-xl font-semibold">{{ followUps }}</span> {{ followUps === 1 ? 'follow-up' : 'follow-ups' }} drafted for you</span>
                <span class="text-brand">Review ›</span>
            </Link>
            <section v-if="overdue.length" class="rounded-xl border border-bad bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold text-bad">Overdue · {{ overdue.length }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="a in overdue" :key="a.id">
                        <Link :href="`/activities/${a.id}`" class="block p-4 hover:bg-bg">
                            <p class="font-medium">{{ a.subject }}</p>
                            <p class="text-sm text-muted">{{ a.type }} · {{ a.date }} · {{ a.about }}</p>
                        </Link>
                    </li>
                </ul>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">
                    For you <span v-if="notifications.length" class="ml-1 rounded-full bg-brand px-2 py-0.5 text-sm text-brand-ink">{{ notifications.length }}</span>
                </h2>
                <p v-if="notifications.length === 0" class="p-4 text-muted">Nothing new.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="n in notifications" :key="n.id">
                        <!-- a plain link: opening marks it read on the server, then goes to what it is about -->
                        <a :href="`/notifications/${n.id}`" class="block p-4 hover:bg-bg">
                            <p class="font-medium">{{ n.title }}</p>
                            <p class="text-sm whitespace-pre-line text-muted">{{ n.body }} · {{ n.at }}</p>
                        </a>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
