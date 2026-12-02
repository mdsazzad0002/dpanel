<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    website: { type: Object, required: true },
});

const { t } = useI18n();
const page = usePage();
const panelToken = page.props.panel?.token;
const panelRoute = (name, params = {}) => (
    panelToken ? route(name, { token: panelToken, ...params }) : route(name, params)
);

const form = useForm({ enabled: props.website.ddos_enabled });
const layers = [
    { number: '1', title: 'cloudflareStepTitle', body: 'cloudflareStep' },
    { number: '2', title: 'originStepTitle', body: 'originStep' },
    { number: '3', title: 'rateStepTitle', body: 'rateStep' },
];
const save = () => form.put(
    panelRoute('rules.site-protection.ddos.update', { website: props.website.id }),
    {
        preserveScroll: true,
        onSuccess: () => form.defaults('enabled', form.enabled),
    },
);
</script>

<template>
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
        <div class="border-b border-slate-200 p-5 dark:border-slate-700">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex items-start gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-100 text-rose-700 dark:bg-rose-950 dark:text-rose-300">
                        <i class="bi bi-shield-fill-check text-lg" aria-hidden="true"></i>
                    </span>
                    <div>
                        <h2 class="text-lg font-semibold">{{ t('rules.siteProtection.ddos.title') }}</h2>
                        <p class="mt-1 max-w-3xl text-sm text-slate-500">{{ t('rules.siteProtection.ddos.help') }}</p>
                    </div>
                </div>
                <span
                    class="rounded-full px-3 py-1 text-xs font-semibold"
                    :class="website.ddos_enabled
                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                        : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'"
                >
                    {{ website.ddos_enabled ? t('rules.siteProtection.ddos.enabled') : t('rules.siteProtection.ddos.disabled') }}
                </span>
            </div>

            <div class="mt-5 grid gap-3 md:grid-cols-3">
                <article v-for="layer in layers" :key="layer.number" class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-700 dark:bg-slate-800/60">
                    <div class="flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-blue-100 text-xs font-semibold text-blue-700 dark:bg-blue-950 dark:text-blue-300">{{ layer.number }}</span>
                        <h3 class="text-sm font-semibold">{{ t(`rules.siteProtection.ddos.${layer.title}`) }}</h3>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-slate-500">{{ t(`rules.siteProtection.ddos.${layer.body}`) }}</p>
                </article>
            </div>
        </div>

        <form class="space-y-4 p-5" @submit.prevent="save">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <label class="relative inline-flex cursor-pointer items-center">
                        <input v-model="form.enabled" type="checkbox" class="peer sr-only" :aria-label="t('rules.siteProtection.ddos.enable')" />
                        <span aria-hidden="true" class="relative h-6 w-11 rounded-full bg-slate-300 transition-colors after:absolute after:left-0.5 after:top-0.5 after:h-5 after:w-5 after:rounded-full after:bg-white after:shadow after:transition-transform peer-checked:bg-blue-600 peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-blue-500 peer-focus-visible:ring-offset-2 dark:bg-slate-700"></span>
                    </label>
                    <div>
                        <p class="text-sm font-semibold">{{ t('rules.siteProtection.ddos.enable') }}</p>
                        <p class="text-xs text-slate-500">{{ t('rules.siteProtection.ddos.limit') }}</p>
                    </div>
                </div>
                <span v-if="form.isDirty" class="text-xs font-medium text-amber-700 dark:text-amber-300">
                    {{ t('rules.siteProtection.ddos.unsaved') }}
                </span>
            </div>

            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                <p class="font-medium">{{ t('rules.siteProtection.ddos.requirementsTitle') }}</p>
                <p class="mt-1 text-xs leading-5">{{ t('rules.siteProtection.ddos.requirements') }}</p>
            </div>
            <p class="text-xs leading-5 text-slate-500">{{ t('rules.siteProtection.ddos.volumetricNote') }}</p>
            <p v-if="form.errors.enabled" class="text-xs text-red-600">{{ form.errors.enabled }}</p>

            <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-4 dark:border-slate-700">
                <button
                    type="submit"
                    :disabled="form.processing || form.enabled === website.ddos_enabled"
                    class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {{ form.enabled ? t('rules.siteProtection.ddos.enableAction') : t('rules.siteProtection.ddos.disableAction') }}
                </button>
                <span v-if="form.processing" class="text-xs text-slate-500">{{ t('rules.siteProtection.ddos.applying') }}</span>
            </div>
        </form>
    </section>
</template>
