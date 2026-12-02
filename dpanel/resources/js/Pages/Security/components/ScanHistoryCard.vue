<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    scans: { type: Array, default: () => [] },
    panelRoute: { type: Function, required: true },
});

const emit = defineEmits(['deleted']);

const selected = ref(new Set());
const deleting = ref(false);
const message = ref(null);
const expandedScan = ref(null);
const scanFileFindings = ref([]);
const filesLoading = ref(false);
const filesError = ref('');
const filesTruncated = ref(false);
let filesRequest = 0;

// Running scans cannot go, and the newest completed scan of each type feeds the score.
const selectable = (scan) => !scan.protected && !['queued', 'running'].includes(scan.status);
const selectableIds = computed(() => props.scans.filter(selectable).map((scan) => scan.id));
const allSelected = computed(() => selectableIds.value.length > 0 && selectableIds.value.every((id) => selected.value.has(id)));

const toggle = (id) => {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
};
const toggleAll = () => {
    selected.value = allSelected.value ? new Set() : new Set(selectableIds.value);
};

const toggleFiles = async (scan) => {
    if (expandedScan.value === scan.id) {
        expandedScan.value = null;
        filesRequest++;
        filesLoading.value = false;
        return;
    }

    expandedScan.value = scan.id;
    scanFileFindings.value = [];
    filesError.value = '';
    filesTruncated.value = false;
    filesLoading.value = true;
    const requestId = ++filesRequest;
    try {
        const { data } = await axios.get(props.panelRoute('security.center.scans.findings', { scan: scan.id }));
        if (requestId !== filesRequest) return;
        scanFileFindings.value = Array.isArray(data.findings) ? data.findings : [];
        filesTruncated.value = Boolean(data.truncated);
    } catch (e) {
        if (requestId === filesRequest) {
            filesError.value = e.response?.data?.message || t('security.scanHistory.filesLoadFailed');
        }
    } finally {
        if (requestId === filesRequest) filesLoading.value = false;
    }
};

const scanFileUrl = (scan, finding, image = false) => props.panelRoute('security.center.scans.findings.file', {
    scan: scan.id,
    finding: finding.id,
    ...(image ? { image: 1 } : {}),
});
const isImage = (path) => /\.(?:png|jpe?g)$/i.test(path || '');

watch(() => props.scans, () => {
    const ids = new Set(selectableIds.value);
    selected.value = new Set([...selected.value].filter((id) => ids.has(id)));
});

const deleteSelected = async () => {
    const ids = [...selected.value];
    if (!confirm(ids.length === 1 ? t('security.scanHistory.deleteOne') : t('security.scanHistory.deleteMany', { count: ids.length }))) return;
    deleting.value = true;
    message.value = null;
    try {
        const { data } = await axios.delete(props.panelRoute('security.center.scans.destroy'), { data: { ids } });
        selected.value = new Set();
        message.value = { type: 'success', text: data.message };
        emit('deleted');
    } catch (e) {
        message.value = { type: 'error', text: e.response?.data?.message || t('security.scanHistory.deleteFailed') };
    } finally {
        deleting.value = false;
    }
};

const formatDate = (value) => (value ? new Date(value).toLocaleString() : '—');
</script>

