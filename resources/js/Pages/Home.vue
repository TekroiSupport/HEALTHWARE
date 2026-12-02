<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({ notifications: { type: Array, default: () => [] } });
</script>

<template>
    <Head title="Home" />
    <h1 class="text-2xl font-semibold">Home</h1>
    <p class="mt-2 text-muted">The dashboard for your role arrives with the reports module.</p>

    <section class="mt-6 max-w-2xl rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">
            For you <span v-if="notifications.length" class="ml-1 rounded-full bg-brand px-2 py-0.5 text-sm text-brand-ink">{{ notifications.length }}</span>
        </h2>
        <p v-if="notifications.length === 0" class="p-4 text-muted">Nothing new.</p>
        <ul v-else class="divide-y divide-line">
            <li v-for="n in notifications" :key="n.id">
                <!-- a plain link: opening marks it read on the server, then goes to the lead -->
                <a :href="`/notifications/${n.id}`" class="block p-4 hover:bg-bg">
                    <p class="font-medium">{{ n.title }}</p>
                    <p class="text-sm text-muted">{{ n.body }} · {{ n.at }}</p>
                </a>
            </li>
        </ul>
    </section>
</template>
