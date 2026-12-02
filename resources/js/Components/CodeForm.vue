<script setup>
import { Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    action: { type: String, required: true },
    button: { type: String, default: 'Verify' },
});

const form = useForm({ code: '' });

function submit() {
    form.post(props.action, { onFinish: () => form.reset('code') });
}
</script>

<template>
    <form class="space-y-4" novalidate @submit.prevent="submit">
        <div>
            <label for="code" class="block text-sm font-medium">6-digit code</label>
            <input
                id="code"
                v-model="form.code"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="7"
                required
                autofocus
                class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2 text-center font-mono text-2xl tracking-[0.3em]"
                :aria-invalid="!!form.errors.code"
                aria-describedby="code-error"
            />
            <p v-if="form.errors.code" id="code-error" class="mt-1 text-sm text-bad">{{ form.errors.code }}</p>
        </div>
        <button
            type="submit"
            class="w-full rounded-lg bg-brand px-4 py-2.5 font-semibold text-brand-ink disabled:opacity-60"
            :disabled="form.processing"
        >
            {{ button }}
        </button>
        <Link href="/logout" method="post" as="button" class="w-full text-sm text-muted underline">
            Sign in as someone else
        </Link>
    </form>
</template>
