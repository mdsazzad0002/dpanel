<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ProtectedFolders from './SiteProtection/ProtectedFolders.vue';
import UploadAndHotlink from './SiteProtection/UploadAndHotlink.vue';
import Firewall from './SiteProtection/Firewall.vue';
import DdosProtection from './SiteProtection/DdosProtection.vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    websites: { type: Array, default: () => [] },
    wafAvailable: { type: Boolean, default: false },
    aiAvailable: { type: Boolean, default: false },
});

const search = ref('');
const selectedId = ref(props.websites[0]?.id ?? '');
const filtered = computed(() => {
    const needle = search.value.trim().toLowerCase();
    return props.websites.filter((w) => !needle || w.domain.toLowerCase().includes(needle));
});
const selected = computed(() => props.websites.find((w) => w.id === selectedId.value) ?? null);
const isGuarded = (w) => w.directories.length > 0
    || w.no_php_paths.length > 0
    || (w.denied_paths?.length ?? 0) > 0
    || (w.denied_extensions?.length ?? 0) > 0
    || w.hotlink_protection
    || w.cloudflare_only
    || w.waf_mode === 'block'
    || w.ddos_enabled;

watch(filtered, (websites) => {
    if (!websites.some((website) => website.id === selectedId.value)) {
        selectedId.value = websites[0]?.id ?? '';
    }
});
</script>

<template>
    <Head :title="t('rules.siteProtection.title')" />
    <AuthenticatedLayout>
        <div class="space-y-6">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('rules.siteProtection.title') }}</h1>
                <p class="mt-1 text-sm text-slate-500">{{ t('rules.siteProtection.intro') }}</p>
            </div>

            <div v-if="websites.length === 0" class="rounded-lg border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500 dark:border-slate-700">
                {{ t('rules.siteProtection.empty') }}
            </div>

            <div v-else class="grid items-start gap-5 lg:grid-cols-[18rem_minmax(0,1fr)]">
                <aside class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                    <div class="border-b border-slate-200 p-4 dark:border-slate-700">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="font-semibold">{{ t('rules.siteProtection.selection.title') }}</h2>
                            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                {{ filtered.length }} / {{ websites.length }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-slate-500">{{ t('rules.siteProtection.selection.help') }}</p>
                        <label for="site-protection-search" class="sr-only">{{ t('rules.siteProtection.search') }}</label>
                        <input
                            id="site-protection-search"
                            v-model="search"
                            type="search"
                            :placeholder="t('rules.siteProtection.search')"
                            class="mt-3 w-full rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                        />
                    </div>

                    <ul v-if="filtered.length" class="max-h-[65vh] overflow-y-auto p-2">
                        <li v-for="website in filtered" :key="website.id">
                            <button
                                type="button"
                                :aria-pressed="website.id === selectedId"
                                class="mb-1 flex w-full items-center gap-3 rounded-lg border px-3 py-3 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                                :class="website.id === selectedId
                                    ? 'border-blue-300 bg-blue-50 text-blue-900 dark:border-blue-700 dark:bg-blue-950/40 dark:text-blue-100'
                                    : 'border-transparent hover:bg-slate-50 dark:hover:bg-slate-800'"
                                @click="selectedId = website.id"
                            >
                                <span
                                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full"
                                    :class="isGuarded(website)
                                        ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300'
                                        : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'"
                                >
                                    <i :class="isGuarded(website) ? 'bi bi-shield-check' : 'bi bi-globe2'" aria-hidden="true"></i>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium">{{ website.domain }}</span>
                                    <span class="mt-0.5 block text-xs" :class="isGuarded(website) ? 'text-emerald-700 dark:text-emerald-300' : 'text-slate-500'">
                                        {{ isGuarded(website) ? t('rules.siteProtection.selection.protected') : t('rules.siteProtection.selection.noProtection') }}
                                    </span>
                                </span>
                                <i v-if="website.id === selectedId" class="bi bi-chevron-right text-blue-600 dark:text-blue-300" aria-hidden="true"></i>
                            </button>
                        </li>
                    </ul>
                    <p v-else class="p-5 text-center text-sm text-slate-500">{{ t('rules.siteProtection.selection.noMatches') }}</p>
                </aside>

                <div v-if="selected" :key="selected.id" class="min-w-0 space-y-5">
                    <header class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900 sm:p-5">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300">
                                <i class="bi bi-globe2 text-lg" aria-hidden="true"></i>
                            </span>
                            <div class="min-w-0">
                                <p class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ t('rules.siteProtection.selection.selected') }}</p>
                                <h2 class="truncate text-lg font-semibold">{{ selected.domain }}</h2>
                            </div>
                        </div>
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium"
                            :class="isGuarded(selected)
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                                : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'"
                        >
                            <i :class="isGuarded(selected) ? 'bi bi-shield-check' : 'bi bi-shield'" aria-hidden="true"></i>
                            {{ isGuarded(selected) ? t('rules.siteProtection.selection.protected') : t('rules.siteProtection.selection.noProtection') }}
                        </span>
                    </header>

                    <ProtectedFolders :website="selected" />
                    <Firewall :website="selected" :available="wafAvailable" :ai-available="aiAvailable" />
                    <DdosProtection :website="selected" />
                    <UploadAndHotlink :website="selected" />
                </div>

                <div v-else class="rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500 dark:border-slate-700 lg:sticky lg:top-4">
                    <i class="bi bi-search text-2xl" aria-hidden="true"></i>
                    <p class="mt-2">{{ t('rules.siteProtection.selection.noMatches') }}</p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
