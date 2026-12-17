<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useToast } from 'vue-toastification';
import { Bar } from 'vue-chartjs';
import { Chart as ChartJS, Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale } from 'chart.js';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { formatMoney, formatShortId, getBatchStatusBadge, openBlobInNewTab } from '../../utils/formatting';

ChartJS.register(Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale);

interface PaymentRecord {
    id: string;
    requisition_id: string;
    batch_id?: string | null;
    external_id: string;
    payment_method: string;
    amount: number;
    currency: string;
    account_name?: string;
    bank_code?: string;
    status: string;
    scheduled_for?: string;
    due_date?: string;
    failure_reason?: string;
    retry_count: number;
    reconciled_at?: string;
    created_at: string;
}

interface PaymentBatch {
    id?: string;
    _id?: string;
    batch_number: string;
    currency: string;
    total_amount: number;
    payment_count: number;
    status: string;
    scheduled_date?: string;
    created_by_name?: string;
    approved_by_name?: string;
}

interface BankLine {
    id?: string;
    _id?: string;
    transaction_date: string;
    reference: string;
    description: string;
    amount: number;
    currency: string;
    status: string;
    matched_payment_id?: string;
}

interface ForecastData {
    as_of: string;
    display_currency?: string;
    usd_idr_rate?: number | null;
    total_scheduled_outflow: number;
    buckets: Record<string, number>;
    by_currency?: Record<string, { total: number }>;
    weekly_series: { label: string; amount: number }[];
}

interface PayableRequisition {
    id?: string;
    _id?: string;
    department: string;
    vendor_account_name?: string;
    status: string;
    currency: string;
    total_price: number;
    amount_paid?: number;
    exchange_rate?: number;
}

const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const canManage = computed(() => ['admin', 'finance'].includes(authStore.userRole));

const activeTab = ref<'payments' | 'batches' | 'reconciliation' | 'forecast'>('payments');
const payments = ref<PaymentRecord[]>([]);
const batches = ref<PaymentBatch[]>([]);
const bankLines = ref<BankLine[]>([]);
const forecast = ref<ForecastData | null>(null);
const loading = ref(true);
const loadError = ref<string | null>(null);
const forecastError = ref<string | null>(null);
const processing = ref(false);
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });
const selectedPaymentIds = ref<string[]>([]);
const manualMatchSelection = ref<Record<string, string>>({});

const showScheduleModal = ref(false);
const payableReqs = ref<PayableRequisition[]>([]);
const defaultScheduleForm = () => ({
    requisition_id: '',
    amount: 0,
    currency: 'IDR',
    scheduled_for: new Date().toISOString().slice(0, 10),
    payment_method: 'bank_transfer',
    notes: '',
});
const scheduleForm = ref(defaultScheduleForm());

const openScheduleModal = async () => {
    scheduleForm.value = defaultScheduleForm();
    showScheduleModal.value = true;
    try {
        const res = await api.get('/requisitions', { params: { per_page: 100 } });
        const list: PayableRequisition[] = Array.isArray(res.data) ? res.data : (res.data?.data || []);
        payableReqs.value = list.filter(r =>
            ['Received', 'Partially Paid', 'Payment Failed'].includes(r.status)
        );
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to load payable requisitions.'));
    }
};

const onSelectPayableReq = () => {
    const req = payableReqs.value.find(r => (r.id || r._id) === scheduleForm.value.requisition_id);
    if (!req) return;
    scheduleForm.value.currency = req.currency || 'IDR';
    const rate = req.exchange_rate || 15500;
    const paidInReqCurrency = req.currency === 'USD'
        ? ((req.amount_paid || 0) / rate)
        : (req.amount_paid || 0);
    const remaining = Math.max(0, Number(req.total_price || 0) - paidInReqCurrency);
    scheduleForm.value.amount = Math.round(remaining * 100) / 100;
};

const stmtForm = ref({
    transaction_date: new Date().toISOString().slice(0, 10),
    reference: '',
    description: '',
    amount: 0,
    currency: 'IDR',
});

const fetchPayments = async (page = 1) => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get('/payments', { params: { page } });
        payments.value = res.data.data || [];
        const meta = res.data.meta || res.data;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? payments.value.length,
        };
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Failed to load payments.');
    } finally {
        loading.value = false;
    }
};

const fetchBatches = async () => {
    try {
        const res = await api.get('/payment-batches');
        batches.value = res.data || [];
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to load payment batches.'));
    }
};

