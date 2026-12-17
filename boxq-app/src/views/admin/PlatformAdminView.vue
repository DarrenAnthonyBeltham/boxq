<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { confirmDialog, promptDialog } from '../../composables/useDialog';
import { downloadBlob } from '../../utils/formatting';

interface SessionItem {
    id: string;
    name: string;
    abilities: string[];
    last_used_at?: string;
    created_at: string;
    is_current: boolean;
}

interface WebhookItem {
    id?: string;
    _id?: string;
    name: string;
    url: string;
    channel_type: string;
    events: string[];
    last_status_code?: number;
}

interface ErpItem {
    id?: string;
    _id?: string;
    provider: string;
    name: string;
    company_id?: string;
    last_synced_at?: string;
}

interface EntityItem {
    id?: string;
    _id?: string;
    code: string;
    name: string;
    legal_name: string;
    base_currency: string;
    default_tax_rate: number;
}

interface ApiKeyItem {
    id: string;
    name: string;
    abilities: string[];
    last_used_at?: string;
    expires_at?: string;
    created_at: string;
}

const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const isAdmin = computed(() => authStore.userRole === 'admin');
const isTwoFactorEnabled = computed(() => Boolean(authStore.currentUser?.two_factor_enabled));

const activeTab = ref<'security' | 'webhooks' | 'erp' | 'entities' | 'compliance'>('security');
const loading = ref(true);
const loadError = ref<string | null>(null);
const processing = ref(false);

// Security / 2FA / Sessions / SSO
const sessions = ref<SessionItem[]>([]);
const ssoProviders = ref<{ id: string; name: string; configured: boolean }[]>([]);
const totpSecret = ref('');
const totpUri = ref('');
const totpCode = ref('');
const recoveryCodes = ref<string[]>([]);

// Webhooks
const webhooks = ref<WebhookItem[]>([]);
const availableEvents = ref<string[]>([]);
const webhookForm = ref({
    name: '',
    url: '',
    channel_type: 'slack',
    events: ['requisition.approved', 'payment.completed'] as string[],
});
const newSigningSecret = ref('');

// ERP
const erpConnections = ref<ErpItem[]>([]);
const erpForm = ref({ provider: 'xero', name: '', base_url: '', company_id: '', api_key: '' });

// Entities & API Keys
const entities = ref<EntityItem[]>([]);
const entityForm = ref({ code: '', name: '', legal_name: '', tax_id: '', base_currency: 'IDR', default_tax_rate: 0.11 });
const apiKeys = ref<ApiKeyItem[]>([]);
const apiKeyName = ref('');
const apiKeyScopes = ref<string[]>(['v1:read']);
const newApiKey = ref('');

const loadAll = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const [sessRes, ssoRes, entRes] = await Promise.all([
            api.get('/security/sessions'),
            api.get('/auth/sso/providers'),
            api.get('/entities'),
        ]);
        sessions.value = sessRes.data || [];
        ssoProviders.value = ssoRes.data.providers || [];
        entities.value = entRes.data || [];

        if (isAdmin.value) {
            const [whRes, erpRes, keyRes] = await Promise.all([
                api.get('/integrations/webhooks'),
                api.get('/integrations/erp'),
                api.get('/integrations/api-keys').catch(() => ({ data: [] })),
            ]);
            webhooks.value = whRes.data.endpoints || [];
            availableEvents.value = whRes.data.available_events || [];
            erpConnections.value = erpRes.data.connections || [];
            apiKeys.value = keyRes.data || [];
        }
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Some platform settings could not be loaded.');
    } finally {
        loading.value = false;
    }
};

const start2faSetup = async () => {
    processing.value = true;
    try {
        const res = await api.post('/security/2fa/setup');
        totpSecret.value = res.data.secret;
        totpUri.value = res.data.otpauth_uri;
        toast.info('Add the secret to Google Authenticator / Authy, then verify with a 6-digit code.');
    } catch {
        toast.error('2FA setup failed.');
    } finally {
        processing.value = false;
    }
};

const confirm2fa = async () => {
    processing.value = true;
    try {
        const res = await api.post('/security/2fa/enable', { code: totpCode.value });
        recoveryCodes.value = res.data.recovery_codes || [];
        totpCode.value = '';
        totpSecret.value = '';
        totpUri.value = '';
        authStore.updateUser({ two_factor_enabled: true });
        toast.success('2FA enabled! Save your recovery codes.');
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Invalid code.'));
    } finally {
        processing.value = false;
    }
};

