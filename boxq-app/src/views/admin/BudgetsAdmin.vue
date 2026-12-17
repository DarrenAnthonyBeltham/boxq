<script setup lang="ts">
import { ref, onMounted, computed, watch } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { formatMoney, formatShortId } from '../../utils/formatting';

interface BudgetItem {
    id: string;
    _id?: string;
    department: string;
    category: string | null;
    period_type: 'monthly' | 'quarterly' | 'annual';
    period_key: string | null;
    currency: string;
    allocated_amount: number;
    rollover_amount: number;
    reallocated_in: number;
    reallocated_out: number;
    effective_limit: number;
    committed: number;
    spent: number;
    used: number;
    remaining: number;
    utilization_pct: number;
    soft_threshold_pct: number;
    hard_threshold_pct: number;
    enforcement_mode: 'hard_block' | 'warn_only';
    status: string;
}

interface ReservationRecord {
    _id?: string;
    id?: string;
    requisition_id: string;
    amount_usd: number;
    status: string;
    committed_at?: string;
}

interface TransferRecord {
    _id?: string;
    id?: string;
    type: string;
    from_department: string;
    to_department: string;
    amount_usd: number;
    reason: string;
    approved_by_name: string;
    created_at: string;
}

const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const isAdmin = computed(() => authStore.userRole === 'admin');

const now = new Date();
const defaultMonthKey = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
const defaultQuarterKey = `${now.getFullYear()}-Q${Math.floor(now.getMonth() / 3) + 1}`;
const defaultYearKey = String(now.getFullYear());

const periodType = ref<'monthly' | 'quarterly' | 'annual'>('monthly');
const periodKey = ref(defaultMonthKey);

const budgets = ref<BudgetItem[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const submitting = ref(false);

const departments = ['Engineering', 'HR', 'Finance', 'IT', 'Marketing', 'Sales', 'Operations'];
const categories = ['', 'General', 'Hardware', 'Software', 'Office Supplies', 'Cloud & SaaS', 'Travel', 'Professional Services'];

const showBudgetModal = ref(false);
const budgetForm = ref({
    department: 'Engineering',
    category: '',
    period_type: 'monthly' as 'monthly' | 'quarterly' | 'annual',
    period_key: defaultMonthKey,
    allocated_amount: 10000,
    soft_threshold_pct: 80,
    hard_threshold_pct: 100,
    enforcement_mode: 'hard_block' as 'hard_block' | 'warn_only',
});

const showReallocateModal = ref(false);
const reallocateForm = ref({
    from_budget_id: '',
    to_budget_id: '',
    amount_usd: 500,
    reason: '',
});

const showRolloverModal = ref(false);
const rolloverForm = ref({
    from_period_key: defaultMonthKey,
    to_period_key: '',
    period_type: 'monthly' as 'monthly' | 'quarterly' | 'annual',
    cap_pct: 50,
});

const showLedgerModal = ref(false);
const ledgerLoading = ref(false);
const ledgerError = ref<string | null>(null);
const ledgerBudget = ref<BudgetItem | null>(null);
const ledgerReservations = ref<ReservationRecord[]>([]);
const ledgerTransfers = ref<TransferRecord[]>([]);

let suppressPeriodWatch = false;
watch(periodType, (nextType) => {
    if (suppressPeriodWatch) return;
    if (nextType === 'monthly') periodKey.value = defaultMonthKey;
    else if (nextType === 'quarterly') periodKey.value = defaultQuarterKey;
    else periodKey.value = defaultYearKey;
    fetchBudgets();
});

const fetchBudgets = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get('/budgets', {
            params: {
                period_type: periodType.value,
                period_key: periodKey.value,
            },
        });
        budgets.value = Array.isArray(res.data) ? res.data : (res.data.data || []);
    } catch (error) {
        loadError.value = extractApiError(error, t('budgets.loadError'));
    } finally {
        loading.value = false;
    }
};