const fetchReconciliation = async () => {
    try {
        const res = await api.get('/reconciliation/lines');
        bankLines.value = res.data || [];
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to load bank statement lines.'));
    }
};

const fetchForecast = async () => {
    forecastError.value = null;
    try {
        const res = await api.get('/payments/cash-flow-forecast');
        forecast.value = res.data;
    } catch (e: unknown) {
        forecastError.value = extractApiError(e, 'Failed to load cash-flow forecast.');
    }
};

const schedulePayment = async () => {
    processing.value = true;
    try {
        await api.post('/payments/schedule', scheduleForm.value);
        toast.success('Payment scheduled.');
        showScheduleModal.value = false;
        scheduleForm.value = defaultScheduleForm();
        await Promise.all([fetchPayments(1), fetchForecast()]);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Scheduling failed.'));
    } finally {
        processing.value = false;
    }
};

const retryPayment = async (p: PaymentRecord) => {
    processing.value = true;
    try {
        await api.post(`/payments/${p.id}/retry`);
        toast.success('Payment retry queued.');
        await fetchPayments(pagination.value.current_page);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Retry failed.'));
    } finally {
        processing.value = false;
    }
};

const downloadRemittance = async (p: PaymentRecord) => {
    try {
        const res = await api.get(`/payments/${p.id}/remittance-pdf`, { responseType: 'blob' });
        openBlobInNewTab(new Blob([res.data], { type: 'application/pdf' }));
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to download remittance advice.'));
    }
};

const createBatchFromSelection = async () => {
    if (selectedPaymentIds.value.length === 0) return;
    const chosen = payments.value.filter(p => selectedPaymentIds.value.includes(p.id));
    const currencies = new Set(chosen.map(p => (p.currency || 'IDR').toUpperCase()));
    if (currencies.size > 1) {
        toast.warning('All payments in a batch must share the same currency.');
        return;
    }
    processing.value = true;
    try {
        await api.post('/payment-batches', { payment_ids: selectedPaymentIds.value });
        toast.success('Payment batch created.');
        selectedPaymentIds.value = [];
        activeTab.value = 'batches';
        await Promise.all([fetchBatches(), fetchPayments(1)]);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to create batch.'));
    } finally {
        processing.value = false;
    }
};

const approveBatch = async (b: PaymentBatch) => {
    const id = b.id || b._id;
    if (!id) return;
    processing.value = true;
    try {
        await api.post(`/payment-batches/${id}/approve`);
        toast.success('Batch approved.');
        await fetchBatches();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to approve batch.'));
    } finally {
        processing.value = false;
    }
};

const executeBatch = async (b: PaymentBatch) => {
    const id = b.id || b._id;
    if (!id) return;
    processing.value = true;
    try {
        await api.post(`/payment-batches/${id}/execute`);
        toast.success('Batch execution finished.');
        await Promise.all([fetchBatches(), fetchPayments(1)]);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Execution failed.'));
    } finally {
        processing.value = false;
    }
};

const importSingleBankLine = async () => {
    processing.value = true;
    try {
        const res = await api.post('/reconciliation/import', { lines: [stmtForm.value] });
        toast.success(`Imported ${res.data.imported} line(s); auto-matched: ${res.data.auto_matched}.`);
        stmtForm.value = { transaction_date: new Date().toISOString().slice(0, 10), reference: '', description: '', amount: 0, currency: stmtForm.value.currency };
        await Promise.all([fetchReconciliation(), fetchPayments(1)]);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to import bank statement line.'));
    } finally {
        processing.value = false;
    }
};

const unreconciledPaymentsFor = (currency: string) =>
    payments.value.filter(p =>
        p.status === 'completed' &&
        !p.reconciled_at &&
        (p.currency || 'IDR').toUpperCase() === (currency || 'IDR').toUpperCase()
    );

const matchBankLineManually = async (line: BankLine) => {
    const lineId = line.id || line._id;
    if (!lineId) return;
    const paymentId = manualMatchSelection.value[lineId];
    if (!paymentId) return;
    processing.value = true;
    try {
        await api.post('/reconciliation/match', { line_id: lineId, payment_id: paymentId });
        toast.success('Bank line manually reconciled with payment.');
        delete manualMatchSelection.value[lineId];
        await Promise.all([fetchReconciliation(), fetchPayments(pagination.value.current_page)]);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to match bank line.'));
    } finally {
        processing.value = false;
    }
};

