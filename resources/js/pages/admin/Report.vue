<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { formatUsdDetailed } from '@/lib/money';

type ReportRow = {
    completed_date: string;
    user_id: number;
    user_name: string;
    user_email: string;
    user_charges: string;
    provider_costs: string;
    profit: string;
};

type PageLink = { url: string | null; label: string; active: boolean };
type ReportPagination = {
    data: ReportRow[];
    links: {
        first: string | null;
        last: string | null;
        prev: string | null;
        next: string | null;
    };
    meta: {
        current_page: number;
        from: number | null;
        last_page: number;
        links: PageLink[];
        path: string;
        per_page: number;
        to: number | null;
        total: number;
    };
};
type ReconciliationDay = {
    date: string;
    local_cost: string;
    provider_cost: string;
    difference: string;
};

const props = defineProps<{
    filters: { start_date: string; end_date: string };
    totals: { user_charges: string; provider_costs: string; profit: string };
    reportRows: ReportPagination;
    reconciliation: {
        available: boolean;
        message: string | null;
        days: ReconciliationDay[];
    };
}>();

const filterForm = useForm({ ...props.filters });
const allReconciliationDaysMatch = computed(
    () =>
        props.reconciliation.available &&
        props.reconciliation.days.every(
            (day) => day.difference === '0.0000000000',
        ),
);

function applyFilters(): void {
    filterForm.get('/admin/report', {
        preserveState: true,
        preserveScroll: true,
    });
}

function paginationLabel(label: string): string {
    return label
        .replace(/<[^>]*>/g, '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&nbsp;/g, ' ');
}

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin report', href: '/admin/report' }],
    },
});
</script>

