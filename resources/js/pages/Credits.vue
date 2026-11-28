<script setup lang="ts">
import { Head, useForm, usePoll } from '@inertiajs/vue3';
import { watch } from 'vue';
import { formatUsd } from '@/lib/money';

type Credits = { balance: string; reserved: string; available: string };
type CreditActivityEntry = {
    id: number;
    label: string;
    amount: string;
    sign: string;
    balance_after: string;
    reserved_after: string;
    prompt: string | null;
    created_at: string | null;
};
type CreditActivity = { data: CreditActivityEntry[] };

const props = defineProps<{
    credits: Credits;
    creditActivity: CreditActivity;
    hasActiveGenerations: boolean;
}>();

const topUp = useForm({ amount: 5, idempotency_key: '' });

function addDemoCredits(amount: number): void {
    topUp.amount = amount;
    topUp.idempotency_key = crypto.randomUUID();
    topUp.post('/credits/demo-top-up', { preserveScroll: true });
}

const { start, stop } = usePoll(
    3000,
    { only: ['credits', 'creditActivity', 'hasActiveGenerations'] },
    { autoStart: false },
);

watch(
    () => props.hasActiveGenerations,
    (active) => (active ? start() : stop()),
    { immediate: true },
);

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Credits', href: '/credits' }],
    },
});
</script>

<template>
    <Head title="Credits & billing" />

    <main class="mx-auto flex w-full max-w-6xl flex-col gap-8 p-4 md:p-8">
        <header>
            <p class="text-sm font-medium uppercase tracking-[0.18em] text-primary">Account</p>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight">Credits &amp; billing</h1>
            <p class="mt-2 max-w-2xl text-sm text-muted-foreground">
                Review your balance and credit activity. Generation estimates are reserved while work is in progress; successful generations are charged at exact usage plus 25%.
            </p>
        </header>

        <section class="grid gap-4 sm:grid-cols-3">
            <article class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="text-sm text-muted-foreground">Available credits</p>
                <p class="mt-2 text-2xl font-semibold">{{ formatUsd(credits.available) }}</p>
            </article>
            <article class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="text-sm text-muted-foreground">Reserved for active generations</p>
                <p class="mt-2 text-2xl font-semibold">{{ formatUsd(credits.reserved) }}</p>
            </article>
            <article class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="text-sm text-muted-foreground">Settled balance</p>
                <p class="mt-2 text-2xl font-semibold">{{ formatUsd(credits.balance) }}</p>
            </article>
        </section>

        <section class="rounded-xl border border-border bg-card p-5 shadow-sm">
            <div>
                <h2 class="text-sm font-semibold">Add demo credits</h2>
                <p class="mt-1 text-sm text-muted-foreground">These are assessment credits only. No payment is collected.</p>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
                <button
                    v-for="amount in [1, 5, 10]"
                    :key="amount"
                    type="button"
                    :disabled="topUp.processing"
                    class="h-10 rounded-md border border-border px-4 text-sm font-medium hover:bg-accent disabled:opacity-50"
                    @click="addDemoCredits(amount)"
                >
                    {{ topUp.processing ? 'Adding…' : `Add $${amount}` }}
                </button>
            </div>
        </section>

        <section class="rounded-xl border border-border bg-card p-5 shadow-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <div>
                    <h2 class="text-sm font-semibold">Credit activity</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Balance and reservation changes are recorded once in your ledger.</p>
                </div>
                <span class="text-xs text-muted-foreground">Latest 20 entries</span>
            </div>

            <div v-if="creditActivity.data.length" class="mt-5 divide-y divide-border">
                <article
                    v-for="entry in creditActivity.data"
                    :key="entry.id"
                    class="flex flex-wrap items-center justify-between gap-3 py-4 first:pt-0 last:pb-0"
                >
                    <div class="min-w-0">
                        <p class="text-sm font-medium">{{ entry.label }}</p>
                        <p v-if="entry.prompt" class="mt-1 max-w-2xl truncate text-xs text-muted-foreground">{{ entry.prompt }}</p>
                        <p class="mt-1 text-xs text-muted-foreground">Balance {{ formatUsd(entry.balance_after) }} · {{ formatUsd(entry.reserved_after) }} reserved</p>
                        <time v-if="entry.created_at" class="mt-1 block text-xs text-muted-foreground">{{ new Date(entry.created_at).toLocaleString() }}</time>
                    </div>
                    <p class="shrink-0 text-sm font-semibold">{{ entry.sign }}{{ formatUsd(entry.amount) }}</p>
                </article>
            </div>
            <p v-else class="mt-5 text-sm text-muted-foreground">No credit activity yet. Demo top-ups and generation reservations will appear here.</p>
        </section>
    </main>
</template>
