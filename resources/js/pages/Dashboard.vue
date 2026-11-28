<script setup lang="ts">
import { Head, Link, usePoll } from "@inertiajs/vue3";
import { watch } from "vue";
import { formatUsd } from "@/lib/money";
import { dashboard } from "@/routes";

type Generation = {
    id: string;
    prompt: string;
    size: string;
    quality: string;
    status: string;
    is_active: boolean;
    estimated_user_charge_min: string;
    estimated_user_charge_max: string;
    actual_user_charge: string | null;
    image_url: string | null;
    image_url_expires_at: string | null;
    image_url_expired: boolean;
    failure_message: string | null;
    created_at: string | null;
};

type StatusFilter = "all" | "queued" | "processing" | "succeeded" | "failed";
type PaginationLink = { url: string | null; label: string; active: boolean };
type Pagination = {
    data: Generation[];
    links: { first: string | null; last: string | null; prev: string | null; next: string | null };
    meta: {
        current_page: number;
        from: number | null;
        last_page: number;
        links: PaginationLink[];
        path: string;
        per_page: number;
        to: number | null;
        total: number;
    };
};

const props = defineProps<{
    generations: Pagination;
    hasActiveGenerations: boolean;
    statusFilter: StatusFilter;
}>();

const filters: { label: string; value: StatusFilter }[] = [
    { label: "All", value: "all" },
    { label: "Queued", value: "queued" },
    { label: "Processing", value: "processing" },
    { label: "Succeeded", value: "succeeded" },
    { label: "Failed", value: "failed" },
];

function filterUrl(filter: StatusFilter): string {
    return filter === "all"
        ? dashboard().url
        : dashboard({ query: { status: filter } }).url;
}

function paginationLabel(label: string): string {
    return label
        .replace(/<[^>]*>/g, "")
        .replace(/&laquo;/g, "«")
        .replace(/&raquo;/g, "»")
        .replace(/&nbsp;/g, " ");
}

function relativeTime(value: string): string {
    const elapsedSeconds = Math.floor((Date.now() - new Date(value).getTime()) / 1000);

    if (elapsedSeconds < 60) {
        return "Just now";
    }

    const units: [number, Intl.RelativeTimeFormatUnit][] = [
        [60 * 60 * 24 * 365, "year"],
        [60 * 60 * 24 * 30, "month"],
        [60 * 60 * 24, "day"],
        [60 * 60, "hour"],
        [60, "minute"],
    ];
    const [secondsPerUnit, unit] = units.find(([seconds]) => elapsedSeconds >= seconds) ?? [60, "minute"];

    return new Intl.RelativeTimeFormat(undefined, { numeric: "auto" }).format(
        -Math.floor(elapsedSeconds / secondsPerUnit),
        unit,
    );
}

function statusClasses(generation: Generation): string {
    if (generation.is_active) {
        return "bg-amber-500/10 text-amber-600 dark:text-amber-400";
    }

    if (generation.status === "Succeeded") {
        return "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400";
    }

    if (generation.status === "Failed" || generation.status === "Rejected") {
        return "bg-destructive/10 text-destructive";
    }

    return "bg-secondary text-secondary-foreground";
}

const { start, stop } = usePoll(
    3000,
    {
        only: ["generations", "hasActiveGenerations"],
    },
    { autoStart: false },
);

watch(
    () => props.hasActiveGenerations,
    (active) => (active ? start() : stop()),
    { immediate: true },
);

defineOptions({
    layout: {
        breadcrumbs: [{ title: "Dashboard", href: dashboard() }],
    },
});
</script>

