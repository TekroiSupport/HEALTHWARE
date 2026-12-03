<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthCard from '../../Layouts/AuthCard.vue';

const form = useForm({ email: '', password: '' });

function submit() {
    form.post('/login', { onFinish: () => form.reset('password') });
}
</script>

<template>
    <Head title="Sign in" />
    <AuthCard title="Sign in">
        <form class="space-y-4" novalidate @submit.prevent="submit">
            <div>
                <label for="email" class="block text-sm font-medium">Email</label>
                <input
                    id="email"
                    v-model="form.email"
                    type="email"
                    autocomplete="username"
                    required
                    autofocus
                    class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2"
                    :aria-invalid="!!form.errors.email"
                    aria-describedby="email-error"
                />
                <p v-if="form.errors.email" id="email-error" class="mt-1 text-sm text-bad">{{ form.errors.email }}</p>
            </div>
            <div>
                <label for="password" class="block text-sm font-medium">Password</label>
                <input
                    id="password"
                    v-model="form.password"
                    type="password"
                    autocomplete="current-password"
                    required
                    class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2"
                />
                <p v-if="form.errors.password" class="mt-1 text-sm text-bad">{{ form.errors.password }}</p>
            </div>
            <button
                type="submit"
                class="w-full rounded-lg bg-brand px-4 py-2.5 font-semibold text-brand-ink disabled:opacity-60"
                :disabled="form.processing"
            >
                Continue
            </button>
            <p class="text-sm text-muted">Dealers: <Link href="/dealer/login" class="underline">sign in here</Link>.</p>
        </form>
    </AuthCard>
</template>
