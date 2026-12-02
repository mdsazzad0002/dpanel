<script setup>
// Task S2: the web application firewall (OWASP CRS) for one website.
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Offcanvas from '@/Components/Offcanvas.vue';
import LogViewer from '@/Pages/Websites/Logs/LogViewer.vue';
import { usePanelApi } from '@/Pages/Websites/composables/usePanelApi';

const { t } = useI18n();
const { panelRoute } = usePanelApi();

const props = defineProps({
    website: { type: Object, required: true },
    available: { type: Boolean, default: false },
    aiAvailable: { type: Boolean, default: false },
});

const form = useForm({ waf_mode: props.website.waf_mode ?? 'detect' });
const logOpen = ref(false);
const modes = computed(() => [
    { value: 'off', label: t('rules.siteProtection.firewall.off'), help: t('rules.siteProtection.firewall.offHelp') },
    { value: 'detect', label: t('rules.siteProtection.firewall.detect'), help: t('rules.siteProtection.firewall.detectHelp') },
    { value: 'block', label: t('rules.siteProtection.firewall.block'), help: t('rules.siteProtection.firewall.blockHelp') },
]);

const save = () => form.put(panelRoute('rules.site-protection.waf.update', { website: props.website.id }), { preserveScroll: true });
</script>

<template>
    <section class="rounded-lg border border-slate-200 p-5 dark:border-slate-700">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 class="text-lg font-semibold">{{ t('rules.siteProtection.firewall.title') }}</h2>
                <p class="mt-1 text-sm text-slate-500">{{ t('rules.siteProtection.firewall.help') }}</p>
            </div>
            <button type="button" class="inline-flex items-center gap-2 rounded-md border border-blue-200 px-3 py-1.5 text-sm font-medium text-blue-700 hover:bg-blue-50 dark:border-blue-900 dark:text-blue-300 dark:hover:bg-slate-800" @click="logOpen = true">
                <i class="bi bi-journal-text" aria-hidden="true"></i>
                {{ t('rules.siteProtection.firewall.log') }}
            </button>
        </div>

        <p v-if="!available" class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
            <i18n-t keypath="rules.siteProtection.firewall.notInstalled" scope="global"><template #cmd><code>dpanel module waf install</code></template></i18n-t>
        </p>

        <form class="mt-4 space-y-3" @submit.prevent="save">
            <label v-for="mode in modes" :key="mode.value" class="flex cursor-pointer items-start gap-3 rounded-md border px-3 py-2 text-sm"
                :class="form.waf_mode === mode.value ? 'border-blue-500 bg-blue-50 dark:border-blue-400 dark:bg-slate-800' : 'border-slate-200 dark:border-slate-700'">
                <input v-model="form.waf_mode" type="radio" name="waf_mode" :value="mode.value" class="mt-0.5" />
                <span>
                    <span class="font-medium">{{ mode.label }}</span>
                    <span class="block text-slate-500">{{ mode.help }}</span>
                </span>
            </label>
            <p v-if="form.errors.waf_mode" class="text-xs text-red-600">{{ form.errors.waf_mode }}</p>
            <button type="submit" :disabled="form.processing || form.waf_mode === website.waf_mode" class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50">{{ t('common.save') }}</button>
        </form>
    </section>

    <Offcanvas
        :show="logOpen"
        :title="t('rules.siteProtection.firewall.log')"
        :subtitle="website.domain"
        max-width="min(1100px, 96vw)"
        @close="logOpen = false"
    >
        <LogViewer :website="website" :ai-available="aiAvailable" initial-kind="waf" />
    </Offcanvas>
</template>