<template>
    <Head title="Admin report" />

    <main class="mx-auto flex w-full max-w-7xl flex-col gap-8 p-4 md:p-8">
        <header>
            <p
                class="text-sm font-medium tracking-[0.18em] text-primary uppercase"
            >
                Operations
            </p>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight">
                Admin report
            </h1>
            <p class="mt-2 max-w-3xl text-sm text-muted-foreground">
                Successful generation charges, Pixelforge costs, and gross
                profit by UTC completion day and user. Profit is user charges
                minus provider costs.
            </p>
        </header>

        <form
            class="flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card p-4 shadow-sm"
            @submit.prevent="applyFilters"
        >
            <div class="grid gap-1.5">
                <label
                    for="start-date"
                    class="text-xs font-medium text-muted-foreground"
                    >From (UTC)</label
                >
                <input
                    id="start-date"
                    v-model="filterForm.start_date"
                    type="date"
                    required
                    :aria-invalid="Boolean(filterForm.errors.start_date)"
                    :aria-describedby="
                        filterForm.errors.start_date
                            ? 'start-date-error'
                            : undefined
                    "
                    class="h-10 rounded-md border border-input bg-background px-3 text-sm"
                />
                <p
                    v-if="filterForm.errors.start_date"
                    id="start-date-error"
                    role="alert"
                    class="text-xs text-destructive"
                >
                    {{ filterForm.errors.start_date }}
                </p>
            </div>
            <div class="grid gap-1.5">
                <label
                    for="end-date"
                    class="text-xs font-medium text-muted-foreground"
                    >To (UTC)</label
                >
                <input
                    id="end-date"
                    v-model="filterForm.end_date"
                    type="date"
                    required
                    :aria-invalid="Boolean(filterForm.errors.end_date)"
                    :aria-describedby="
                        filterForm.errors.end_date
                            ? 'end-date-error'
                            : undefined
                    "
                    class="h-10 rounded-md border border-input bg-background px-3 text-sm"
                />
                <p
                    v-if="filterForm.errors.end_date"
                    id="end-date-error"
                    role="alert"
                    class="text-xs text-destructive"
                >
                    {{ filterForm.errors.end_date }}
                </p>
            </div>
            <button
                type="submit"
                :disabled="filterForm.processing"
                class="h-10 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground disabled:opacity-50"
            >
                {{ filterForm.processing ? 'Loading…' : 'Apply dates' }}
            </button>
            <p class="w-full text-xs text-muted-foreground">
                The report defaults to today. Choose up to 92 days.
            </p>
        </form>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <article
                class="rounded-xl border border-border bg-card p-5 shadow-sm"
            >
                <p class="text-sm text-muted-foreground">User charges</p>
                <p
                    class="mt-2 text-2xl font-semibold"
                    :title="totals.user_charges"
                >
                    {{ formatUsdDetailed(totals.user_charges) }}
                </p>
            </article>
            <article
                class="rounded-xl border border-border bg-card p-5 shadow-sm"
            >
                <p class="text-sm text-muted-foreground">Pixelforge costs</p>
                <p
                    class="mt-2 text-2xl font-semibold"
                    :title="totals.provider_costs"
                >
                    {{ formatUsdDetailed(totals.provider_costs) }}
                </p>
            </article>
            <article
                class="rounded-xl border border-border bg-card p-5 shadow-sm"
            >
                <p class="text-sm text-muted-foreground">Gross profit</p>
                <p class="mt-2 text-2xl font-semibold" :title="totals.profit">
                    {{ formatUsdDetailed(totals.profit) }}
                </p>
            </article>
        </section>

        <section class="rounded-xl border border-border bg-card p-5 shadow-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">
                        Charges by user and day
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Amounts are based on the UTC date each generation
                        completed.
                    </p>
                </div>
            </div>

            <div v-if="reportRows.data.length" class="mt-4 overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead class="text-xs text-muted-foreground">
                        <tr class="border-b border-border">
                            <th class="py-2 pr-4 font-medium">
                                UTC completion day
                            </th>
                            <th class="py-2 pr-4 font-medium">User</th>
                            <th class="py-2 pr-4 text-right font-medium">
                                User charges
                            </th>
                            <th class="py-2 pr-4 text-right font-medium">
                                Provider costs
                            </th>
                            <th class="py-2 text-right font-medium">
                                Gross profit
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in reportRows.data"
                            :key="`${row.completed_date}-${row.user_id}`"
                            class="border-b border-border/70 last:border-0"
                        >
                            <td class="py-3 pr-4 font-medium">
                                {{ row.completed_date }}
                            </td>
                            <td class="py-3 pr-4">
                                <p class="font-medium">{{ row.user_name }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ row.user_email }}
                                </p>
                            </td>
                            <td
                                class="py-3 pr-4 text-right tabular-nums"
                                :title="row.user_charges"
                            >
                                {{ formatUsdDetailed(row.user_charges) }}
                            </td>
                            <td
                                class="py-3 pr-4 text-right tabular-nums"
                                :title="row.provider_costs"
                            >
                                {{ formatUsdDetailed(row.provider_costs) }}
                            </td>
                            <td
                                class="py-3 text-right tabular-nums"
                                :title="row.profit"
                            >
                                {{ formatUsdDetailed(row.profit) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="mt-5 text-sm text-muted-foreground">
                No successful generations were completed in this date range.
            </p>

            <nav
                v-if="reportRows.meta.links.length > 3"
                aria-label="Admin report pages"
                class="mt-5 flex flex-wrap justify-center gap-2"
            >
                <template
                    v-for="link in reportRows.meta.links"
                    :key="link.label"
                >
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        preserve-scroll
                        class="min-w-10 rounded-md border px-3 py-2 text-center text-sm text-foreground"
                        :class="
                            link.active
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-border hover:bg-accent'
                        "
                    >
                        {{ paginationLabel(link.label) }}
                    </Link>
                    <span
                        v-else
                        class="min-w-10 rounded-md border border-border px-3 py-2 text-center text-sm text-muted-foreground"
                        >{{ paginationLabel(link.label) }}</span
                    >
                </template>
            </nav>
        </section>

        <section class="rounded-xl border border-border bg-card p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">
                        Provider reconciliation
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Local provider costs compared with Pixelforge’s exact
                        daily usage totals.
                    </p>
                </div>
                <span
                    v-if="reconciliation.available"
                    class="rounded-full px-3 py-1 text-xs font-semibold"
                    :class="
                        allReconciliationDaysMatch
                            ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                            : 'bg-amber-500/10 text-amber-700 dark:text-amber-400'
                    "
                >
                    {{
                        allReconciliationDaysMatch
                            ? 'Matched'
                            : 'Differences found'
                    }}
                </span>
            </div>

            <p
                v-if="!reconciliation.available"
                class="mt-4 rounded-md bg-amber-500/10 px-3 py-2 text-sm text-amber-800 dark:text-amber-300"
            >
                {{ reconciliation.message }}
            </p>
            <div v-else class="mt-4 overflow-x-auto">
                <table class="w-full min-w-[720px] text-left text-sm">
                    <thead class="text-xs text-muted-foreground">
                        <tr class="border-b border-border">
                            <th class="py-2 pr-4 font-medium">UTC day</th>
                            <th class="py-2 pr-4 text-right font-medium">
                                Local cost
                            </th>
                            <th class="py-2 pr-4 text-right font-medium">
                                Pixelforge cost
                            </th>
                            <th class="py-2 text-right font-medium">
                                Difference
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="day in reconciliation.days"
                            :key="day.date"
                            class="border-b border-border/70 last:border-0"
                        >
                            <td class="py-3 pr-4 font-medium">
                                {{ day.date }}
                            </td>
                            <td
                                class="py-3 pr-4 text-right tabular-nums"
                                :title="day.local_cost"
                            >
                                {{ formatUsdDetailed(day.local_cost) }}
                            </td>
                            <td
                                class="py-3 pr-4 text-right tabular-nums"
                                :title="day.provider_cost"
                            >
                                {{ formatUsdDetailed(day.provider_cost) }}
                            </td>
                            <td
                                class="py-3 text-right tabular-nums"
                                :title="day.difference"
                            >
                                {{ formatUsdDetailed(day.difference) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</template>
