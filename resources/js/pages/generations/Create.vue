<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatUsd } from '@/lib/money';
import { dashboard } from '@/routes';

type Estimate = {
    provider_cost: { min: string; max: string };
    user_charge: { min: string; max: string };
};

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});
const creditError = computed(() => (form.errors as unknown as Record<string, string | undefined>).credits);
const pricingError = computed(() => (form.errors as unknown as Record<string, string | undefined>).pricing);

const costEstimate = ref<Estimate | null>(null);
const props = defineProps<{ availableCredits: string }>();
const costEstimateError = ref('');
const isEstimatingCost = ref(false);
let costEstimateTimer: ReturnType<typeof setTimeout> | undefined;
let costEstimateRequest: AbortController | undefined;

const canSubmit = computed(() => costEstimate.value !== null && !isEstimatingCost.value && !form.processing);

function csrfToken(): string {
    const cookie = document.cookie.split('; ').find((item) => item.startsWith('XSRF-TOKEN='));
    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
}

function updateEstimate(): void {
    window.clearTimeout(costEstimateTimer);
    costEstimateRequest?.abort();

    if (!form.prompt.trim()) {
        costEstimate.value = null;
        costEstimateError.value = '';
        isEstimatingCost.value = false;
        return;
    }

    isEstimatingCost.value = true;
    costEstimateError.value = '';
    costEstimateTimer = window.setTimeout(async () => {
        const controller = new AbortController();
        costEstimateRequest = controller;

        try {
            const estimateResponse = await fetch('/generations/estimate', {
                method: 'POST',
                credentials: 'same-origin',
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    prompt: form.prompt,
                    size: form.size,
                    quality: form.quality,
                    reference_images: form.reference_images.map((url) => url.trim()).filter(Boolean),
                }),
            });

            if (!estimateResponse.ok) {
                const errorPayload = await estimateResponse.json().catch(() => null) as { message?: unknown } | null;
                throw new Error(typeof errorPayload?.message === 'string'
                    ? errorPayload.message
                    : estimateResponse.status >= 500
                        ? 'Pricing is temporarily unavailable. Please try again shortly.'
                        : 'Enter valid options to see an estimate.');
            }

            costEstimate.value = await estimateResponse.json() as Estimate;
        } catch (error) {
            if (!(error instanceof DOMException && error.name === 'AbortError')) {
                costEstimate.value = null;
                costEstimateError.value = error instanceof Error ? error.message : 'Could not load a cost estimate.';
            }
        } finally {
            if (!controller.signal.aborted) {
                isEstimatingCost.value = false;
            }
        }
    }, 350);
}

watch(
    () => [form.prompt, form.size, form.quality, form.reference_images.join('\n')],
    updateEstimate,
    { immediate: true },
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        reference_images: data.reference_images.map((url) => url.trim()).filter(Boolean),
    })).post('/generations');
}

onBeforeUnmount(() => {
    window.clearTimeout(costEstimateTimer);
    costEstimateRequest?.abort();
});

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: dashboard() },
            { title: 'Generate', href: '/generations/create' },
        ],
    },
});
</script>

