<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import Offcanvas from '@/Components/Offcanvas.vue';
import { usePanelApi } from '@/Pages/Websites/composables/usePanelApi';

const { t } = useI18n();

const props = defineProps({
    show: { type: Boolean, default: false },
    website: { type: Object, required: true },
    databases: { type: Array, default: () => [] },
    connectedDatabase: { type: String, default: null },
    // Id of the one row the project's config points at. Two records can share
    // a name (same name on MariaDB and PostgreSQL, or a path vs a name), so
    // the id — not the name — decides which row is shown as connected.
    connectedDatabaseId: { type: String, default: null },
    appLabel: { type: String, default: 'Project' },
    // WordPress can't run on PostgreSQL or SQLite, so those rows can't be connected.
    mysqlOnly: { type: Boolean, default: false },
    connectingId: { type: String, default: '' },
});

const emit = defineEmits(['close', 'connect']);
const { panelRoute } = usePanelApi();

const engineMeta = {
    postgresql: { label: 'PostgreSQL', icon: 'bi-database', classes: 'bg-sky-500/10 text-sky-700 dark:bg-sky-500/15 dark:text-sky-400' },
    mariadb: { label: 'MariaDB', icon: 'bi-database', classes: 'bg-amber-500/10 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400' },
    mongodb: { label: 'MongoDB', icon: 'bi-database', classes: 'bg-emerald-500/10 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400' },
    sqlite: { label: 'SQLite', icon: 'bi-file-earmark-binary', classes: 'bg-violet-500/10 text-violet-700 dark:bg-violet-500/15 dark:text-violet-400' },
};
const engineOf = (db) => engineMeta[db.engine] || engineMeta.mariadb;
// Fall back to the name only while the id hasn't loaded, and then mark at most
// one row, so duplicate names can't light up the whole list.
const connectedId = computed(() => {
    if (props.connectedDatabaseId) return String(props.connectedDatabaseId);
    if (props.connectedDatabase === null) return '';
    const match = props.databases.find((db) => db.database_name === props.connectedDatabase
        || (db.sqlite_path && db.sqlite_path === props.connectedDatabase));

    return match ? String(match.id) : '';
});
const isConnected = (db) => connectedId.value !== '' && String(db.id) === connectedId.value;
// MongoDB is never written into a PHP framework's SQL config.
const isBlocked = (db) => db.engine === 'mongodb'
    || (props.mysqlOnly && (db.engine === 'postgresql' || db.engine === 'sqlite'));
</script>

<template>
    <Offcanvas :show="show" :title="t('websites.dbPanel.title')" :subtitle="t('websites.dbPanel.subtitle', { app: appLabel })" @close="emit('close')">
        <div v-if="connectedDatabase === null" class="mb-4 flex items-start gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600 dark:border-slate-700 dark:bg-slate-800/60 dark:text-slate-400">
            <i class="bi bi-info-circle mt-0.5"></i>
            {{ t('websites.dbPanel.unreadable') }}
        </div>
        <div v-else-if="!databases.some(isConnected)" class="mb-4 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700 dark:border-amber-800 dark:bg-amber-500/10 dark:text-amber-400">
            <i class="bi bi-exclamation-triangle mt-0.5"></i>
            <i18n-t keypath="websites.dbPanel.foreign" tag="span"><template #name><strong class="font-mono">{{ connectedDatabase }}</strong></template></i18n-t>
        </div>

        <ul class="space-y-2.5">
            <li v-for="db in databases" :key="db.id"
                :class="['rounded-xl border p-3.5 transition', isConnected(db)
                    ? 'border-emerald-300 bg-emerald-50/60 dark:border-emerald-700 dark:bg-emerald-500/10'
                    : 'border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-800/50']">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="truncate font-mono text-sm font-semibold text-slate-800 dark:text-slate-100">{{ db.database_name }}</p>
                        <p v-if="db.sqlite_path" class="mt-0.5 truncate font-mono text-xs text-slate-500 dark:text-slate-400" :title="db.sqlite_path">{{ db.sqlite_path }}</p>
                        <p v-else-if="db.database_user" class="mt-0.5 truncate text-xs text-slate-500 dark:text-slate-400">{{ t('websites.dbPanel.user', { user: db.database_user }) }}</p>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-1">
                        <span :class="['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium', engineOf(db).classes]">
                            <i :class="['bi', engineOf(db).icon]"></i>{{ engineOf(db).label }}
                        </span>
                        <span v-if="isConnected(db)" class="inline-flex items-center gap-1 rounded-full bg-emerald-500/15 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-400">
                            <i class="bi bi-check-circle-fill"></i>{{ t('websites.dbPanel.connected') }}
                        </span>
                        <span v-else-if="db.detected" class="inline-flex items-center gap-1 rounded-full bg-slate-500/10 px-2 py-0.5 text-[11px] font-medium text-slate-600 dark:bg-slate-500/20 dark:text-slate-300">
                            <i class="bi bi-file-earmark-text"></i>{{ t('websites.dbPanel.detectedFile') }}
                        </span>
                    </div>
                </div>
                <div class="mt-3 flex items-center justify-between gap-2">
                    <span v-if="db.engine === 'mongodb'" class="text-[11px] text-slate-500 dark:text-slate-400">{{ t('websites.dbPanel.unsupportedEngine', { engine: 'MongoDB' }) }}</span>
                    <span v-else-if="isBlocked(db)" class="text-[11px] text-slate-500 dark:text-slate-400">{{ t('websites.dbPanel.requiresMysql', { app: appLabel }) }}</span>
                    <span v-else></span>
                    <button type="button" :disabled="Boolean(connectingId) || isBlocked(db)"
                        :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition disabled:cursor-not-allowed disabled:opacity-50', isConnected(db)
                            ? 'border-emerald-300 bg-white text-emerald-700 hover:bg-emerald-50 dark:border-emerald-700 dark:bg-slate-900 dark:text-emerald-400'
                            : 'border-cyan-300 bg-cyan-600 text-white hover:bg-cyan-700 dark:border-cyan-700']"
                        @click="emit('connect', String(db.id))">
                        <i :class="['bi', isConnected(db) ? 'bi-arrow-repeat' : 'bi-plug']"></i>
                        {{ connectingId === String(db.id) ? t('websites.dbPanel.connecting') : (isConnected(db) ? t('websites.dbPanel.reconnect') : t('websites.dbPanel.connect')) }}
                    </button>
                </div>
            </li>
        </ul>

        <Link :href="panelRoute('databases.create') + '?domain=' + encodeURIComponent(website.domain)"
            class="mt-4 flex items-center justify-center gap-2 rounded-xl border border-dashed border-slate-300 px-3 py-2.5 text-sm font-medium text-slate-600 transition hover:border-cyan-400 hover:text-cyan-700 dark:border-slate-700 dark:text-slate-400 dark:hover:text-cyan-400">
            <i class="bi bi-database-add"></i>
            {{ t('websites.dbPanel.create') }}
        </Link>
    </Offcanvas>
</template>
