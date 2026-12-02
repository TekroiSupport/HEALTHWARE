<script setup>
defineProps({ title: { type: String, required: true } });
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-bg px-4 py-10 text-ink">
        <div class="w-full max-w-sm">
            <p class="mb-2 text-sm font-semibold tracking-wide text-brand uppercase">Healthware CRM</p>
            <div class="rounded-2xl border border-line bg-card p-6 shadow-sm">
                <h1 class="text-xl font-semibold">{{ title }}</h1>
                <div class="mt-4">
                    <slot />
                </div>
            </div>
        </div>
    </div>
</template>