const disable2fa = async () => {
    const credential = await promptDialog({
        title: 'Disable Two-Factor Authentication',
        message: 'Enter your current account password OR a valid 6-digit authenticator code to disable 2FA:',
        placeholder: 'Password or 6-digit TOTP code',
        confirmText: 'Disable 2FA',
        required: true,
    });
    if (!credential?.trim()) return;
    const trimmed = credential.trim();
    const payload = /^\d{6}$/.test(trimmed) ? { code: trimmed } : { password: trimmed };
    processing.value = true;
    try {
        await api.post('/security/2fa/disable', payload);
        totpSecret.value = '';
        totpUri.value = '';
        recoveryCodes.value = [];
        authStore.updateUser({ two_factor_enabled: false });
        toast.success('2FA disabled.');
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to disable 2FA.'));
    } finally {
        processing.value = false;
    }
};

const revokeSession = async (id: string) => {
    const confirmed = await confirmDialog({
        title: 'Revoke Session',
        message: 'Sign out this device immediately?',
        confirmText: 'Revoke',
        danger: true,
    });
    if (!confirmed) return;
    processing.value = true;
    try {
        await api.delete(`/security/sessions/${id}`);
        toast.success('Session revoked.');
        await loadAll();
    } catch {
        toast.error('Failed to revoke session.');
    } finally {
        processing.value = false;
    }
};

const revokeOtherSessions = async () => {
    const confirmed = await confirmDialog({
        title: 'Revoke Other Sessions',
        message: 'Sign out all other active devices and sessions?',
        confirmText: 'Revoke All Others',
        danger: true,
    });
    if (!confirmed) return;
    processing.value = true;
    try {
        const res = await api.delete('/security/sessions');
        toast.success(`Revoked ${res.data.revoked} other session(s).`);
        await loadAll();
    } catch {
        toast.error('Failed to revoke other sessions.');
    } finally {
        processing.value = false;
    }
};

const toggleWebhookEvent = (ev: string) => {
    const idx = webhookForm.value.events.indexOf(ev);
    if (idx >= 0) webhookForm.value.events.splice(idx, 1);
    else webhookForm.value.events.push(ev);
};

const deleteWebhook = async (w: WebhookItem) => {
    const id = w.id || w._id;
    if (!id) return;
    const confirmed = await confirmDialog({
        title: 'Delete Webhook',
        message: `Remove webhook endpoint "${w.name}"?`,
        confirmText: 'Delete',
        danger: true,
    });
    if (!confirmed) return;
    processing.value = true;
    try {
        await api.delete(`/integrations/webhooks/${id}`);
        toast.success('Webhook deleted.');
        await loadAll();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to delete webhook.'));
    } finally {
        processing.value = false;
    }
};

const createWebhook = async () => {
    processing.value = true;
    try {
        const res = await api.post('/integrations/webhooks', webhookForm.value);
        newSigningSecret.value = res.data.signing_secret;
        webhookForm.value = { name: '', url: '', channel_type: 'slack', events: ['requisition.approved'] };
        toast.success('Webhook endpoint registered.');
        await loadAll();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to register webhook.'));
    } finally {
        processing.value = false;
    }
};

const testWebhook = async (w: WebhookItem) => {
    const id = w.id || w._id;
    if (!id) return;
    processing.value = true;
    try {
        const res = await api.post(`/integrations/webhooks/${id}/test`);
        if (res.data.ok) toast.success(`Webhook responded HTTP ${res.data.status_code}`);
        else toast.warning(`Webhook returned status ${res.data.status_code}: ${res.data.error || 'Error'}`);
    } catch {
        toast.error('Failed to send test webhook.');
    } finally {
        processing.value = false;
    }
};

const saveErp = async () => {
    processing.value = true;
    try {
        await api.post('/integrations/erp', erpForm.value);
        toast.success('ERP connection saved.');
        erpForm.value = { provider: 'xero', name: '', base_url: '', company_id: '', api_key: '' };
        await loadAll();
    } catch {
        toast.error('Failed to save ERP connection.');
    } finally {
        processing.value = false;
    }
};

const syncErp = async (c: ErpItem) => {
    const id = c.id || c._id;
    if (!id) return;
    processing.value = true;
    try {
        const res = await api.post(`/integrations/erp/${id}/sync`);
        toast.success(`Staged ${res.data.vendors_staged} vendors, ${res.data.bills_staged} bills, ${res.data.payments_staged} payments for ${res.data.provider.toUpperCase()}.`);
        await loadAll();
    } catch {
        toast.error('ERP sync failed.');
    } finally {
        processing.value = false;
    }
};

