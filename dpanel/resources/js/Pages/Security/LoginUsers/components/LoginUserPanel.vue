<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    user: { type: Object, default: null },
    shells: { type: Array, default: () => [] },
    busy: { type: Boolean, default: false },
    pending: { type: String, default: '' },
    error: { type: String, default: '' },
    notice: { type: String, default: '' },
    keyResult: { type: Object, default: null },
    installedKeys: { type: Array, default: () => [] },
    sshHost: { type: String, default: null },
    sshPort: { type: Number, default: null },
    sshdPolicy: { type: Object, default: () => ({ public_keys: true, permit_root_login: 'prohibit-password' }) },
});
const emit = defineEmits(['close', 'action']);

const shell = ref('');
const password = ref('');
const keyComment = ref('dpanel-login');
const showPassword = ref(false);

// Keyed on the name, so a list refresh doesn't wipe a password being typed.
watch(() => props.user?.name, () => {
    password.value = '';
    keyComment.value = `dpanel-${props.user?.name || 'login'}`;
    showPassword.value = false;
}, { immediate: true });
watch(() => props.user?.shell, (value) => { shell.value = value || ''; }, { immediate: true });
// A successful password change clears the field.
watch(() => props.pending, (now, before) => {
    if (before === 'set_password' && now === '' && !props.error) password.value = '';
});