<template>
    <section class="rounded-xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-base font-semibold">{{ t('security.scanHistory.title') }}</h2>
            <div v-if="selected.size" class="flex items-center gap-2">
                <button type="button" :disabled="deleting" class="rounded-md bg-red-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-red-700 disabled:opacity-60" @click="deleteSelected">
                    {{ deleting ? t('security.scanHistory.deleting') : t('security.scanHistory.deleteN', { count: selected.size }) }}
                </button>
                <button type="button" :disabled="deleting" class="rounded-md px-2 py-1.5 text-xs text-slate-600 hover:bg-slate-100 disabled:opacity-60 dark:text-slate-300 dark:hover:bg-slate-800" @click="selected = new Set()">
                    {{ t('security.scanHistory.clear') }}
                </button>
            </div>
        </div>

        <p v-if="message" :class="message.type === 'success' ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-600 dark:text-red-400'" class="mt-2 text-xs">{{ message.text }}</p>

        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-slate-50 dark:bg-slate-800">
                    <tr>
                        <th class="w-8 px-3 py-2">
                            <input type="checkbox" :checked="allSelected" :disabled="!selectableIds.length" :title="t('security.scanHistory.selectAll')" class="rounded border-slate-300 dark:border-slate-600" @change="toggleAll">
                        </th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.target') }}</th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.type') }}</th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.status') }}</th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.files') }}</th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.threats') }}</th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.risk') }}</th>
                        <th class="px-3 py-2">{{ t('security.scanHistory.finished') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="scan in scans" :key="scan.id" :class="selected.has(scan.id) ? 'bg-blue-50/60 dark:bg-blue-950/30' : ''" class="border-t border-slate-200 align-top dark:border-slate-800">
                        <td class="px-3 py-2">
                            <input
                                type="checkbox"
                                :checked="selected.has(scan.id)"
                                :disabled="!selectable(scan)"
                                :title="scan.protected ? t('security.scanHistory.protected') : (selectable(scan) ? '' : t('security.scanHistory.stillRunning'))"
                                class="rounded border-slate-300 disabled:opacity-40 dark:border-slate-600"
                                @change="toggle(scan.id)"
                            >
                        </td>
                        <td class="px-3 py-2">
                            {{ scan.target }}
                            <span v-if="scan.protected" class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('security.scanHistory.latest') }}</span>
                        </td>
                        <td class="px-3 py-2 capitalize">{{ t(`security.common.scanTypes.${scan.scan_type}`) }}</td>
                        <td class="px-3 py-2">
                            <span class="capitalize" :class="{ 'text-red-600': scan.status === 'failed', 'text-emerald-600': scan.status === 'completed', 'text-amber-600': ['queued', 'running'].includes(scan.status) }">{{ t(`security.common.scanStatus.${scan.status}`) }}</span>
                            <p v-if="scan.error" class="max-w-xs text-xs text-red-600">{{ scan.error }}</p>
                            <p v-else-if="scan.clamav?.error" class="max-w-xs text-xs text-amber-600">ClamAV: {{ scan.clamav.error }}</p>
                            <p v-if="scan.truncated" class="text-xs text-amber-600">{{ t('security.scanHistory.truncated') }}</p>
                        </td>
                        <td class="px-3 py-2">
                            {{ scan.files_scanned }}
                            <button
                                v-if="scan.file_findings_count > 0"
                                type="button"
                                class="mt-1 block whitespace-nowrap text-xs font-medium text-blue-600 hover:underline dark:text-blue-400"
                                @click="toggleFiles(scan)"
                            >
                                {{ expandedScan === scan.id ? t('security.scanHistory.hideFiles') : t('security.scanHistory.viewFiles', { count: scan.file_findings_count }) }}
                            </button>
                        </td>
                        <td class="px-3 py-2">{{ scan.threats_found }}</td>
                        <td class="px-3 py-2">{{ scan.risk_score ?? '—' }}</td>
                        <td class="px-3 py-2 text-xs">{{ formatDate(scan.completed_at) }}</td>
                    </tr>
                    <tr v-if="expandedScan === scan.id" class="border-t border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-800/40">
                        <td colspan="8" class="px-4 py-4">
                            <p v-if="filesLoading" role="status" class="text-sm text-slate-500">{{ t('security.scanHistory.loadingFiles') }}</p>
                            <p v-else-if="filesError" class="text-sm text-red-600 dark:text-red-400">{{ filesError }}</p>
                            <p v-else-if="scanFileFindings.length === 0" class="text-sm text-slate-500">{{ t('security.scanHistory.noFileFindings') }}</p>
                            <ul v-else class="space-y-2">
                                <li v-for="finding in scanFileFindings" :key="finding.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                    <span class="font-medium">{{ finding.title }}</span>
                                    <code class="min-w-0 flex-1 break-all text-xs text-slate-500">{{ finding.file_path }}<span v-if="finding.line_number">:{{ finding.line_number }}</span></code>
                                    <template v-if="finding.file_available">
                                        <a
                                            :href="scanFileUrl(scan, finding)"
                                            target="_blank"
                                            rel="noopener"
                                            class="whitespace-nowrap text-xs font-medium text-blue-600 hover:underline dark:text-blue-400"
                                        >
                                            {{ t('security.scanHistory.viewRawFile') }}
                                        </a>
                                        <a
                                            v-if="isImage(finding.file_path)"
                                            :href="scanFileUrl(scan, finding, true)"
                                            target="_blank"
                                            rel="noopener"
                                            class="whitespace-nowrap text-xs font-medium text-blue-600 hover:underline dark:text-blue-400"
                                        >
                                            {{ t('security.scanHistory.viewImage') }}
                                        </a>
                                    </template>
                                    <span v-else class="whitespace-nowrap text-xs text-slate-400">{{ t('security.scanHistory.fileUnavailable') }}</span>
                                </li>
                            </ul>
                            <p v-if="filesTruncated" class="mt-2 text-xs text-amber-700 dark:text-amber-300">{{ t('security.scanHistory.filesTruncated') }}</p>
                        </td>
                    </tr>
                    <tr v-if="scans.length === 0">
                        <td colspan="8" class="px-3 py-4 text-center text-slate-500">{{ t('security.scanHistory.empty') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