const saveEntity = async () => {
    processing.value = true;
    try {
        await api.post('/entities', entityForm.value);
        toast.success('Legal entity saved.');
        entityForm.value = { code: '', name: '', legal_name: '', tax_id: '', base_currency: 'IDR', default_tax_rate: 0.11 };
        await loadAll();
    } catch {
        toast.error('Failed to save entity.');
    } finally {
        processing.value = false;
    }
};

const createApiKey = async () => {
    if (!apiKeyName.value.trim() || apiKeyScopes.value.length === 0) return;
    processing.value = true;
    try {
        const res = await api.post('/integrations/api-keys', { name: apiKeyName.value.trim(), abilities: apiKeyScopes.value });
        newApiKey.value = res.data.plain_text_token;
        apiKeyName.value = '';
        toast.success('Public API v1 key created. Copy it now — it will not be shown again.');
        await loadAll();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to create API key.'));
    } finally {
        processing.value = false;
    }
};

const revokeApiKey = async (k: ApiKeyItem) => {
    const confirmed = await confirmDialog({
        title: 'Revoke API Key',
        message: `Immediately revoke API key "${k.name}"? Any integration using it will lose access.`,
        confirmText: 'Revoke',
        danger: true,
    });
    if (!confirmed) return;
    processing.value = true;
    try {
        await api.delete(`/integrations/api-keys/${k.id}`);
        toast.success('API key revoked.');
        await loadAll();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to revoke API key.'));
    } finally {
        processing.value = false;
    }
};

const downloadJson = (filename: string, data: unknown) => {
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
    downloadBlob(blob, filename);
};

const downloadAuditExport = async () => {
    processing.value = true;
    try {
        const res = await api.get('/compliance/audit-export');
        downloadJson(`boxq_audit_manifest_${new Date().toISOString().slice(0, 10)}.json`, res.data);
        toast.success(`Exported ${res.data.record_count} audit logs (SHA-256 verified).`);
    } catch {
        toast.error('Failed to export audit logs.');
    } finally {
        processing.value = false;
    }
};

const downloadMyData = async () => {
    processing.value = true;
    try {
        const res = await api.get('/compliance/my-data');
        downloadJson(`boxq_personal_data_${new Date().toISOString().slice(0, 10)}.json`, res.data);
        toast.success('Personal data export downloaded (PDPA/GDPR).');
    } catch {
        toast.error('Failed to export personal data.');
    } finally {
        processing.value = false;
    }
};

onMounted(() => loadAll());
</script>

<script lang="ts">
export default { name: 'PlatformAdminView' };
</script>