const openCreateBudget = (existing?: BudgetItem) => {
    if (existing) {
        budgetForm.value = {
            department: existing.department,
            category: existing.category || '',
            period_type: existing.period_type || periodType.value,
            period_key: existing.period_key || periodKey.value,
            allocated_amount: existing.allocated_amount,
            soft_threshold_pct: existing.soft_threshold_pct ?? 80,
            hard_threshold_pct: existing.hard_threshold_pct ?? 100,
            enforcement_mode: existing.enforcement_mode || 'hard_block',
        };
    } else {
        budgetForm.value = {
            department: 'Engineering',
            category: '',
            period_type: periodType.value,
            period_key: periodKey.value,
            allocated_amount: 10000,
            soft_threshold_pct: 80,
            hard_threshold_pct: 100,
            enforcement_mode: 'hard_block',
        };
    }
    showBudgetModal.value = true;
};

const saveBudget = async () => {
    submitting.value = true;
    try {
        await api.post('/budgets', {
            ...budgetForm.value,
            category: budgetForm.value.category || null,
            monthly_limit: budgetForm.value.allocated_amount,
        });
        toast.success('Budget saved successfully.');
        showBudgetModal.value = false;
        await fetchBudgets();
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Failed to save budget.'));
    } finally {
        submitting.value = false;
    }
};

const submitReallocate = async () => {
    submitting.value = true;
    try {
        await api.post('/budgets/reallocate', reallocateForm.value);
        toast.success('Budget reallocated successfully.');
        showReallocateModal.value = false;
        reallocateForm.value = { from_budget_id: '', to_budget_id: '', amount_usd: 500, reason: '' };
        await fetchBudgets();
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Reallocation failed.'));
    } finally {
        submitting.value = false;
    }
};

const submitRollover = async () => {
    submitting.value = true;
    try {
        const res = await api.post('/budgets/rollover', rolloverForm.value);
        toast.success(`Rolled over ${res.data.rolled_count} budget(s) into ${rolloverForm.value.to_period_key}.`);
        showRolloverModal.value = false;
        suppressPeriodWatch = true;
        periodType.value = rolloverForm.value.period_type;
        periodKey.value = rolloverForm.value.to_period_key;
        suppressPeriodWatch = false;
        await fetchBudgets();
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Rollover failed.'));
    } finally {
        submitting.value = false;
    }
};

const loadLedger = async (budget: BudgetItem) => {
    ledgerLoading.value = true;
    ledgerError.value = null;
    try {
        const res = await api.get(`/budgets/${budget.id}/ledger`);
        ledgerReservations.value = res.data.reservations || [];
        ledgerTransfers.value = res.data.transfers || [];
    } catch (error) {
        ledgerError.value = extractApiError(error, 'Failed to load budget ledger.');
    } finally {
        ledgerLoading.value = false;
    }
};

const openLedger = async (budget: BudgetItem) => {
    ledgerBudget.value = budget;
    showLedgerModal.value = true;
    await loadLedger(budget);
};

const pct = (part: number, total: number) => (total > 0 ? Math.min(100, Math.round((part / total) * 100)) : 0);

onMounted(() => {
    fetchBudgets();
});
</script>