<template>
    <Head title="Generate an image" />

    <main class="mx-auto grid w-full max-w-6xl gap-8 p-4 md:grid-cols-[minmax(0,1fr)_320px] md:p-8">
        <section>
            <p class="text-sm font-medium uppercase tracking-[0.18em] text-primary">Pixelforge studio</p>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight">Create an image</h1>
            <p class="mt-2 text-sm text-muted-foreground">Describe what you want to see. We’ll estimate the cost before submission and charge only for successful generations.</p>
            <p class="mt-3 text-sm text-muted-foreground">Available credits: <strong class="font-semibold text-foreground">{{ formatUsd(props.availableCredits) }}</strong>. We reserve the maximum estimate until Pixelforge finishes. <Link href="/credits" class="font-medium text-primary underline underline-offset-4">Manage credits</Link></p>

            <form class="mt-8 space-y-7" @submit.prevent="submit">
                <div class="space-y-2">
                    <label for="prompt" class="text-sm font-medium">Prompt</label>
                    <textarea id="prompt" v-model="form.prompt" rows="7" maxlength="4000" required placeholder="A glass greenhouse on a quiet coastal cliff at sunrise, soft cinematic light…" class="w-full resize-y rounded-md border border-input bg-transparent px-3 py-3 text-sm leading-6 shadow-xs outline-none transition focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]"></textarea>
                    <div class="flex justify-between gap-4 text-xs text-muted-foreground">
                        <InputError :message="form.errors.prompt" />
                        <span class="ml-auto">{{ form.prompt.length }}/4,000</span>
                    </div>
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="space-y-2">
                        <label for="size" class="text-sm font-medium">Image size</label>
                        <select id="size" v-model="form.size" class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring">
                            <option value="1024x1024">Square · 1024 × 1024</option>
                            <option value="1536x1024">Landscape · 1536 × 1024</option>
                            <option value="1024x1536">Portrait · 1024 × 1536</option>
                        </select>
                        <InputError :message="form.errors.size" />
                    </div>
                    <div class="space-y-2">
                        <label for="quality" class="text-sm font-medium">Quality</label>
                        <select id="quality" v-model="form.quality" class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring">
                            <option value="low">Low</option>
                            <option value="medium">Medium</option>
                            <option value="high">High</option>
                        </select>
                        <InputError :message="form.errors.quality" />
                    </div>
                </div>

                <div class="space-y-3">
                    <div>
                        <h2 class="text-sm font-medium">Reference images <span class="font-normal text-muted-foreground">(optional, up to 4)</span></h2>
                        <p class="mt-1 text-xs text-muted-foreground">Add publicly accessible HTTP or HTTPS image URLs.</p>
                    </div>
                    <div v-for="(url, index) in form.reference_images" :key="index" class="space-y-1">
                        <div class="flex gap-2">
                            <input :id="`reference-${index}`" v-model="form.reference_images[index]" type="url" placeholder="https://example.com/reference.png" class="h-10 min-w-0 flex-1 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring" />
                            <Button type="button" variant="outline" aria-label="Remove reference image" @click="form.reference_images.splice(index, 1)">Remove</Button>
                        </div>
                        <InputError :message="form.errors[`reference_images.${index}`]" />
                    </div>
                    <Button v-if="form.reference_images.length < 4" type="button" variant="outline" @click="form.reference_images.push('')">Add reference URL</Button>
                    <InputError :message="form.errors.reference_images" />
                </div>

                <div class="rounded-xl border border-border bg-card p-5 shadow-sm md:hidden">
                    <p class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">Estimated charge</p>
                    <p v-if="costEstimate" class="mt-2 text-2xl font-semibold">{{ formatUsd(costEstimate.user_charge.min) }} <span class="text-muted-foreground">–</span> {{ formatUsd(costEstimate.user_charge.max) }}</p>
                    <p v-else-if="isEstimatingCost" class="mt-2 text-sm text-muted-foreground">Calculating estimate…</p>
                    <p v-else class="mt-2 text-sm text-muted-foreground">Add a prompt to see the estimated range.</p>
                    <p class="mt-2 text-xs leading-5 text-muted-foreground">Estimate only; prices are shown to the nearest cent. The final charge is provider cost plus 25%, based on actual token usage. Failed generations are free.</p>
                </div>

                <div class="flex flex-wrap items-center gap-4">
                    <Button type="submit" :disabled="!canSubmit" class="min-w-44">
                        {{ form.processing ? 'Submitting…' : 'Generate image' }}
                    </Button>
                    <span v-if="isEstimatingCost" class="text-xs text-muted-foreground">Updating estimate…</span>
                    <span v-if="costEstimateError" class="text-xs text-destructive">{{ costEstimateError }}</span>
                    <button v-if="costEstimateError" type="button" :disabled="isEstimatingCost" class="text-xs font-medium text-primary underline underline-offset-4 disabled:opacity-50" @click="updateEstimate">
                        Retry estimate
                    </button>
                </div>
                <InputError :message="creditError" />
                <InputError :message="pricingError" />
                <InputError :message="form.errors.reference_images" />
            </form>
        </section>

        <aside class="hidden md:block">
            <div class="sticky top-8 rounded-xl border border-border bg-card p-6 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">Estimated charge</p>
                <p v-if="costEstimate" class="mt-3 break-words text-2xl font-semibold tracking-tight">{{ formatUsd(costEstimate.user_charge.min) }} <span class="text-muted-foreground">–</span> {{ formatUsd(costEstimate.user_charge.max) }}</p>
                <p v-else-if="isEstimatingCost" class="mt-3 text-sm text-muted-foreground">Calculating estimate…</p>
                <p v-else class="mt-3 text-sm text-muted-foreground">Add a prompt to see the estimated range.</p>
                <p v-if="costEstimate" class="mt-3 text-xs text-muted-foreground">Provider estimate: {{ formatUsd(costEstimate.provider_cost.min) }}–{{ formatUsd(costEstimate.provider_cost.max) }}</p>
                <div class="my-5 h-px bg-border"></div>
                <p class="text-sm font-medium">How pricing works</p>
                <p class="mt-2 text-xs leading-5 text-muted-foreground">The estimate uses current Pixelforge rates and expected token ranges. Prices are shown to the nearest cent; the final charge is calculated from exact provider usage plus 25%.</p>
                <p class="mt-3 text-xs leading-5 text-muted-foreground">Failed generations are free. Image links remain available until their 24-hour expiry.</p>
            </div>
        </aside>
    </main>
</template>