<template>
    <Head title="Dashboard" />

    <main class="mx-auto flex w-full max-w-7xl flex-col gap-8 p-4 md:p-8">
        <header>
            <h1 class="text-3xl font-semibold tracking-tight">Generations</h1>
            <p class="mt-2 max-w-3xl text-sm text-muted-foreground">
                Your generations, their latest status, and the charges recorded for each one.
            </p>
        </header>

        <div role="group" aria-label="Filter generations by status" class="flex flex-wrap gap-2">
            <Link
                v-for="filter in filters"
                :key="filter.value"
                :href="filterUrl(filter.value)"
                preserve-scroll
                :aria-current="statusFilter === filter.value ? 'page' : undefined"
                class="rounded-full border px-4 py-1.5 text-sm transition-colors"
                :class="statusFilter === filter.value
                    ? 'border-foreground bg-foreground text-background'
                    : 'border-border text-muted-foreground hover:bg-accent hover:text-foreground'"
            >{{ filter.label }}</Link>
        </div>

        <section
            v-if="generations.data.length"
            class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3"
        >
            <article
                v-for="generation in generations.data"
                :key="generation.id"
                class="overflow-hidden rounded-xl border border-border bg-card"
            >
                <a
                    v-if="generation.image_url && !generation.image_url_expired"
                    :href="generation.image_url"
                    target="_blank"
                    rel="noreferrer"
                    class="block bg-muted"
                >
                    <img
                        :src="generation.image_url"
                        :alt="generation.prompt"
                        class="aspect-[4/3] w-full object-cover"
                    />
                </a>
                <div v-else class="flex aspect-[4/3] flex-col items-center justify-center gap-3 bg-muted px-5 text-center text-sm text-muted-foreground">
                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="3" width="18" height="18" rx="2" />
                        <circle cx="8.5" cy="8.5" r="1.5" />
                        <path d="m21 15-5-5L5 21" />
                        <path d="m3 3 18 18" />
                    </svg>
                    <span v-if="generation.image_url_expired">Image link expired</span>
                    <span v-else-if="generation.status === 'Failed' || generation.status === 'Rejected'">No image produced</span>
                    <span v-else-if="generation.is_active">Image in progress</span>
                    <span v-else>No image available</span>
                </div>

                <div class="flex min-h-44 flex-col p-4">
                    <h2 class="line-clamp-2 min-h-12 text-sm font-medium leading-6" :title="generation.prompt">
                        {{ generation.prompt }}
                    </h2>

                    <div class="mt-3 flex items-center justify-between gap-3">
                        <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="statusClasses(generation)">
                            {{ generation.status }}
                        </span>
                        <time
                            v-if="generation.created_at"
                            :datetime="generation.created_at"
                            :title="new Date(generation.created_at).toLocaleString()"
                            class="truncate text-xs text-muted-foreground"
                        >{{ relativeTime(generation.created_at) }}</time>
                    </div>

                    <p class="mt-3 text-xs text-muted-foreground">
                        {{ generation.size }} · {{ generation.quality }}
                    </p>

                    <dl class="mt-3 grid grid-cols-2 gap-3 border-t border-border pt-3 text-xs">
                        <div>
                            <dt class="text-muted-foreground">Estimated</dt>
                            <dd class="mt-1 font-medium">
                                {{ formatUsd(generation.estimated_user_charge_min) }}–{{ formatUsd(generation.estimated_user_charge_max) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Actual charge</dt>
                            <dd class="mt-1 font-medium">
                                {{ generation.actual_user_charge === null ? 'Pending' : formatUsd(generation.actual_user_charge) }}
                            </dd>
                        </div>
                    </dl>

                    <p v-if="generation.image_url_expires_at && !generation.image_url_expired" class="mt-3 text-xs text-muted-foreground">
                        Image link expires {{ new Date(generation.image_url_expires_at).toLocaleString() }}
                    </p>

                    <p
                        v-if="generation.failure_message"
                        class="mt-3 rounded-md px-3 py-2 text-xs leading-5"
                        :class="generation.status === 'Retry scheduled'
                            ? 'bg-amber-500/10 text-amber-700 dark:text-amber-400'
                            : 'bg-destructive/10 text-destructive'"
                    >{{ generation.failure_message }}</p>
                </div>
            </article>

            <nav
                v-if="generations.meta.links.length > 3"
                aria-label="Generation history pages"
                class="col-span-full flex flex-wrap justify-center gap-2 pt-2"
            >
                <template v-for="link in generations.meta.links" :key="link.label">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        preserve-scroll
                        class="min-w-10 rounded-md border px-3 py-2 text-center text-sm text-foreground"
                        :class="link.active
                            ? 'border-primary bg-primary text-primary-foreground'
                            : 'border-border hover:bg-accent'"
                    >{{ paginationLabel(link.label) }}</Link>
                    <span
                        v-else
                        class="min-w-10 rounded-md border border-border px-3 py-2 text-center text-sm text-muted-foreground"
                    >{{ paginationLabel(link.label) }}</span>
                </template>
            </nav>
        </section>

        <section v-else class="rounded-xl border border-dashed border-border bg-card px-6 py-16 text-center">
            <h2 class="text-lg font-semibold">
                {{ statusFilter === 'all' ? 'Your first image starts here' : `No ${statusFilter} generations yet` }}
            </h2>
            <p class="mx-auto mt-2 max-w-md text-sm text-muted-foreground">
                {{ statusFilter === 'all'
                    ? 'Write a prompt and review the estimated cost before sending it to Pixelforge.'
                    : 'Try another status filter to see more of your generations.' }}
            </p>
            <Link
                v-if="statusFilter === 'all'"
                href="/generations/create"
                class="mt-5 inline-flex h-10 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground"
            >Create an image</Link>
            <Link v-else :href="filterUrl('all')" preserve-scroll class="mt-5 inline-flex text-sm font-medium text-primary hover:underline">
                View all generations
            </Link>
        </section>
    </main>
</template>