<script lang="ts">
export default {
    name: 'BudgetsAdmin',
};
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('budgets.title') }}</h3>
                <p class="text-muted mb-0">{{ t('budgets.subtitle') }}</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button v-if="isAdmin" @click="showRolloverModal = true" class="btn btn-outline-secondary fw-bold">
                    <i class="fa-solid fa-forward me-1"></i>{{ t('budgets.rolloverPeriod') }}
                </button>
                <button v-if="isAdmin" @click="showReallocateModal = true" class="btn btn-outline-dark fw-bold" :disabled="budgets.length < 2">
                    <i class="fa-solid fa-right-left me-1"></i>{{ t('budgets.reallocate') }}
                </button>
                <button v-if="isAdmin" @click="openCreateBudget()" class="btn btn-dark shadow-sm px-4 fw-bold">
                    <i class="fa-solid fa-plus me-2"></i>{{ t('budgets.setBudget') }}
                </button>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-body py-3 px-4 d-flex flex-wrap align-items-center gap-3">
                <div>
                    <label class="form-label small fw-bold text-secondary mb-1">{{ t('budgets.periodType') }}</label>
                    <select v-model="periodType" class="form-select form-select-sm">
                        <option value="monthly">Monthly</option>
                        <option value="quarterly">Quarterly</option>
                        <option value="annual">Annual</option>
                    </select>
                </div>
                <div>
                    <label class="form-label small fw-bold text-secondary mb-1">{{ t('budgets.periodKey') }}</label>
                    <div class="input-group input-group-sm">
                        <input v-model="periodKey" type="text" class="form-control" placeholder="e.g. 2026-12">
                        <button @click="fetchBudgets" class="btn btn-outline-primary" type="button">{{ t('budgets.apply') }}</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3">
            <AsyncState
                :loading="loading"
                :error="loadError"
                :empty="!loading && !loadError && budgets.length === 0"
                :empty-message="t('budgets.empty', { period: periodKey })"
                empty-icon="fa-solid fa-wallet"
                @retry="fetchBudgets"
            >
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 text-uppercase small fw-bold text-secondary py-3">Department / Category</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3 text-end">Effective Limit</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3 text-end">Committed</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3 text-end">Actual Spent</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3 text-end">Remaining</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3" style="min-width: 220px;">Utilization & Policy</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3 pe-4 text-end">{{ t('po.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in budgets" :key="b.id">
                                <td class="ps-4">
                                    <div class="fw-bold text-dark">{{ b.department }}</div>
                                    <div class="small text-muted">
                                        {{ b.category || 'All Categories' }} • {{ b.period_key || 'Recurring Monthly' }}
                                    </div>
                                </td>
                                <td class="text-end">
                                    <div class="fw-bold text-dark">{{ formatMoney(b.effective_limit, 'USD') }}</div>
                                    <div v-if="b.rollover_amount || b.reallocated_in || b.reallocated_out" class="text-muted" style="font-size: 0.72rem;">
                                        Base {{ formatMoney(b.allocated_amount, 'USD') }}
                                        <span v-if="b.rollover_amount"> + Roll {{ formatMoney(b.rollover_amount, 'USD') }}</span>
                                        <span v-if="b.reallocated_in"> + In {{ formatMoney(b.reallocated_in, 'USD') }}</span>
                                        <span v-if="b.reallocated_out"> - Out {{ formatMoney(b.reallocated_out, 'USD') }}</span>
                                    </div>
                                </td>
                                <td class="text-end text-warning fw-bold">{{ formatMoney(b.committed, 'USD') }}</td>
                                <td class="text-end text-primary fw-bold">{{ formatMoney(b.spent, 'USD') }}</td>
                                <td class="text-end fw-bold" :class="b.remaining <= 0 ? 'text-danger' : 'text-success'">
                                    {{ formatMoney(b.remaining, 'USD') }}
                                </td>
                                <td>
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="fw-bold">{{ b.utilization_pct }}%</span>
                                        <span class="badge" :class="b.enforcement_mode === 'hard_block' ? 'bg-danger bg-opacity-10 text-danger' : 'bg-warning bg-opacity-10 text-dark'">
                                            Warn {{ b.soft_threshold_pct }}% / {{ b.enforcement_mode === 'hard_block' ? `Block ${b.hard_threshold_pct}%` : 'Warn Only' }}
                                        </span>
                                    </div>
                                    <div class="progress" style="height: 8px;">
                                        <div class="progress-bar bg-primary" :style="`width: ${pct(b.spent, b.effective_limit)}%`" title="Actual Spent"></div>
                                        <div class="progress-bar bg-warning" :style="`width: ${pct(b.committed, b.effective_limit)}%`" title="Committed"></div>
                                    </div>
                                </td>
                                <td class="pe-4 text-end">
                                    <button @click="openLedger(b)" class="btn btn-sm btn-outline-secondary me-1" title="View Ledger">
                                        <i class="fa-solid fa-book"></i>
                                    </button>
                                    <button v-if="isAdmin" @click="openCreateBudget(b)" class="btn btn-sm btn-outline-dark" title="Edit Budget">
                                        <i class="fa-solid fa-pen"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </AsyncState>
        </div>

        <!-- Set Budget Modal -->
        <div v-if="showBudgetModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showBudgetModal" class="modal d-block" tabindex="-1" @click.self="showBudgetModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Configure Budget</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showBudgetModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-3">
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">Department</label>
                                <select v-model="budgetForm.department" class="form-select">
                                    <option v-for="d in departments" :key="d" :value="d">{{ d }}</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">Category (Optional)</label>
                                <select v-model="budgetForm.category" class="form-select">
                                    <option value="">All Categories</option>
                                    <option v-for="c in categories.filter(Boolean)" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">Period Type</label>
                                <select v-model="budgetForm.period_type" class="form-select">
                                    <option value="monthly">Monthly</option>
                                    <option value="quarterly">Quarterly</option>
                                    <option value="annual">Annual</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">Period Key</label>
                                <input v-model="budgetForm.period_key" type="text" class="form-control" placeholder="2026-12">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-secondary">Allocated Limit (USD)</label>
                                <input v-model.number="budgetForm.allocated_amount" type="number" min="0" step="0.01" class="form-control">
                            </div>
                            <div class="col-6 col-sm-4">
                                <label class="form-label small fw-bold text-secondary">Soft Warn (%)</label>
                                <input v-model.number="budgetForm.soft_threshold_pct" type="number" min="1" max="100" class="form-control">
                            </div>
                            <div class="col-6 col-sm-4">
                                <label class="form-label small fw-bold text-secondary">Hard Cap (%)</label>
                                <input v-model.number="budgetForm.hard_threshold_pct" type="number" min="1" max="200" class="form-control">
                            </div>
                            <div class="col-12 col-sm-4">
                                <label class="form-label small fw-bold text-secondary">Enforcement</label>
                                <select v-model="budgetForm.enforcement_mode" class="form-select">
                                    <option value="hard_block">Hard Block</option>
                                    <option value="warn_only">Warn Only</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showBudgetModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold px-4" @click="saveBudget" :disabled="submitting">Save Budget</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reallocate Modal -->
        <div v-if="showReallocateModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showReallocateModal" class="modal d-block" tabindex="-1" @click.self="showReallocateModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Reallocate Budget Funds</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showReallocateModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Source Budget</label>
                            <select v-model="reallocateForm.from_budget_id" class="form-select">
                                <option value="" disabled>Select source...</option>
                                <option v-for="b in budgets" :key="b.id" :value="b.id">
                                    {{ b.department }} ({{ b.category || 'All' }}) — Avail: ${{ b.remaining.toLocaleString() }}
                                </option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Destination Budget</label>
                            <select v-model="reallocateForm.to_budget_id" class="form-select">
                                <option value="" disabled>Select destination...</option>
                                <option v-for="b in budgets" :key="b.id" :value="b.id" :disabled="b.id === reallocateForm.from_budget_id">
                                    {{ b.department }} ({{ b.category || 'All' }})
                                </option>
                            </select>
                            <div v-if="reallocateForm.from_budget_id && reallocateForm.from_budget_id === reallocateForm.to_budget_id" class="form-text text-danger">
                                Source and destination budgets must be different.
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Amount (USD)</label>
                            <input v-model.number="reallocateForm.amount_usd" type="number" min="1" step="0.01" class="form-control">
                        </div>
                        <div>
                            <label class="form-label small fw-bold text-secondary">Justification</label>
                            <textarea v-model="reallocateForm.reason" class="form-control" rows="2" placeholder="Explain budget reallocation..."></textarea>
                            <div v-if="reallocateForm.reason.length > 0 && reallocateForm.reason.length < 5" class="form-text text-danger">
                                Enter at least 5 characters.
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showReallocateModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold px-4" @click="submitReallocate" :disabled="submitting || !reallocateForm.from_budget_id || !reallocateForm.to_budget_id || reallocateForm.from_budget_id === reallocateForm.to_budget_id || reallocateForm.reason.length < 5">
                            Transfer Funds
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Rollover Modal -->
        <div v-if="showRolloverModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showRolloverModal" class="modal d-block" tabindex="-1" @click.self="showRolloverModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Rollover Unused Budget</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showRolloverModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Period Type</label>
                            <select v-model="rolloverForm.period_type" class="form-select">
                                <option value="monthly">Monthly</option>
                                <option value="quarterly">Quarterly</option>
                                <option value="annual">Annual</option>
                            </select>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">From Period</label>
                                <input v-model="rolloverForm.from_period_key" type="text" class="form-control" placeholder="2026-12">
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">To Period</label>
                                <input v-model="rolloverForm.to_period_key" type="text" class="form-control" placeholder="2027-01">
                            </div>
                        </div>
                        <div v-if="rolloverForm.from_period_key && rolloverForm.to_period_key && rolloverForm.from_period_key === rolloverForm.to_period_key" class="form-text text-danger mb-2">
                            Source and destination periods must be different.
                        </div>
                        <div>
                            <label class="form-label small fw-bold text-secondary">Max Rollover Cap (% of allocated)</label>
                            <input v-model.number="rolloverForm.cap_pct" type="number" min="0" max="100" class="form-control">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showRolloverModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold px-4" @click="submitRollover" :disabled="submitting || !rolloverForm.to_period_key || rolloverForm.from_period_key === rolloverForm.to_period_key">
                            Execute Rollover
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Ledger Modal -->
        <div v-if="showLedgerModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showLedgerModal" class="modal d-block" tabindex="-1" @click.self="showLedgerModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Budget Ledger — {{ ledgerBudget?.department }} ({{ ledgerBudget?.category || 'All' }})</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showLedgerModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <AsyncState :loading="ledgerLoading" :error="ledgerError" compact @retry="ledgerBudget && loadLedger(ledgerBudget)">
                            <h6 class="fw-bold text-uppercase small text-muted mb-2">Reservations & Commitments</h6>
                            <div class="table-responsive mb-4">
                                <table class="table table-sm mb-0">
                                    <thead class="bg-light"><tr><th>Requisition</th><th class="text-end">Amount (USD)</th><th>Status</th></tr></thead>
                                    <tbody>
                                        <tr v-for="r in ledgerReservations" :key="r.id || r._id">
                                            <td class="font-monospace small">#{{ formatShortId(r.requisition_id) }}</td>
                                            <td class="text-end fw-bold">${{ Number(r.amount_usd).toLocaleString() }}</td>
                                            <td><span class="badge" :class="r.status === 'consumed' ? 'bg-primary' : (r.status === 'committed' ? 'bg-warning text-dark' : 'bg-secondary')">{{ r.status }}</span></td>
                                        </tr>
                                        <tr v-if="ledgerReservations.length === 0"><td colspan="3" class="text-muted text-center small py-3">No reservations recorded yet.</td></tr>
                                    </tbody>
                                </table>
                            </div>

                            <h6 class="fw-bold text-uppercase small text-muted mb-2">Reallocations & Rollovers</h6>
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead class="bg-light"><tr><th>Type</th><th>From → To</th><th class="text-end">Amount</th><th>Reason</th></tr></thead>
                                    <tbody>
                                        <tr v-for="tr in ledgerTransfers" :key="tr.id || tr._id">
                                            <td><span class="badge bg-info text-dark text-uppercase">{{ tr.type }}</span></td>
                                            <td class="small">{{ tr.from_department }} → {{ tr.to_department }}</td>
                                            <td class="text-end fw-bold">${{ Number(tr.amount_usd).toLocaleString() }}</td>
                                            <td class="small text-muted">{{ tr.reason }}</td>
                                        </tr>
                                        <tr v-if="ledgerTransfers.length === 0"><td colspan="4" class="text-muted text-center small py-3">No transfers recorded yet.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </AsyncState>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
