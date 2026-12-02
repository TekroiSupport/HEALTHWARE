<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AuthCard from '../../Layouts/AuthCard.vue';

defineProps({ mobile: { type: String, required: true } });

const page = usePage();
const status = computed(() => page.props.flash?.status);
const form = useForm({ code: '' });
const resend = useForm({});

function submit() {
    form.post('/verify', { onFinish: () => form.reset('code') });
}

function sendAgain() {
    resend.post('/verify/resend', { preserveScroll: true });
}
</script>

<template>
    <Head title="Enter code" />
    <AuthCard title="Enter the code">
        <p class="mb-4 text-sm text-muted">
            We sent a 6-digit code by SMS to <span class="font-medium whitespace-nowrap text-ink">{{ mobile }}</span>. It is valid for 5 minutes.
        </p>
        <p v-if="status" class="mb-3 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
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
                    :aria-invalid="!!(form.errors.code || resend.errors.code)"
                    aria-describedby="code-error"
                />
                <p v-if="form.errors.code || resend.errors.code" id="code-error" class="mt-1 text-sm text-bad">
                    {{ form.errors.code || resend.errors.code }}
                </p>
            </div>
            <button
                type="submit"
                class="w-full rounded-lg bg-brand px-4 py-2.5 font-semibold text-brand-ink disabled:opacity-60"
                :disabled="form.processing"
            >
                Sign in
            </button>
        </form>
        <div class="mt-4 flex items-center justify-between text-sm">
            <button type="button" class="text-brand underline disabled:opacity-60" :disabled="resend.processing" @click="sendAgain">
                Send a new code
            </button>
            <Link href="/logout" method="post" as="button" class="text-muted underline">Use another account</Link>
        </div>
    </AuthCard>
</template>
