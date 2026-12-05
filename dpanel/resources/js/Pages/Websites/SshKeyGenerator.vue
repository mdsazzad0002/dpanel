<script setup>
import { useI18n } from 'vue-i18n';
import { computed, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useServerBaseDir } from '@/composables/useServerBaseDir';

const { t } = useI18n();

const { ownerHome } = useServerBaseDir();

const props = defineProps({ website: Object, sshHost: String, sshPort: Number, sshStatus: Object });
const page = usePage();
const token = computed(() => String(page.props.panel?.token || ''));
const panelRoute = (name, params = {}) => token.value ? route(name, { token: token.value, ...params }) : route(name, params);
const csrf = computed(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
const comment = ref(`github-actions@${props.website.domain}`);
const busy = ref(false);
const error = ref('');
const result = ref(null);
const copied = ref('');
const sshStatus = ref(props.sshStatus);
// Why sshd would still refuse a key that is correctly installed: its own
// policy, the account's shell, or a home directory others may write.
const blockers = computed(() => result.value?.blockers?.length
    ? result.value.blockers
    : (sshStatus.value?.blockers || []));
const repairedPaths = computed(() => result.value?.repaired_paths || []);
const loginCommand = computed(() => {
    const file = `${props.website.domain}-deploy-key`;
    const privateKey = result.value?.private_key || 'PASTE_PRIVATE_KEY_HERE';
    return props.sshHost ? `umask 077\ncat > "$HOME/${file}" <<'DPANEL_SSH_PRIVATE_KEY'\n${privateKey.trimEnd()}\nDPANEL_SSH_PRIVATE_KEY\nssh -i "$HOME/${file}" -p ${props.sshPort} ${props.website.site_owner}@${props.sshHost}` : '';
});

const generate = async () => {
    if (result.value && !confirm(t('websites.sshKey.regenConfirm'))) return;
    busy.value = true; error.value = ''; result.value = null;
    try {
        const response = await fetch(panelRoute('websites.ssh-key.generate', { id: props.website.id }), {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf.value, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ comment: comment.value }),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat().join(' ') || t('websites.sshKey.failed'));
        result.value = data.key;
        if (sshStatus.value && !sshStatus.value.unavailable) {
            sshStatus.value = {
                ...sshStatus.value,
                keys: [...(sshStatus.value.keys || []).filter((key) => key.fingerprint !== data.key?.fingerprint), { public_key: data.key?.public_key, fingerprint: data.key?.fingerprint }],
            };
        }
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
// Which key's Revoke button is working, so only that row is disabled.
const revoking = ref('');
const keyId = (key) => String(key?.fingerprint || key?.public_key || '');
const revoke = async (key) => {
    if (!confirm(t('websites.sshKey.revokeConfirm'))) return;
    revoking.value = keyId(key); error.value = '';
    try {
        const response = await fetch(panelRoute('websites.ssh-key.revoke', { id: props.website.id }), {
            method: 'DELETE', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf.value, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ fingerprint: key.fingerprint || null, public_key: key.public_key || null }),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat().join(' ') || t('websites.sshKey.revokeFailed'));
        sshStatus.value = { ...sshStatus.value, keys: data.keys || [] };
        // The panel above still shows a private key whose public half is gone.
        if (result.value && keyId(result.value) === keyId(key)) result.value = null;
    } catch (e) { error.value = e.message; } finally { revoking.value = ''; }
};
const copy = async (name, value) => {
    try {
        await navigator.clipboard.writeText(String(value || ''));
        copied.value = name;
        window.setTimeout(() => { copied.value = ''; }, 1800);
    } catch (e) { error.value = t('websites.sshKey.copyFailed'); }
};
const downloadPrivateKey = () => {
    if (!result.value?.private_key) return;
    const url = URL.createObjectURL(new Blob([result.value.private_key], { type: 'application/octet-stream' }));
    const anchor = document.createElement('a');
    anchor.href = url; anchor.download = `${props.website.domain}-deploy-key`; anchor.click();
    URL.revokeObjectURL(url);
};
</script>

<template>
    <Head :title="t('websites.sshKey.pageTitle', { domain: website.domain })" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div><h1 class="text-lg font-semibold">{{ t('websites.sshKey.title') }}</h1><p class="text-sm text-slate-500">{{ t('websites.sshKey.subtitle', { domain: website.domain }) }}</p></div>
                <Link :href="panelRoute('websites.manage', { id: website.id })" class="rounded-lg border px-3 py-2 text-sm dark:border-slate-700"><i class="bi bi-arrow-left mr-1"></i> {{ t('websites.sshKey.dashboard') }}</Link>
            </div>
        </template>

        <div class="mx-auto  space-y-6 p-4 sm:p-6">
            <div v-if="error" class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-800"><i class="bi bi-exclamation-triangle-fill mr-2"></i>{{ error }}</div>

            <section id="generate-ssh-key" class="rounded-xl border bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                <div class="flex items-start gap-3"><span class="flex h-10 w-10 items-center justify-center rounded-lg bg-amber-100 text-amber-700"><i class="bi bi-key-fill"></i></span><div><h2 class="font-semibold">{{ t('websites.sshKey.generateTitle') }}</h2><i18n-t keypath="websites.sshKey.installHelp" tag="p" class="mt-1 text-sm text-slate-500"><template #file><code>{{ ownerHome(website.site_owner) }}/.ssh/authorized_keys</code></template></i18n-t></div></div>
                <div class="mt-5 grid gap-4 sm:grid-cols-2">
                    <label class="text-sm font-medium">{{ t('websites.sshKey.user') }}<input :value="website.site_owner" disabled class="mt-1.5 w-full rounded-lg border-slate-300 bg-slate-100 dark:bg-slate-800" /></label>
                    <label class="text-sm font-medium">{{ t('websites.sshKey.comment') }}<input v-model.trim="comment" maxlength="120" class="mt-1.5 w-full rounded-lg border-slate-300 dark:bg-slate-800" /></label>
                </div>
                <button type="button" @click="generate" :disabled="busy || !comment" class="mt-5 rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50"><span v-if="busy" class="mr-2 inline-block h-3 w-3 animate-spin rounded-full border-2 border-white border-r-transparent"></span><i v-else class="bi bi-shield-lock mr-2"></i>{{ busy ? t('websites.sshKey.generating') : result ? t('websites.sshKey.generateNew') : t('websites.sshKey.generate') }}</button>
            </section>

            <section v-if="result" class="rounded-xl border border-emerald-300 bg-white p-5 shadow-sm dark:border-emerald-800 dark:bg-slate-900">
                <div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="font-semibold text-emerald-700"><i class="bi bi-check-circle-fill mr-2"></i>{{ t('websites.sshKey.done') }}</h2><p class="mt-1 text-xs text-slate-500">{{ result.fingerprint }}</p></div><button @click="downloadPrivateKey" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white"><i class="bi bi-download mr-2"></i>{{ t('websites.sshKey.download') }}</button></div>
                <div class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800"><strong>{{ t('websites.sshKey.onceTitle') }}</strong> {{ t('websites.sshKey.onceHelp') }}</div>

                <div class="mt-5 space-y-4">
                    <div><div class="mb-1.5 flex justify-between"><label class="text-sm font-medium">SSH_PRIVATE_KEY</label><button @click="copy('private', result.private_key)" class="text-xs text-indigo-600"><i class="bi bi-copy mr-1"></i>{{ copied === 'private' ? t('websites.sshKey.copied') : t('websites.sshKey.copy') }}</button></div><pre class="max-h-56 overflow-auto rounded-lg bg-slate-950 p-4 text-xs text-slate-200"><code>{{ result.private_key }}</code></pre></div>
                    <div><div class="mb-1.5 flex justify-between"><label class="text-sm font-medium">{{ t('websites.sshKey.publicKey') }}</label><button @click="copy('public', result.public_key)" class="text-xs text-indigo-600"><i class="bi bi-copy mr-1"></i>{{ copied === 'public' ? t('websites.sshKey.copied') : t('websites.sshKey.copy') }}</button></div><pre class="overflow-auto rounded-lg bg-slate-100 p-4 text-xs dark:bg-slate-800"><code>{{ result.public_key }}</code></pre></div>
                </div>
            </section>

            <section class="rounded-xl border bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                <h2 class="font-semibold">{{ t('websites.sshKey.loginTitle') }}</h2>
                <p class="mt-1 text-sm text-slate-500">{{ t('websites.sshKey.loginHelp') }}</p>
                <div v-if="!sshHost" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">{{ t('websites.sshKey.noServerIp') }}</div>
                <template v-else>
                    <p class="mt-3 text-sm">{{ result ? t('websites.sshKey.loginReady') : t('websites.sshKey.loginGenerateFirst') }}</p>
                    <div class="mt-3 flex justify-end"><button type="button" @click="copy('login', loginCommand)" class="rounded border px-3 py-1.5 text-xs dark:border-slate-700"><i class="bi bi-copy mr-1"></i>{{ copied === 'login' ? t('websites.sshKey.copied') : t('websites.sshKey.copyLoginCommand') }}</button></div>
                    <pre class="mt-2 max-h-96 overflow-auto rounded-lg bg-slate-950 p-4 text-xs text-slate-100"><code>{{ loginCommand }}</code></pre>
                </template>
                <p class="mt-3 text-xs text-slate-500">{{ t('websites.sshKey.loginNote') }}</p>
            </section>

            <section id="ssh-account-status" class="rounded-xl border bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div><h2 class="font-semibold">{{ t('websites.sshKey.accountStatusTitle') }}</h2><p class="mt-1 text-sm text-slate-500">{{ t('websites.sshKey.accountUser', { user: website.site_owner || '—' }) }}</p></div>
                    <a href="#generate-ssh-key" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white"><i class="bi bi-plus-lg mr-1"></i>{{ t('websites.sshKey.createKeyAction') }}</a>
                </div>
                <div v-if="sshStatus?.unavailable" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">{{ t('websites.sshKey.statusUnavailable') }}</div>
                <div v-else class="mt-4 grid gap-3 sm:grid-cols-3">
                    <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-800"><p class="text-xs text-slate-500">{{ t('websites.sshKey.systemUserStatus') }}</p><p class="mt-1 font-medium">{{ sshStatus?.exists ? t('websites.sshKey.userExists') : t('websites.sshKey.userMissing') }}</p></div>
                    <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-800"><p class="text-xs text-slate-500">{{ t('websites.sshKey.loginPermission') }}</p><p class="mt-1 font-medium">{{ sshStatus?.can_login ? t('websites.sshKey.loginAllowed') : t('websites.sshKey.loginDisabled') }}</p><p v-if="sshStatus?.shell" class="mt-1 break-all text-xs text-slate-500">{{ sshStatus.shell }}</p></div>
                    <div class="rounded-lg bg-slate-50 p-3 dark:bg-slate-800"><p class="text-xs text-slate-500">{{ t('websites.sshKey.installedKeys') }}</p><p class="mt-1 font-medium">{{ sshStatus?.keys?.length || 0 }}</p></div>
                </div>
                <div v-if="blockers.length" class="mt-4 rounded-lg border border-red-300 bg-red-50 p-3 dark:border-red-900 dark:bg-red-950/40">
                    <p class="text-sm font-semibold text-red-800 dark:text-red-300"><i class="bi bi-exclamation-triangle-fill mr-1" aria-hidden="true"></i>{{ t('websites.sshKey.blockersTitle') }}</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-red-800 dark:text-red-300">
                        <li v-for="reason in blockers" :key="reason">{{ reason }}</li>
                    </ul>
                </div>
                <div v-if="repairedPaths.length" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                    <p>{{ t('websites.sshKey.repairedPaths') }}</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5 font-mono text-xs">
                        <li v-for="path in repairedPaths" :key="path">{{ path }}</li>
                    </ul>
                </div>
                <p v-if="sshStatus && !sshStatus.unavailable && !sshStatus.keys?.length" class="mt-4 text-sm text-slate-500">{{ t('websites.sshKey.noKeys') }}</p>
                <div v-if="sshStatus?.keys?.length" class="mt-4 space-y-3">
                    <article v-for="(key, index) in sshStatus.keys" :key="keyId(key) || index" class="rounded-lg border p-3 dark:border-slate-700">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <p class="text-sm font-medium">{{ t('websites.sshKey.keyNumber', { number: index + 1 }) }}</p>
                            <button type="button" @click="revoke(key)" :disabled="!!revoking" class="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-medium text-red-700 disabled:opacity-50 dark:border-red-900 dark:text-red-300"><span v-if="revoking === keyId(key)" class="mr-1.5 inline-block h-3 w-3 animate-spin rounded-full border-2 border-red-600 border-r-transparent"></span><i v-else class="bi bi-trash3 mr-1.5" aria-hidden="true"></i>{{ revoking === keyId(key) ? t('websites.sshKey.revoking') : t('websites.sshKey.revoke') }}</button>
                        </div>
                        <p class="mt-1 break-all font-mono text-xs text-slate-500">{{ key.fingerprint || t('websites.sshKey.noFingerprint') }}</p><pre class="mt-2 max-h-24 overflow-auto rounded bg-slate-50 p-2 text-xs dark:bg-slate-800"><code>{{ key.public_key }}</code></pre>
                    </article>
                </div>
            </section>

            <section class="rounded-xl border bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                <h2 class="font-semibold">{{ t('websites.sshKey.secrets') }}</h2><p class="mt-1 text-sm text-slate-500">{{ t('websites.sshKey.secretsHelp') }}</p>
                <div class="mt-4 divide-y rounded-lg border text-sm dark:divide-slate-700 dark:border-slate-700">
                    <div v-for="item in [['SSH_HOST', sshHost || t('websites.sshKey.noServerIpShort')], ['SSH_USER', website.site_owner], ['SSH_PORT', sshPort]]" :key="item[0]" class="flex items-center justify-between gap-3 p-3"><div><code class="font-semibold">{{ item[0] }}</code><p class="mt-1 text-xs text-slate-500">{{ item[1] }}</p></div><button v-if="item[1] && item[0] !== 'SSH_HOST' || sshHost" @click="copy(item[0], item[1])" class="rounded border px-3 py-1.5 text-xs dark:border-slate-700">{{ copied === item[0] ? t('websites.sshKey.copied') : t('websites.sshKey.copy') }}</button></div>
                    <div class="p-3"><code class="font-semibold">SSH_PRIVATE_KEY</code><p class="mt-1 text-xs text-slate-500">{{ t('websites.sshKey.privateHelp') }}</p></div>
                    <div class="p-3"><code class="font-semibold">SSH_KNOWN_HOSTS</code><i18n-t v-if="sshHost" keypath="websites.sshKey.knownHosts" tag="p" class="mt-1 text-xs text-slate-500"><template #cmd><code>ssh-keyscan -p {{ sshPort }} {{ sshHost }}</code></template></i18n-t><p v-else class="mt-1 text-xs text-slate-500">{{ t('websites.sshKey.noServerIpShort') }}</p></div>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
