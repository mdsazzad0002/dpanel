<script setup>
import { useI18n } from 'vue-i18n';
import { computed, provide, ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { usePanelApi } from '@/Pages/Websites/composables/usePanelApi';
import WebsiteSwitcher from '@/Pages/Websites/components/WebsiteSwitcher.vue';
import ToastStack from '@/Pages/Websites/components/ToastStack.vue';
import WebsiteHeroCard from '@/Pages/Websites/components/WebsiteHeroCard.vue';
import QuickActionsPanel from '@/Pages/Websites/components/QuickActionsPanel.vue';
import DockerServicePanel from '@/Pages/Websites/components/docker/DockerServicePanel.vue';
import QueueWorkersPanel from '@/Pages/Websites/components/QueueWorkersPanel.vue';
import WebsiteIpPicker from '@/Pages/Websites/components/WebsiteIpPicker.vue';
import MetricsGrid from '@/Pages/Websites/components/MetricsGrid.vue';
import ServicesGrid from '@/Pages/Websites/components/ServicesGrid.vue';
import ActivityTimeline from '@/Pages/Websites/components/ActivityTimeline.vue';
import RuntimeSettingsModal from '@/Pages/Websites/components/RuntimeSettingsModal.vue';
import DeleteWebsitePanel from '@/Pages/Websites/components/DeleteWebsitePanel.vue';

const { t } = useI18n();

const props = defineProps({
    website: {
        type: Object,
        required: true,
    },
    metrics: {
        type: Object,
        default: () => ({}),
    },
    activities: {
        type: Array,
        default: () => [],
    },
    sslStatus: {
        type: Object,
        default: () => ({}),
    },
    autoRenewNotice: {
        type: String,
        default: '',
    },
    rootInspection: {
        type: Object,
        default: () => ({}),
    },
    databaseConnection: { type: Object, default: () => ({ available: false }) },
    connectedDatabase: { type: String, default: null },
    connectedDatabaseId: { type: String, default: null },
    phpVersions: { type: Array, default: () => [] },
    queueWorkerCount: { type: Number, default: 0 },
    // Admins only: { installed, env, server_ip }.
    docker: { type: Object, default: null },
});

const page = usePage();
const { panelRoute } = usePanelApi();

const toasts = ref([]);
let toastSeq = 0;

const removeToast = (id) => {
    toasts.value = toasts.value.filter((toast) => toast.id !== id);
};

const pushToast = (message, type = 'error') => {
    if (!message) return;

    const id = `${Date.now()}-${toastSeq += 1}`;
    toasts.value.push({
        id,
        message: String(message),
        type,
    });

    window.setTimeout(() => {
        removeToast(id);
    }, 3500);
};

// Every section component below injects this instead of receiving it as a
// prop, so adding a new section never means threading a callback through
// Manage.vue just to let it show a toast.
provide('pushToast', pushToast);

const editingRuntimeSettings = ref(false);

const isDockerWebsite = computed(() => String(props.website?.runtime || 'php') === 'docker');
// Aliases serve the main site's files, so workers there would run every job
// twice. Sites that already have workers always show the panel so they can
// be removed, even if the app is no longer detected as Laravel.
const showQueueWorkers = computed(() => props.queueWorkerCount > 0
    || (String(props.rootInspection?.detected_app || '').toLowerCase() === 'laravel'
        && !['alias', 'alis'].includes(String(props.website?.type || '').toLowerCase())));
</script>

<template>
    <Head :title="t('websites.manage.title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <nav class="flex min-w-0 items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                        <Link :href="panelRoute('dashboard')" class="hover:text-slate-700 dark:hover:text-slate-300">
                            <i class="bi bi-house-door"></i>
                        </Link>
                        <i class="bi bi-chevron-right text-xs"></i>
                        <Link :href="panelRoute('websites.list')" class="hover:text-slate-700 dark:hover:text-slate-300">{{ t('websites.manage.crumb') }}</Link>
                        <i class="bi bi-chevron-right text-xs"></i>
                        <span class="truncate font-medium text-slate-900 dark:text-slate-100">{{ website.domain }}</span>
                    </nav>
                    <h1 class="mt-2 text-lg font-semibold">{{ t('websites.manage.heading') }}</h1>
                    <p class="text-sm text-slate-500 dark:text-slate-400">{{ t('websites.manage.subtitle', { domain: website.domain }) }}</p>
                </div>
                <WebsiteSwitcher :website="website" />
            </div>
        </template>

        <div class="space-y-6">
            <ToastStack :toasts="toasts" @dismiss="removeToast" />

            <!-- Flash Messages -->
            <div v-if="page.props.flash?.success"
                class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 dark:border-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-400">
                <svg viewBox="0 0 24 24" class="h-5 w-5 shrink-0 fill-current">
                    <path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z" />
                </svg>
                {{ page.props.flash.success }}
            </div>
            <div v-if="page.props.flash?.error"
                class="flex items-center gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-500/10 dark:text-red-400">
                <svg viewBox="0 0 24 24" class="h-5 w-5 shrink-0 fill-current">
                    <path
                        d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z" />
                </svg>
                {{ page.props.flash.error }}
            </div>

            <!-- Hero Section -->
            <section class="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-sm dark:border-slate-800/80 dark:bg-slate-900/50 lg:p-8">
                <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(380px,.9fr)]">
                    <WebsiteHeroCard
                        :website="website"
                        :ssl-status="sslStatus"
                        :root-inspection="rootInspection"
                        :database-connection="databaseConnection"
                        @edit-runtime="editingRuntimeSettings = true"
                    />
                    <QuickActionsPanel
                        :website="website"
                        :root-inspection="rootInspection"
                        :database-connection="databaseConnection"
                        :connected-database="connectedDatabase"
                        :connected-database-id="connectedDatabaseId"
                    />
                </div>
            </section>

            <DockerServicePanel v-if="isDockerWebsite && docker" :website="website" :docker="docker" />
            <QueueWorkersPanel v-if="showQueueWorkers" :website="website" />
            <WebsiteIpPicker :website="website" />

            <!-- Services + Activity -->
            <section class="grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,2.4fr)_minmax(300px,1fr)]">
                <div class="contents">
                    <MetricsGrid :website="website" :metrics="metrics" :root-inspection="rootInspection" />
                    <ServicesGrid :website="website" />
                </div>

                <ActivityTimeline :activities="activities" />
            </section>

            <!-- Site 1 is the panel itself, as on the websites list. -->
            <DeleteWebsitePanel v-if="String(website.id) !== '1'" :website="website" />
        </div>

        <RuntimeSettingsModal v-model="editingRuntimeSettings" :website="website" :php-versions="phpVersions" :docker="docker" />
    </AuthenticatedLayout>
</template>