const chartData = computed(() => ({
    labels: (forecast.value?.weekly_series || []).map(w => w.label),
    datasets: [
        {
            label: 'Projected Weekly Outflow',
            backgroundColor: '#0d6efd',
            borderRadius: 6,
            data: (forecast.value?.weekly_series || []).map(w => w.amount),
        },
    ],
}));

const toggleSelect = (id: string) => {
    const idx = selectedPaymentIds.value.indexOf(id);
    if (idx >= 0) selectedPaymentIds.value.splice(idx, 1);
    else selectedPaymentIds.value.push(id);
};

onMounted(async () => {
    await Promise.all([fetchPayments(1), fetchBatches(), fetchReconciliation(), fetchForecast()]);
});
</script>

<script lang="ts">
export default { name: 'PaymentsHubView' };
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('payments.title') }}</h3>
                <p class="text-muted mb-0">{{ t('payments.subtitle') }}</p>
            </div>
            <div class="d-flex gap-2">
                <button v-if="canManage && selectedPaymentIds.length > 0" @click="createBatchFromSelection" class="btn btn-primary btn-sm fw-bold" :disabled="processing">
                    <i class="fa-solid fa-layer-group me-1"></i>Batch Selected ({{ selectedPaymentIds.length }})
                </button>
                <button v-if="canManage" @click="openScheduleModal" class="btn btn-dark btn-sm fw-bold px-3">
                    <i class="fa-solid fa-calendar-plus me-1"></i>Schedule Payment
                </button>
            </div>
        </div>

        <ul class="nav nav-pills mb-4 gap-2 flex-wrap">
            <li class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeTab === 'payments' }" @click="activeTab = 'payments'">Payments &amp; Retries</button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeTab === 'batches' }" @click="activeTab = 'batches'">Payment Batches ({{ batches.length }})</button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeTab === 'reconciliation' }" @click="activeTab = 'reconciliation'">Bank Reconciliation</button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeTab === 'forecast' }" @click="activeTab = 'forecast'">Cash-Flow Forecast</button>
            </li>
        </ul>

        <!-- Tab 1: Payments -->
        <div v-if="activeTab === 'payments'" class="card border-0 shadow-sm rounded-3">
            <AsyncState
                :loading="loading"
                :error="loadError"
                :empty="payments.length === 0"
                empty-title="No payment records found"
                empty-icon="fa-money-bill-transfer"
                @retry="fetchPayments(pagination.current_page)"
            >
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light small text-uppercase text-muted">
                            <tr>
                                <th class="ps-4" style="width: 40px;"></th>
                                <th>Reference</th>
                                <th>Payee / Bank</th>
                                <th>Scheduled / Due</th>
                                <th class="text-end">Amount</th>
                                <th>Status</th>
                                <th class="pe-4 text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in payments" :key="p.id">
                                <td class="ps-4">
                                    <input
                                        v-if="['scheduled', 'failed'].includes(p.status) && !p.batch_id"
                                        type="checkbox"
                                        class="form-check-input"
                                        :checked="selectedPaymentIds.includes(p.id)"
                                        @change="toggleSelect(p.id)"
                                    >
                                </td>
                                <td class="font-monospace small">
                                    {{ p.external_id ? p.external_id.slice(0, 22) : '—' }}
                                    <span v-if="p.batch_id" class="badge bg-light text-muted border ms-1">Batched</span>
                                </td>
                                <td class="small">
                                    <div class="fw-bold">{{ p.account_name || 'Vendor' }}</div>
                                    <div class="text-muted">{{ p.bank_code || p.payment_method }}</div>
                                </td>
                                <td class="small text-muted">{{ p.scheduled_for || p.due_date || '—' }}</td>
                                <td class="text-end fw-bold">{{ formatMoney(p.amount, p.currency) }}</td>
                                <td>
                                    <span class="badge text-uppercase" :class="p.status === 'completed' || p.status === 'reconciled' ? 'bg-success' : (p.status === 'failed' ? 'bg-danger' : 'bg-warning text-dark')">
                                        {{ p.status }}
                                    </span>
                                    <div v-if="p.failure_reason" class="text-danger small">{{ p.failure_reason }}</div>
                                </td>
                                <td class="pe-4 text-end">
                                    <button v-if="canManage && p.status === 'failed'" @click="retryPayment(p)" class="btn btn-sm btn-outline-danger me-1" :disabled="processing">
                                        Retry
                                    </button>
                                    <button v-if="['completed', 'reconciled'].includes(p.status)" @click="downloadRemittance(p)" class="btn btn-sm btn-outline-dark">
                                        <i class="fa-solid fa-file-pdf me-1"></i>Remittance
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <PaginationBar :current-page="pagination.current_page" :last-page="pagination.last_page" :total="pagination.total" @change="fetchPayments" />
            </AsyncState>
        </div>

        <!-- Tab 2: Batches -->
        <div v-if="activeTab === 'batches'" class="card border-0 shadow-sm rounded-3">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light small text-uppercase text-muted">
                        <tr>
                            <th class="ps-4">Batch #</th>
                            <th>Items</th>
                            <th class="text-end">Total</th>
                            <th>Status</th>
                            <th>Created / Approved</th>
                            <th class="pe-4 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="b in batches" :key="b.id || b._id">
                            <td class="ps-4 font-monospace fw-bold">{{ b.batch_number }}</td>
                            <td>{{ b.payment_count }} payments</td>
                            <td class="text-end fw-bold">{{ formatMoney(b.total_amount, b.currency) }}</td>
                            <td><span class="badge text-uppercase" :class="getBatchStatusBadge(b.status)">{{ b.status.replace(/_/g, ' ') }}</span></td>
                            <td class="small text-muted">{{ b.created_by_name }} <span v-if="b.approved_by_name">/ App: {{ b.approved_by_name }}</span></td>
                            <td class="pe-4 text-end">
                                <button v-if="canManage && b.status === 'draft'" @click="approveBatch(b)" class="btn btn-sm btn-outline-success me-1" :disabled="processing">Approve</button>
                                <button v-if="canManage && ['approved', 'partially_failed'].includes(b.status)" @click="executeBatch(b)" class="btn btn-sm btn-dark fw-bold" :disabled="processing">Execute Batch</button>
                            </td>
                        </tr>
                        <tr v-if="batches.length === 0"><td colspan="6" class="text-center py-5 text-muted">No payment batches created yet. Select scheduled payments to batch them.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Tab 3: Bank Reconciliation -->
        <div v-if="activeTab === 'reconciliation'" class="row g-4">
            <div class="col-lg-4" v-if="canManage">
                <div class="card border-0 shadow-sm p-4">
                    <h6 class="fw-bold mb-3">Import Bank Statement Line</h6>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">Transaction Date</label>
                        <input v-model="stmtForm.transaction_date" type="date" class="form-control form-control-sm">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">Bank Reference / External ID</label>
                        <input v-model="stmtForm.reference" type="text" class="form-control form-control-sm" placeholder="Matches payment ref...">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">Description</label>
                        <input v-model="stmtForm.description" type="text" class="form-control form-control-sm" placeholder="Vendor disbursement...">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label class="form-label small fw-bold text-secondary">Amount</label>
                            <input v-model.number="stmtForm.amount" type="number" min="0" step="0.01" class="form-control form-control-sm">
                        </div>
                        <div class="col-5">
                            <label class="form-label small fw-bold text-secondary">Currency</label>
                            <select v-model="stmtForm.currency" class="form-select form-select-sm">
                                <option value="IDR">IDR</option>
                                <option value="USD">USD</option>
                            </select>
                        </div>
                    </div>
                    <button @click="importSingleBankLine" class="btn btn-dark btn-sm w-100 fw-bold" :disabled="processing || stmtForm.amount <= 0">
                        Import &amp; Auto-Match
                    </button>
                </div>
            </div>
            <div :class="canManage ? 'col-lg-8' : 'col-12'">
                <div class="card border-0 shadow-sm">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="bg-light text-uppercase text-muted">
                                <tr><th class="ps-4">Date</th><th>Reference</th><th>Description</th><th class="text-end">Amount</th><th class="pe-4">Status / Match</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="l in bankLines" :key="l.id || l._id">
                                    <td class="ps-4">{{ l.transaction_date }}</td>
                                    <td class="font-monospace">{{ l.reference || '—' }}</td>
                                    <td>{{ l.description }}</td>
                                    <td class="text-end fw-bold">{{ formatMoney(l.amount, l.currency) }}</td>
                                    <td class="pe-4">
                                        <span class="badge" :class="l.status === 'matched' ? 'bg-success' : 'bg-warning text-dark'">{{ l.status }}</span>
                                        <div v-if="canManage && l.status !== 'matched'" class="d-flex gap-1 mt-1">
                                            <select
                                                v-model="manualMatchSelection[(l.id || l._id) as string]"
                                                class="form-select form-select-sm"
                                                style="min-width: 160px;"
                                            >
                                                <option value="">Select payment...</option>
                                                <option
                                                    v-for="cand in unreconciledPaymentsFor(l.currency)"
                                                    :key="cand.id"
                                                    :value="cand.id"
                                                >
                                                    {{ cand.external_id?.slice(0, 14) || cand.id.slice(-6) }} · {{ formatMoney(cand.amount, cand.currency) }}
                                                </option>
                                            </select>
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-primary fw-bold"
                                                :disabled="processing || !manualMatchSelection[(l.id || l._id) as string]"
                                                @click="matchBankLineManually(l)"
                                            >
                                                Match
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="bankLines.length === 0"><td colspan="5" class="text-center py-4 text-muted">No bank statement lines imported yet.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 4: Cash-Flow Forecast -->
        <div v-if="activeTab === 'forecast'">
            <AsyncState
                :loading="!forecast && !forecastError"
                :error="forecastError"
                :empty="false"
                @retry="fetchForecast"
            >
                <div v-if="forecast">
            <div v-if="forecast.by_currency && Object.keys(forecast.by_currency).length > 0" class="d-flex flex-wrap gap-2 align-items-center mb-3">
                <span class="small fw-bold text-muted text-uppercase">Native Currency Totals:</span>
                <span v-for="(info, curr) in forecast.by_currency" :key="curr" class="badge bg-light text-dark border px-3 py-2">
                    {{ formatMoney(info.total, String(curr)) }}
                </span>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-6 col-sm-4 col-lg-2" v-for="(val, key) in forecast.buckets" :key="key">
                    <div class="card border-0 shadow-sm p-3 h-100">
                        <div class="small text-muted text-uppercase fw-bold">{{ String(key).replace(/_/g, ' ') }}</div>
                        <div class="fs-5 fw-bold mt-1" :class="key === 'overdue' && val > 0 ? 'text-danger' : 'text-dark'">
                            {{ formatMoney(val, forecast.display_currency === 'MIXED' ? 'USD' : (forecast.display_currency || 'USD')) }}
                        </div>
                    </div>
                </div>
            </div>
            <div class="card border-0 shadow-sm p-4">
                <h6 class="fw-bold mb-3">12-Week Projected Payment Outflows ({{ forecast.display_currency || 'USD' }} Equivalent)</h6>
                <div style="height: 300px;">
                    <Bar :data="chartData" :options="{ responsive: true, maintainAspectRatio: false }" />
                </div>
            </div>
                </div>
            </AsyncState>
        </div>

        <!-- Schedule Payment Modal -->
        <div v-if="showScheduleModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showScheduleModal" class="modal d-block" tabindex="-1" @click.self="showScheduleModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Schedule Partial / Full Payment</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showScheduleModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Requisition / Order</label>
                            <select v-model="scheduleForm.requisition_id" @change="onSelectPayableReq" class="form-select">
                                <option value="" disabled>Select payable requisition...</option>
                                <option v-for="r in payableReqs" :key="r.id || r._id" :value="r.id || r._id">
                                    #{{ formatShortId(r.id || r._id) }} — {{ r.vendor_account_name || r.department }} ({{ formatMoney(r.total_price, r.currency) }} · {{ r.status }})
                                </option>
                            </select>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-12 col-sm-5">
                                <label class="form-label small fw-bold text-secondary">Amount</label>
                                <input v-model.number="scheduleForm.amount" type="number" min="0.01" step="0.01" class="form-control">
                            </div>
                            <div class="col-6 col-sm-3">
                                <label class="form-label small fw-bold text-secondary">Currency</label>
                                <select v-model="scheduleForm.currency" class="form-select">
                                    <option value="IDR">IDR</option>
                                    <option value="USD">USD</option>
                                </select>
                            </div>
                            <div class="col-6 col-sm-4">
                                <label class="form-label small fw-bold text-secondary">Scheduled Date</label>
                                <input v-model="scheduleForm.scheduled_for" type="date" class="form-control">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Payment Method</label>
                            <select v-model="scheduleForm.payment_method" class="form-select">
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="xendit">Xendit Disbursement</option>
                                <option value="manual">Manual Settlement</option>
                            </select>
                        </div>
                        <div>
                            <label class="form-label small fw-bold text-secondary">Notes</label>
                            <input v-model="scheduleForm.notes" type="text" class="form-control" placeholder="e.g. 50% milestone installment">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showScheduleModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="schedulePayment" :disabled="processing || !scheduleForm.requisition_id || scheduleForm.amount <= 0">
                            Schedule
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
