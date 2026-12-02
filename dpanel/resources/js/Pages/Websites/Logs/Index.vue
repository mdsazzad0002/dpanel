<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { usePanelApi } from '@/Pages/Websites/composables/usePanelApi';
import LogViewer from './LogViewer.vue';

defineProps({ website: { type: Object, required: true }, aiAvailable: { type: Boolean, default: false } });
const { t } = useI18n();
const { panelRoute } = usePanelApi();
</script>

<template>
    <Head :title="t('siteLogs.title')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex w-full items-center justify-between gap-3">
                <div>
                    <h1 class="text-lg font-semibold">{{ t('siteLogs.title') }}</h1>
                    <p class="text-sm text-slate-500 dark:text-slate-400">{{ t('siteLogs.subtitle', { domain: website.domain }) }}</p>
                </div>
                <Link :href="panelRoute('websites.manage', { id: website.id })" class="shrink-0 rounded-lg border border-slate-300 px-3 py-2 text-sm dark:border-slate-700">{{ t('common.back') }}</Link>
            </div>
        </template>

        <LogViewer :website="website" :ai-available="aiAvailable" />
    </AuthenticatedLayout>
</template>
