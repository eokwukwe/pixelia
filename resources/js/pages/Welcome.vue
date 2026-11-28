<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { dashboard, login, register } from '@/routes';
</script>

<template>
    <Head title="Pixelia — Image Studio" />

    <div class="relative isolate flex min-h-screen overflow-hidden bg-background px-6 py-8 text-foreground">
        <div aria-hidden="true" class="pointer-events-none absolute inset-0 -z-10 overflow-hidden">
            <div class="absolute -top-48 left-1/2 h-[34rem] w-[42rem] -translate-x-1/2 rounded-full bg-violet-500/10 blur-3xl dark:bg-violet-500/15"></div>
            <div class="absolute -bottom-72 -right-40 h-[34rem] w-[34rem] rounded-full bg-cyan-500/10 blur-3xl dark:bg-cyan-400/10"></div>
        </div>

        <main class="mx-auto flex w-full max-w-4xl flex-1 flex-col items-center justify-center py-12 text-center">
            <div class="flex size-24 items-center justify-center rounded-[1.75rem] bg-gradient-to-br from-violet-500 to-indigo-600 text-white shadow-xl shadow-violet-950/20 ring-1 ring-white/15 sm:size-28">
                <AppLogoIcon class="size-12 fill-current sm:size-14" />
            </div>

            <p class="mt-8 text-xs font-semibold uppercase tracking-[0.28em] text-violet-600 dark:text-violet-300">Image studio</p>
            <h1 class="mt-4 text-5xl font-semibold tracking-tight sm:text-6xl">Pixelia</h1>
            <p class="mt-5 max-w-2xl text-lg leading-8 text-muted-foreground sm:text-xl">
                Turn your ideas into images. Get a clear cost estimate before you generate, then follow each image from queue to finish.
            </p>

            <div class="mt-9 flex w-full flex-col justify-center gap-3 sm:w-auto sm:flex-row">
                <template v-if="$page.props.auth.user">
                    <Link href="/generations/create" class="inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-sm transition hover:opacity-90">
                        Create an image
                    </Link>
                    <Link :href="dashboard()" class="inline-flex h-12 items-center justify-center rounded-lg border border-border bg-background/70 px-6 text-sm font-semibold transition hover:bg-accent">
                        View history
                    </Link>
                </template>
                <template v-else>
                    <Link :href="register()" class="inline-flex h-12 items-center justify-center rounded-lg bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-sm transition hover:opacity-90">
                        Create your account
                    </Link>
                    <Link :href="login()" class="inline-flex h-12 items-center justify-center rounded-lg border border-border bg-background/70 px-6 text-sm font-semibold transition hover:bg-accent">
                        Log in
                    </Link>
                </template>
            </div>

            <div class="mt-16 grid w-full max-w-2xl gap-6 border-t border-border/70 pt-7 text-left sm:grid-cols-3 sm:gap-8">
                <div>
                    <p class="text-sm font-semibold">Know the estimate</p>
                    <p class="mt-1 text-sm leading-6 text-muted-foreground">Review the expected cost before you submit.</p>
                </div>
                <div>
                    <p class="text-sm font-semibold">Track every image</p>
                    <p class="mt-1 text-sm leading-6 text-muted-foreground">See queued, processing, and completed work in one place.</p>
                </div>
                <div>
                    <p class="text-sm font-semibold">Clear final costs</p>
                    <p class="mt-1 text-sm leading-6 text-muted-foreground">Successful generations are priced from actual usage.</p>
                </div>
            </div>
        </main>
    </div>
</template>