const isRoot = computed(() => Number(props.user?.uid) === 0);
// A key sshd will refuse is worth saying before it is made, not after: the
// panel's own SSH settings can bar root logins or public keys altogether.
const sshdRefusal = computed(() => {
    if (props.sshdPolicy?.public_keys === false) return t('security.loginUsers.panel.pubkeyOff');
    if (!isRoot.value) return '';
    if (props.sshdPolicy?.permit_root_login === 'no') return t('security.loginUsers.panel.rootLoginBarred');
    if (props.sshdPolicy?.permit_root_login === 'forced-commands-only') return t('security.loginUsers.panel.rootForcedCommands');
    return '';
});
const keyBlockers = computed(() => props.keyResult?.blockers || []);
const keyRepairedPaths = computed(() => props.keyResult?.repaired_paths || []);
const loginShells = computed(() => props.shells.filter((item) => !/nologin$/.test(item)));
const loginCommand = computed(() => {
    if (!props.keyResult?.private_key || !props.sshHost || !props.sshPort) return '';
    const file = `${props.user.name}-id_ed25519`.replace(/[^A-Za-z0-9_.-]/g, '_');
    const host = props.sshHost.includes(':') ? `[${props.sshHost}]` : props.sshHost;
    const target = `${props.user.name}@${host}`.replace(/'/g, `'"'"'`);
    return `umask 077\ncat > "$HOME/${file}" <<'DPANEL_LOGIN_SSH_KEY'\n${props.keyResult.private_key.trimEnd()}\nDPANEL_LOGIN_SSH_KEY\nssh -i "$HOME/${file}" -p ${props.sshPort} '${target}'`;
});
const nologinShell = computed(() => props.shells.find((item) => /nologin$/.test(item)) || '/usr/sbin/nologin');
// The list names each shell once; keep the user's own spelling (e.g. /usr/bin/bash) selectable.
const shellOptions = computed(() => (
    props.user?.shell && !props.shells.includes(props.user.shell) ? [...props.shells, props.user.shell].sort() : props.shells
));
const SHELL_NOTES = ['bash', 'rbash', 'sh', 'dash', 'zsh', 'fish', 'nologin', 'false'];
const shellLabel = (path) => {
    const name = path.split('/').pop();
    return SHELL_NOTES.includes(name) ? `${path} — ${t(`security.loginUsers.panel.shells.${name}`)}` : path;
};

const generatePassword = () => {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%^*-_=+';
    const bytes = crypto.getRandomValues(new Uint32Array(20));
    password.value = Array.from(bytes, (value) => chars[value % chars.length]).join('');
    showPassword.value = true;
};

const downloadSshKey = () => {
    if (!props.keyResult?.private_key) return;
    const blobUrl = URL.createObjectURL(new Blob([props.keyResult.private_key], { type: 'application/octet-stream' }));
    const anchor = document.createElement('a');
    anchor.href = blobUrl; anchor.download = `${props.user.name}-id_ed25519`; anchor.click();
    URL.revokeObjectURL(blobUrl);
};
const copySshKey = async (value) => {
    try { await navigator.clipboard.writeText(String(value || '')); }
    catch { /* The key remains visible for manual copying. */ }
};
const copyLoginCommand = async () => {
    try { await navigator.clipboard.writeText(loginCommand.value); }
    catch { /* The command remains visible for manual copying. */ }
};

const keyId = (key) => String(key?.fingerprint || key?.public_key || '');
const revokeKey = (key) => {
    if (!confirm(t('security.loginUsers.panel.revokeConfirm'))) return;
    emit('action', {
        action: 'revoke_ssh_key',
        user: props.user.name,
        fingerprint: key.fingerprint || null,
        public_key: key.public_key || null,
    });
};

const act = (action, extra = {}, confirmText = '') => {
    if (confirmText && !confirm(confirmText)) return;
    emit('action', { action, user: props.user.name, ...extra });
};
</script>

<template>
    <Teleport to="body">
        <div v-if="user" class="fixed inset-0 z-50">
            <button type="button" :aria-label="t('security.loginUsers.panel.closePanel')" class="absolute inset-0 bg-slate-950/50" @click="emit('close')" />
            <aside class="absolute inset-y-0 right-0 flex w-full flex-col bg-white text-slate-900 shadow-2xl sm:w-[30rem] dark:bg-slate-900 dark:text-slate-100">
                <header class="flex items-center justify-between border-b border-slate-200 px-5 py-4 dark:border-slate-800">
                    <div class="min-w-0">
                        <h2 class="truncate font-semibold text-slate-900 dark:text-white"><i class="bi bi-person-lock mr-1"></i>{{ user.name }}</h2>
                        <p class="truncate text-xs text-slate-500 dark:text-slate-400">uid {{ user.uid }} · {{ user.home }}</p>
                        <p v-if="busy" class="mt-0.5 text-[11px] text-blue-600 dark:text-blue-400"><i class="bi bi-arrow-repeat mr-1 inline-block animate-spin"></i>{{ t('security.loginUsers.panel.applying') }}</p>
                    </div>
                    <button type="button" class="rounded-lg px-3 py-2 text-xl text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" @click="emit('close')">×</button>
                </header>

                <div class="flex-1 space-y-5 overflow-y-auto p-5 text-sm">
                    <div v-if="error" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">{{ error }}</div>
                    <div v-if="notice" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-emerald-700 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-300">{{ notice }}</div>
                    <section class="space-y-3 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <div><h3 class="font-semibold text-slate-800 dark:text-slate-200">{{ t('security.loginUsers.panel.sshKeyTitle') }}</h3><p class="mt-1 text-xs text-slate-500">{{ t('security.loginUsers.panel.sshKeyHelp', { user: user.name, home: user.home }) }}</p><p class="mt-1 text-xs text-slate-500">{{ t('security.loginUsers.panel.sshKeyRequirements') }}</p></div>
                        <div class="flex gap-2"><input v-model.trim="keyComment" maxlength="120" class="min-w-0 flex-1 rounded-lg border border-slate-300 px-3 py-2 dark:border-slate-700 dark:bg-slate-800" :placeholder="t('security.loginUsers.panel.keyComment')" /><button type="button" :disabled="busy || !keyComment || !user.can_login" class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-medium text-white disabled:opacity-50" @click="act('generate_ssh_key', { comment: keyComment })"><i :class="pending === 'generate_ssh_key' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-key'" class="mr-1"></i>{{ t('security.loginUsers.panel.generateSshKey') }}</button></div>
                        <p v-if="!user.can_login" class="text-xs text-amber-700">{{ t('security.loginUsers.panel.enableShellForKey') }}</p>
                        <div class="space-y-2">
                            <p class="text-xs font-semibold text-slate-700 dark:text-slate-300">{{ t('security.loginUsers.panel.installedKeys', { count: installedKeys.length }) }}</p>
                            <p v-if="!installedKeys.length" class="text-xs text-slate-500">{{ t('security.loginUsers.panel.noInstalledKeys') }}</p>
                            <article v-for="(key, index) in installedKeys" :key="keyId(key) || index" class="rounded-lg border border-slate-200 p-2 dark:border-slate-700">
                                <div class="flex items-start justify-between gap-2">
                                    <p class="min-w-0 flex-1 break-all font-mono text-[11px] text-slate-500 dark:text-slate-400">{{ key.fingerprint || t('security.loginUsers.panel.noFingerprint') }}</p>
                                    <button type="button" :disabled="busy" class="shrink-0 rounded-lg border border-red-300 px-2 py-1 text-[11px] font-medium text-red-700 disabled:opacity-50 dark:border-red-900 dark:text-red-300" @click="revokeKey(key)"><i :class="pending === 'revoke_ssh_key' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-trash3'" class="mr-1"></i>{{ t('security.loginUsers.panel.revoke') }}</button>
                                </div>
                                <pre class="mt-1 max-h-16 overflow-auto rounded bg-slate-50 p-1.5 text-[10px] dark:bg-slate-800"><code>{{ key.public_key }}</code></pre>
                            </article>
                        </div>
                        <p v-if="sshdRefusal" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300"><i class="bi bi-exclamation-triangle-fill mr-1" aria-hidden="true"></i>{{ sshdRefusal }}</p>
                        <div v-if="keyResult" class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-950">
                            <div v-if="keyBlockers.length" class="rounded border border-red-300 bg-red-50 p-2 dark:border-red-900 dark:bg-red-950/60">
                                <p class="text-xs font-semibold text-red-800 dark:text-red-300">{{ t('security.loginUsers.panel.keyBlockersTitle') }}</p>
                                <ul class="mt-1 list-disc space-y-1 pl-4 text-[11px] text-red-800 dark:text-red-300">
                                    <li v-for="reason in keyBlockers" :key="reason">{{ reason }}</li>
                                </ul>
                            </div>
                            <div v-if="keyRepairedPaths.length" class="rounded border border-amber-400 bg-amber-100 p-2 dark:border-amber-700 dark:bg-amber-900/60">
                                <p class="text-[11px] text-amber-900 dark:text-amber-200">{{ t('security.loginUsers.panel.keyRepairedPaths') }}</p>
                                <ul class="mt-1 list-disc space-y-0.5 pl-4 font-mono text-[11px] text-amber-900 dark:text-amber-200">
                                    <li v-for="path in keyRepairedPaths" :key="path">{{ path }}</li>
                                </ul>
                            </div>
                            <p class="text-xs font-semibold text-amber-800 dark:text-amber-200">{{ t('security.loginUsers.panel.privateKeyOnce') }}</p>
                            <p class="break-all font-mono text-[11px] text-slate-600 dark:text-slate-300">{{ keyResult.fingerprint }}</p>
                            <button type="button" class="rounded bg-amber-700 px-3 py-1.5 text-xs font-medium text-white" @click="downloadSshKey"><i class="bi bi-download mr-1"></i>{{ t('security.loginUsers.panel.downloadSshKey') }}</button>
                            <pre class="max-h-40 overflow-auto rounded bg-slate-950 p-2 text-[10px] text-slate-100"><code>{{ keyResult.private_key }}</code></pre>
                            <div class="flex justify-end"><button type="button" class="text-xs text-indigo-600" @click="copySshKey(keyResult.public_key)">{{ t('security.loginUsers.panel.copyPublicKey') }}</button></div>
                            <pre class="max-h-24 overflow-auto rounded bg-slate-100 p-2 text-[10px] dark:bg-slate-800"><code>{{ keyResult.public_key }}</code></pre>
                            <div v-if="loginCommand" class="space-y-2 border-t border-amber-300 pt-3 dark:border-amber-800"><div class="flex items-center justify-between gap-2"><p class="text-xs font-semibold">{{ t('security.loginUsers.panel.loginCommandTitle') }}</p><button type="button" class="text-xs text-indigo-600" @click="copyLoginCommand">{{ t('security.loginUsers.panel.copyLoginCommand') }}</button></div><p class="text-xs text-slate-600 dark:text-slate-300">{{ t('security.loginUsers.panel.loginCommandHelp', { user: user.name, host: sshHost, port: sshPort }) }}</p><pre class="max-h-64 overflow-auto rounded bg-slate-950 p-2 text-[10px] text-slate-100"><code>{{ loginCommand }}</code></pre></div>
                            <p v-else class="text-xs text-amber-800 dark:text-amber-200">{{ t('security.loginUsers.panel.loginAddressMissing') }}</p>
                        </div>
                    </section>
                    <!-- Login shell -->
                    <section class="space-y-2 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <h3 class="font-semibold text-slate-800 dark:text-slate-200">{{ t('security.loginUsers.panel.shellTitle') }}</h3>
                        <p class="text-xs text-slate-500">{{ t('security.loginUsers.panel.shellHelp') }}</p>
                        <div class="flex gap-2">
                            <select v-model="shell" class="min-w-0 flex-1 rounded-lg border border-slate-300 px-3 py-2 dark:border-slate-700 dark:bg-slate-800">
                                <option v-for="item in shellOptions" :key="item" :value="item" :disabled="isRoot && /nologin$/.test(item)">{{ shellLabel(item) }}</option>
                            </select>
                            <button type="button" :disabled="busy || shell === user.shell" class="rounded-lg bg-blue-600 px-3 py-2 font-medium text-white hover:bg-blue-700 disabled:opacity-50" @click="act('set_shell', { shell })"><i v-if="pending === 'set_shell'" class="bi bi-arrow-repeat mr-1 inline-block animate-spin"></i>{{ pending === 'set_shell' ? t('security.loginUsers.panel.saving') : t('common.save') }}</button>
                        </div>
                        <div class="flex flex-wrap gap-2 pt-1">
                            <button v-if="user.can_login && !isRoot" type="button" :disabled="busy" class="rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-medium text-red-700 hover:bg-red-100 disabled:opacity-50 dark:border-red-900 dark:bg-red-950 dark:text-red-300" @click="act('set_shell', { shell: nologinShell }, t('security.loginUsers.panel.blockConfirm', { name: user.name }))">
                                <i :class="pending === 'set_shell' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-slash-circle'" class="mr-1"></i>{{ t('security.loginUsers.panel.blockLogin') }}
                            </button>
                            <button v-if="!user.can_login && loginShells.length" type="button" :disabled="busy" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-100 disabled:opacity-50 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-300" @click="act('set_shell', { shell: loginShells.includes('/bin/bash') ? '/bin/bash' : loginShells[0] })">
                                <i :class="pending === 'set_shell' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-check2-circle'" class="mr-1"></i>{{ t('security.loginUsers.panel.allowLogin') }}
                            </button>
                        </div>
                        <p v-if="isRoot" class="text-[11px] text-amber-600">{{ t('security.loginUsers.panel.rootNote') }}</p>
                    </section>

                    <!-- Password -->
                    <section class="space-y-2 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold text-slate-800 dark:text-slate-200">{{ t('security.loginUsers.panel.passwordTitle') }}</h3>
                            <span class="rounded-full px-2 py-0.5 text-[11px] font-medium" :class="user.password_locked ? 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300' : (user.has_password ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300')">
                                {{ user.password_locked ? t('security.loginUsers.panel.locked') : (user.has_password ? t('security.loginUsers.panel.isSet') : t('security.loginUsers.panel.noPassword')) }}
                            </span>
                        </div>
                        <p class="text-xs text-slate-500">{{ t('security.loginUsers.panel.lockHelp') }}</p>
                        <div class="flex gap-2">
                            <div class="relative min-w-0 flex-1">
                                <input v-model="password" :type="showPassword ? 'text' : 'password'" autocomplete="new-password" :placeholder="t('security.loginUsers.panel.newPassword')" class="w-full rounded-lg border border-slate-300 px-3 py-2 pr-9 dark:border-slate-700 dark:bg-slate-800" />
                                <button type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400" :aria-label="showPassword ? t('security.loginUsers.panel.hidePassword') : t('security.loginUsers.panel.showPassword')" @click="showPassword = !showPassword"><i :class="showPassword ? 'bi bi-eye-slash' : 'bi bi-eye'"></i></button>
                            </div>
                            <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs dark:border-slate-700" :title="t('security.loginUsers.panel.generate')" @click="generatePassword"><i class="bi bi-magic"></i></button>
                            <button type="button" :disabled="busy || password.length < 6" class="rounded-lg bg-blue-600 px-3 py-2 font-medium text-white hover:bg-blue-700 disabled:opacity-50" @click="act('set_password', { password })"><i v-if="pending === 'set_password'" class="bi bi-arrow-repeat mr-1 inline-block animate-spin"></i>{{ pending === 'set_password' ? t('security.loginUsers.panel.saving') : t('security.loginUsers.panel.set') }}</button>
                        </div>
                        <button v-if="!user.password_locked" type="button" :disabled="busy" class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-700 hover:bg-red-50 disabled:opacity-50 dark:border-red-900 dark:text-red-300" @click="act('lock', {}, t('security.loginUsers.panel.lockConfirm', { name: user.name }))">
                            <i :class="pending === 'lock' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-lock'" class="mr-1"></i>{{ pending === 'lock' ? t('security.loginUsers.panel.locking') : t('security.loginUsers.panel.lock') }}
                        </button>
                        <button v-else type="button" :disabled="busy" class="rounded-lg border border-emerald-200 px-3 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-50 disabled:opacity-50 dark:border-emerald-900 dark:text-emerald-300" @click="act('unlock')">
                            <i :class="pending === 'unlock' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-unlock'" class="mr-1"></i>{{ pending === 'unlock' ? t('security.loginUsers.panel.unlocking') : t('security.loginUsers.panel.unlock') }}
                        </button>
                    </section>

                    <!-- Sessions -->
                    <section class="space-y-2 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold text-slate-800 dark:text-slate-200">{{ t('security.loginUsers.panel.sessionsTitle') }}</h3>
                            <span class="text-xs text-slate-500">{{ t('security.loginUsers.panel.sessionsInfo', { open: user.sessions, keys: user.ssh_keys }) }}</span>
                        </div>
                        <button type="button" :disabled="busy || isRoot || !user.sessions" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-700 hover:bg-amber-100 disabled:opacity-50 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300" @click="act('end_sessions', {}, t('security.loginUsers.panel.endConfirm', { name: user.name }))">
                            <i :class="pending === 'end_sessions' ? 'bi bi-arrow-repeat inline-block animate-spin' : 'bi bi-box-arrow-right'" class="mr-1"></i>{{ pending === 'end_sessions' ? t('security.loginUsers.panel.ending') : t('security.loginUsers.panel.endSessions') }}
                        </button>
                    </section>
                </div>
            </aside>
        </div>
    </Teleport>
</template>