<template>
    <MainLayout>
        <div class="mb-4">
            <h3 class="fw-bold text-dark mb-1">{{ t('platform.title') }}</h3>
            <p class="text-muted mb-0">{{ t('platform.subtitle') }}</p>
        </div>

        <ul class="nav nav-pills mb-4 gap-2 flex-wrap">
            <li class="nav-item"><button class="nav-link fw-bold" :class="{ active: activeTab === 'security' }" @click="activeTab = 'security'">Security, 2FA &amp; Sessions</button></li>
            <li v-if="isAdmin" class="nav-item"><button class="nav-link fw-bold" :class="{ active: activeTab === 'webhooks' }" @click="activeTab = 'webhooks'">Webhooks &amp; Slack/Teams</button></li>
            <li v-if="isAdmin" class="nav-item"><button class="nav-link fw-bold" :class="{ active: activeTab === 'erp' }" @click="activeTab = 'erp'">Accounting / ERP</button></li>
            <li v-if="isAdmin" class="nav-item"><button class="nav-link fw-bold" :class="{ active: activeTab === 'entities' }" @click="activeTab = 'entities'">Entities &amp; Public API</button></li>
            <li class="nav-item"><button class="nav-link fw-bold" :class="{ active: activeTab === 'compliance' }" @click="activeTab = 'compliance'">Audit &amp; PDPA/GDPR</button></li>
        </ul>

        <AsyncState :loading="loading" :error="loadError" @retry="loadAll">
        <!-- TAB 1: SECURITY -->
        <div v-if="activeTab === 'security'" class="row g-4">
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold mb-0"><i class="fa-solid fa-shield-halved me-2 text-primary"></i>Two-Factor Authentication (TOTP)</h6>
                        <span class="badge" :class="isTwoFactorEnabled ? 'bg-success' : 'bg-secondary'">{{ isTwoFactorEnabled ? 'Enabled' : 'Disabled' }}</span>
                    </div>
                    <p class="small text-muted">Protect approvals and disbursements with Google Authenticator or Authy.</p>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <button v-if="!isTwoFactorEnabled" @click="start2faSetup" class="btn btn-dark btn-sm fw-bold" :disabled="processing">Generate 2FA Secret</button>
                        <button v-if="isTwoFactorEnabled" @click="disable2fa" class="btn btn-outline-danger btn-sm" :disabled="processing">Disable 2FA</button>
                    </div>
                    <div v-if="totpSecret" class="bg-light p-3 rounded border small mb-3">
                        <div class="mb-1"><strong>Secret Key:</strong> <code class="user-select-all">{{ totpSecret }}</code></div>
                        <div class="text-muted text-break mb-2" style="font-size: 0.72rem;">OTPAuth URI: <code class="user-select-all">{{ totpUri }}</code></div>
                        <div class="input-group input-group-sm">
                            <input v-model="totpCode" type="text" maxlength="6" class="form-control" placeholder="Enter 6-digit code">
                            <button @click="confirm2fa" class="btn btn-success fw-bold" :disabled="processing || totpCode.length !== 6">Verify &amp; Enable</button>
                        </div>
                    </div>
                    <div v-if="recoveryCodes.length > 0" class="alert alert-warning small mb-0">
                        <strong>Save these recovery codes securely:</strong>
                        <div class="font-monospace mt-1">{{ recoveryCodes.join('  ·  ') }}</div>
                    </div>
                </div>

                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3"><i class="fa-solid fa-key me-2"></i>SSO Providers (Google / Microsoft / SAML)</h6>
                    <div class="d-flex flex-column gap-2 small">
                        <div v-for="p in ssoProviders" :key="p.id" class="d-flex justify-content-between align-items-center p-2 px-3 bg-light rounded">
                            <span class="fw-bold">{{ p.name }}</span>
                            <span class="badge" :class="p.configured ? 'bg-success' : 'bg-secondary'">{{ p.configured ? 'Configured' : 'Set env credentials' }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card border-0 shadow-sm p-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h6 class="fw-bold mb-0"><i class="fa-solid fa-laptop me-2"></i>Active Sessions &amp; Devices</h6>
                        <button @click="revokeOtherSessions" class="btn btn-sm btn-outline-danger" :disabled="processing">Revoke Other Sessions</button>
                    </div>
                    <div class="list-group list-group-flush small">
                        <div v-for="s in sessions" :key="s.id" class="list-group-item px-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div style="min-width: 0;">
                                <div class="fw-bold">{{ s.name }} <span v-if="s.is_current" class="badge bg-success ms-1">Current</span></div>
                                <div class="text-muted">Created {{ new Date(s.created_at).toLocaleString() }}</div>
                            </div>
                            <button v-if="!s.is_current" @click="revokeSession(s.id)" class="btn btn-sm btn-outline-secondary" :disabled="processing">Revoke</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 2: WEBHOOKS & SLACK/TEAMS -->
        <div v-if="activeTab === 'webhooks' && isAdmin" class="row g-4">
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3">Add Webhook / Slack / Teams Endpoint</h6>
                    <div class="mb-2"><label class="form-label small fw-bold text-secondary">Name</label><input v-model="webhookForm.name" class="form-control form-control-sm" placeholder="Finance Slack Channel"></div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">Channel Type</label>
                        <select v-model="webhookForm.channel_type" class="form-select form-select-sm">
                            <option value="slack">Slack Incoming Webhook</option>
                            <option value="teams">Microsoft Teams Webhook</option>
                            <option value="generic">Generic Signed REST Webhook</option>
                        </select>
                    </div>
                    <div class="mb-3"><label class="form-label small fw-bold text-secondary">Target URL</label><input v-model="webhookForm.url" type="url" class="form-control form-control-sm" placeholder="https://hooks.slack.com/services/..."></div>
                    <div v-if="availableEvents.length > 0" class="mb-3">
                        <label class="form-label small fw-bold text-secondary">Subscribed Events</label>
                        <div class="d-flex flex-wrap gap-2">
                            <label v-for="ev in availableEvents" :key="ev" class="form-check form-check-inline small m-0">
                                <input type="checkbox" class="form-check-input" :checked="webhookForm.events.includes(ev)" @change="toggleWebhookEvent(ev)">
                                <span class="form-check-label font-monospace">{{ ev }}</span>
                            </label>
                        </div>
                    </div>
                    <button @click="createWebhook" class="btn btn-dark btn-sm w-100 fw-bold" :disabled="processing || !webhookForm.name || !webhookForm.url || webhookForm.events.length === 0">Register Webhook</button>
                    <div v-if="newSigningSecret" class="alert alert-info small mt-3 mb-0">
                        <strong>HMAC Signing Secret:</strong> <code class="user-select-all">{{ newSigningSecret }}</code>
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3">Registered Endpoints ({{ webhooks.length }})</h6>
                    <div v-for="w in webhooks" :key="w.id || w._id" class="border rounded p-3 mb-2 d-flex justify-content-between align-items-center flex-wrap gap-2 small">
                        <div class="flex-grow-1" style="min-width: 0;">
                            <div class="fw-bold">{{ w.name }} <span class="badge bg-dark text-uppercase ms-1">{{ w.channel_type }}</span></div>
                            <div class="text-muted text-truncate">{{ w.url }}</div>
                        </div>
                        <div class="d-flex gap-1 flex-shrink-0">
                            <button @click="testWebhook(w)" class="btn btn-sm btn-outline-primary" :disabled="processing">Send Test</button>
                            <button @click="deleteWebhook(w)" class="btn btn-sm btn-outline-danger" :disabled="processing" aria-label="Delete webhook"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <div v-if="webhooks.length === 0" class="text-muted small text-center py-3">No webhook endpoints registered yet.</div>
                </div>
            </div>
        </div>

        <!-- TAB 3: ACCOUNTING / ERP -->
        <div v-if="activeTab === 'erp' && isAdmin" class="row g-4">
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3">Connect Accounting / ERP System</h6>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">ERP Provider</label>
                        <select v-model="erpForm.provider" class="form-select form-select-sm">
                            <option value="xero">Xero</option>
                            <option value="quickbooks">QuickBooks Online</option>
                            <option value="accurate">Accurate Online (Indonesia)</option>
                            <option value="odoo">Odoo ERP</option>
                            <option value="sap">SAP Business One / S4</option>
                        </select>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-bold text-secondary">Connection Name</label><input v-model="erpForm.name" class="form-control form-control-sm" placeholder="PT BoxQ Indonesia Production"></div>
                    <div class="mb-2"><label class="form-label small fw-bold text-secondary">Base API URL (Optional)</label><input v-model="erpForm.base_url" type="url" class="form-control form-control-sm" placeholder="https://api.xero.com/api.xro/2.0"></div>
                    <div class="mb-2"><label class="form-label small fw-bold text-secondary">Company / Tenant ID</label><input v-model="erpForm.company_id" class="form-control form-control-sm"></div>
                    <div class="mb-3"><label class="form-label small fw-bold text-secondary">API Key / OAuth Token (Encrypted at rest)</label><input v-model="erpForm.api_key" type="password" class="form-control form-control-sm"></div>
                    <button @click="saveErp" class="btn btn-dark btn-sm w-100 fw-bold" :disabled="processing || !erpForm.name">Save ERP Connection</button>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3">Connected ERPs ({{ erpConnections.length }})</h6>
                    <div v-for="c in erpConnections" :key="c.id || c._id" class="border rounded p-3 mb-2 d-flex justify-content-between align-items-center flex-wrap gap-2 small">
                        <div style="min-width: 0;">
                            <div class="fw-bold">{{ c.name }} <span class="badge bg-primary text-uppercase ms-1">{{ c.provider }}</span></div>
                            <div class="text-muted">Last synced: {{ c.last_synced_at ? new Date(c.last_synced_at).toLocaleString() : 'Never' }}</div>
                        </div>
                        <button @click="syncErp(c)" class="btn btn-sm btn-outline-dark fw-bold flex-shrink-0" :disabled="processing">Sync Bills &amp; Vendors</button>
                    </div>
                    <div v-if="erpConnections.length === 0" class="text-muted small text-center py-3">No ERP connections configured yet.</div>
                </div>
            </div>
        </div>

        <!-- TAB 4: ENTITIES & PUBLIC API -->
        <div v-if="activeTab === 'entities' && isAdmin" class="row g-4">
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3">Multi-Entity Legal Companies</h6>
                    <div class="row g-2 mb-3">
                        <div class="col-12 col-sm-4"><input v-model="entityForm.code" class="form-control form-control-sm" placeholder="Code (ID-HQ)"></div>
                        <div class="col-12 col-sm-4"><input v-model="entityForm.name" class="form-control form-control-sm" placeholder="Short Name"></div>
                        <div class="col-12 col-sm-4">
                            <select v-model="entityForm.base_currency" class="form-select form-select-sm">
                                <option value="IDR">IDR</option><option value="USD">USD</option><option value="SGD">SGD</option><option value="EUR">EUR</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6"><input v-model="entityForm.legal_name" class="form-control form-control-sm" placeholder="Full Legal Entity Name"></div>
                        <div class="col-6 col-sm-3"><input v-model="entityForm.tax_id" class="form-control form-control-sm" placeholder="Tax ID / NPWP"></div>
                        <div class="col-6 col-sm-3"><input v-model.number="entityForm.default_tax_rate" type="number" step="0.01" min="0" max="1" class="form-control form-control-sm" placeholder="Tax (0.11)"></div>
                        <div class="col-12"><button @click="saveEntity" class="btn btn-dark btn-sm w-100 fw-bold" :disabled="processing || !entityForm.code || !entityForm.name || !entityForm.legal_name">Add Entity</button></div>
                    </div>
                    <div v-for="e in entities" :key="e.id || e._id" class="border rounded p-2 px-3 mb-2 d-flex justify-content-between align-items-center flex-wrap gap-2 small">
                        <div><strong>{{ e.code }}</strong> — {{ e.legal_name }}</div>
                        <span class="badge bg-light text-dark border">{{ e.base_currency }} · Tax {{ Math.round(e.default_tax_rate * 100) }}%</span>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-2">Public REST API v1 Keys</h6>
                    <p class="small text-muted">Endpoints: <code>/api/v1/requisitions</code>, <code>/api/v1/purchase-orders</code>, <code>/api/v1/vendors</code>, <code>/api/v1/invoices</code>, <code>/api/v1/payments</code></p>
                    <div class="d-flex gap-3 mb-2 small">
                        <label class="form-check">
                            <input v-model="apiKeyScopes" type="checkbox" value="v1:read" class="form-check-input">
                            <span class="form-check-label font-monospace">v1:read</span>
                        </label>
                        <label class="form-check">
                            <input v-model="apiKeyScopes" type="checkbox" value="v1:write" class="form-check-input">
                            <span class="form-check-label font-monospace">v1:write</span>
                        </label>
                    </div>
                    <div class="input-group input-group-sm mb-3">
                        <input v-model="apiKeyName" class="form-control" placeholder="Key label (e.g. BI Warehouse Sync)">
                        <button @click="createApiKey" class="btn btn-dark fw-bold" :disabled="processing || !apiKeyName.trim() || apiKeyScopes.length === 0">Generate Key</button>
                    </div>
                    <div v-if="newApiKey" class="alert alert-warning small mb-3">
                        <strong>Bearer Token (copy now):</strong><br>
                        <code class="user-select-all">{{ newApiKey }}</code>
                    </div>
                    <div v-if="apiKeys.length > 0" class="list-group list-group-flush small">
                        <div v-for="k in apiKeys" :key="k.id" class="list-group-item px-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div>
                                <div class="fw-bold">{{ k.name.replace(/^api_key:/, '') }}</div>
                                <div class="text-muted">Scopes: <span class="font-monospace">{{ k.abilities.join(', ') }}</span></div>
                            </div>
                            <button @click="revokeApiKey(k)" class="btn btn-sm btn-outline-danger" :disabled="processing">Revoke</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 5: AUDIT & PDPA/GDPR -->
        <div v-if="activeTab === 'compliance'" class="row g-4">
            <div class="col-md-6" v-if="isAdmin">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-2"><i class="fa-solid fa-file-shield me-2 text-primary"></i>Tamper-Evident Audit Export</h6>
                    <p class="small text-muted">Downloads SOC2 audit logs bundled with a SHA-256 cryptographic manifest hash.</p>
                    <button @click="downloadAuditExport" class="btn btn-dark btn-sm fw-bold" :disabled="processing">Download Audit Export (JSON + SHA-256)</button>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-2"><i class="fa-solid fa-user-shield me-2 text-success"></i>PDPA / GDPR Personal Data Export</h6>
                    <p class="small text-muted">Export your profile and requisition activity record under Subject Access Request rights.</p>
                    <button @click="downloadMyData" class="btn btn-outline-success btn-sm fw-bold" :disabled="processing">Download My Personal Data</button>
                </div>
            </div>
        </div>
        </AsyncState>
    </MainLayout>
</template>
