<script setup lang="ts">
import { ref, onMounted } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { confirmDialog } from '../../composables/useDialog';
import { useI18n } from '../../i18n';

interface ApproverTarget {
    type: 'department_manager' | 'role' | 'permission' | 'user';
    value: string;
}

interface ApprovalStage {
    stage_key?: string;
    name: string;
    mode: 'serial' | 'parallel';
    quorum: 'any' | 'all' | 'count';
    quorum_count: number;
    sla_hours: number;
    skip_if_requester: boolean;
    approvers: ApproverTarget[];
}

interface ApprovalConditions {
    departments: string[];
    categories: string[];
    currencies: string[];
    min_amount_usd: number | null;
    max_amount_usd: number | null;
    over_budget_only: boolean;
}

interface ApprovalRule {
    id?: string;
    _id?: string;
    name: string;
    description?: string;
    priority: number;
    is_active: boolean;
    version?: number;
    auto_approve: boolean;
    conditions: ApprovalConditions;
    stages: ApprovalStage[];
}

interface SimulationStep {
    name: string;
    mode: string;
    quorum: string;
    sla_hours: number;
    status: string;
    eligible_approvers: { id: string; name: string; role: string }[];
}

interface SimulationResult {
    rule_name: string;
    auto_approved: boolean;
    steps: SimulationStep[];
}

const toast = useToast();
const { t } = useI18n();
const rules = ref<ApprovalRule[]>([]);
const effectiveRules = ref<ApprovalRule[]>([]);
const usingDefaults = ref(false);
const loading = ref(true);
const loadError = ref<string | null>(null);
const saving = ref(false);
const showModal = ref(false);
const editingId = ref<string | null>(null);
const directoryUsers = ref<{ id?: string; _id?: string; name: string; email: string; role: string }[]>([]);

const departments = ['*', 'Engineering', 'Marketing', 'Sales', 'HR', 'Finance', 'IT', 'Operations'];
const categories = ['*', 'General', 'Hardware', 'Software', 'Office Supplies', 'Cloud & SaaS', 'Travel', 'Professional Services'];
const currencies = ['*', 'USD', 'IDR'];

const emptyStage = (): ApprovalStage => ({
    name: 'Manager',
    mode: 'serial',
    quorum: 'any',
    quorum_count: 1,
    sla_hours: 24,
    skip_if_requester: false,
    approvers: [{ type: 'department_manager', value: 'manager' }],
});

const emptyForm = (): ApprovalRule => ({
    name: '',
    description: '',
    priority: (rules.value.length + 1) * 10,
    is_active: true,
    auto_approve: false,
    conditions: {
        departments: ['*'],
        categories: ['*'],
        currencies: ['*'],
        min_amount_usd: 0,
        max_amount_usd: null,
        over_budget_only: false,
    },
    stages: [emptyStage()],
});

const form = ref<ApprovalRule>(emptyForm());

const simForm = ref({
    department: 'Engineering',
    category: 'Hardware',
    currency: 'USD',
    amount_usd: 6500,
    is_over_budget: false,
});
const simResult = ref<SimulationResult | null>(null);
const simulating = ref(false);

const fetchRules = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get('/approval-rules');
        rules.value = res.data.rules || [];
        effectiveRules.value = res.data.effective_rules || [];
        usingDefaults.value = Boolean(res.data.using_defaults);
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Failed to load approval matrix rules.');
    } finally {
        loading.value = false;
    }
};

const fetchUsersDirectory = async () => {
    try {
        const res = await api.get('/users', { params: { per_page: 100 } });
        const list = Array.isArray(res.data) ? res.data : (res.data?.data || []);
        directoryUsers.value = list.filter((u: { role: string }) => u.role !== 'vendor');
    } catch {
        // Optional dropdown enhancement
    }
};

const onApproverTypeChange = (ap: ApproverTarget) => {
    if (ap.type === 'department_manager') ap.value = 'manager';
    else if (ap.type === 'role') ap.value = 'vp';
    else if (ap.type === 'permission') ap.value = 'approvals.vp';
    else ap.value = '';
};

const seedDefaults = async () => {
    try {
        await api.post('/approval-rules/seed-defaults');
        toast.success('Default 3-tier approval rules created.');
        await fetchRules();
    } catch {
        toast.error('Failed to seed default rules.');
    }
};

const openCreate = () => {
    editingId.value = null;
    form.value = emptyForm();
    showModal.value = true;
};

const openEdit = (rule: ApprovalRule) => {
    editingId.value = rule.id || rule._id || null;
    form.value = JSON.parse(JSON.stringify({
        ...rule,
        conditions: {
            departments: rule.conditions?.departments?.length ? rule.conditions.departments : ['*'],
            categories: rule.conditions?.categories?.length ? rule.conditions.categories : ['*'],
            currencies: rule.conditions?.currencies?.length ? rule.conditions.currencies : ['*'],
            min_amount_usd: rule.conditions?.min_amount_usd ?? 0,
            max_amount_usd: rule.conditions?.max_amount_usd ?? null,
            over_budget_only: Boolean(rule.conditions?.over_budget_only),
        },
        stages: rule.stages?.length ? rule.stages : [emptyStage()],
    }));
    showModal.value = true;
};

const toggleConditionItem = (field: 'departments' | 'categories' | 'currencies', value: string) => {
    const list = form.value.conditions[field];
    if (value === '*') {
        form.value.conditions[field] = ['*'];
        return;
    }
    const filtered = list.filter(v => v !== '*');
    const idx = filtered.indexOf(value);
    if (idx >= 0) {
        filtered.splice(idx, 1);
    } else {
        filtered.push(value);
    }
    form.value.conditions[field] = filtered.length > 0 ? filtered : ['*'];
};

const addStage = () => {
    form.value.stages.push({
        name: `Stage ${form.value.stages.length + 1}`,
        mode: 'serial',
        quorum: 'any',
        quorum_count: 1,
        sla_hours: 24,
        skip_if_requester: false,
        approvers: [{ type: 'role', value: 'vp' }],
    });
};

const removeStage = (idx: number) => {
    if (form.value.stages.length > 1) {
        form.value.stages.splice(idx, 1);
    }
};

const addApprover = (stage: ApprovalStage) => {
    stage.approvers.push({ type: 'role', value: 'finance' });
};

const removeApprover = (stage: ApprovalStage, idx: number) => {
    if (stage.approvers.length > 1) {
        stage.approvers.splice(idx, 1);
    }
};

const saveRule = async () => {
    const minAmt = form.value.conditions.min_amount_usd;
    const maxAmt = form.value.conditions.max_amount_usd;
    if (minAmt != null && maxAmt != null && Number(maxAmt) < Number(minAmt)) {
        toast.warning('Max amount must be greater than or equal to Min amount.');
        return;
    }
    saving.value = true;
    try {
        const payload = {
            ...form.value,
            stages: form.value.auto_approve ? [] : form.value.stages,
        };
        if (editingId.value) {
            await api.put(`/approval-rules/${editingId.value}`, payload);
            toast.success('Approval rule updated.');
        } else {
            await api.post('/approval-rules', payload);
            toast.success('Approval rule created.');
        }
        showModal.value = false;
        await fetchRules();
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Validation failed. Check rule stages and conditions.'));
    } finally {
        saving.value = false;
    }
};

const deleteRule = async (rule: ApprovalRule) => {
    const id = rule.id || rule._id;
    if (!id) return;
    const confirmed = await confirmDialog({
        title: 'Delete Approval Rule',
        message: `Delete approval rule "${rule.name}"? New requisitions will fall through to lower-priority rules.`,
        confirmText: 'Delete Rule',
        danger: true,
    });
    if (!confirmed) return;
    try {
        await api.delete(`/approval-rules/${id}`);
        toast.success('Approval rule deleted.');
        await fetchRules();
    } catch {
        toast.error('Failed to delete rule.');
    }
};

const runSimulation = async () => {
    simulating.value = true;
    try {
        const res = await api.post('/approval-rules/simulate', simForm.value);
        simResult.value = res.data;
    } catch {
        toast.error('Simulation failed.');
    } finally {
        simulating.value = false;
    }
};

onMounted(() => {
    fetchRules();
    fetchUsersDirectory();
});
</script>

<script lang="ts">
export default { name: 'ApprovalMatrixBuilder' };
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('nav.approvalMatrix') }}</h3>
                <p class="text-muted mb-0">Configure multi-stage serial/parallel approval rules by department, category, currency, and spend threshold.</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button v-if="usingDefaults" @click="seedDefaults" class="btn btn-outline-dark fw-bold">
                    <i class="fa-solid fa-wand-magic-sparkles me-2"></i>Import Default Rules
                </button>
                <button @click="openCreate" class="btn btn-dark shadow-sm px-4 fw-bold">
                    <i class="fa-solid fa-plus me-2"></i>New Rule
                </button>
            </div>
        </div>

        <div v-if="usingDefaults && !loading" class="alert alert-info border-0 shadow-sm mb-4">
            <i class="fa-solid fa-circle-info me-2"></i>
            No custom rules are stored yet. BoxQ is currently applying the built-in 3-tier defaults (&lt;$500 Auto-Approve, $500–$5,000 Manager, &gt;$5,000 Manager → VP → Finance Director). Click <strong>Import Default Rules</strong> to customize them.
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0">Configured Rules (Evaluated by Lowest Priority First)</h6>
                        <span class="badge bg-light text-dark border">{{ (usingDefaults ? effectiveRules : rules).length }} rules</span>
                    </div>
                    <AsyncState :loading="loading" :error="loadError" @retry="fetchRules">
                    <div class="list-group list-group-flush">
                        <div
                            v-for="rule in (usingDefaults ? effectiveRules : rules)"
                            :key="rule.id || rule._id || rule.name"
                            class="list-group-item p-4"
                        >
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                                <div class="flex-grow-1" style="min-width: 0;">
                                    <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                                        <span class="badge bg-dark">P{{ rule.priority }}</span>
                                        <h6 class="fw-bold mb-0">{{ rule.name }}</h6>
                                        <span v-if="rule.auto_approve" class="badge bg-success">Auto-Approve</span>
                                        <span v-if="!rule.is_active" class="badge bg-secondary">Inactive</span>
                                        <span v-if="rule.conditions?.over_budget_only" class="badge bg-warning text-dark">Over-Budget Only</span>
                                    </div>
                                    <p v-if="rule.description" class="text-muted small mb-2">{{ rule.description }}</p>

                                    <div class="d-flex flex-wrap gap-2 small text-muted mb-2">
                                        <span class="badge bg-light text-dark border">
                                            Depts: {{ (rule.conditions?.departments || ['*']).join(', ') }}
                                        </span>
                                        <span class="badge bg-light text-dark border">
                                            Categories: {{ (rule.conditions?.categories || ['*']).join(', ') }}
                                        </span>
                                        <span class="badge bg-light text-dark border">
                                            Currencies: {{ (rule.conditions?.currencies || ['*']).join(', ') }}
                                        </span>
                                        <span class="badge bg-light text-dark border">
                                            Amount (USD): ${{ rule.conditions?.min_amount_usd ?? 0 }} – {{ rule.conditions?.max_amount_usd != null ? '$' + rule.conditions.max_amount_usd : '∞' }}
                                        </span>
                                    </div>

                                    <div v-if="!rule.auto_approve && rule.stages?.length" class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                        <template v-for="(stage, sIdx) in rule.stages" :key="sIdx">
                                            <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-2 py-1">
                                                {{ stage.name }}
                                                <small class="opacity-75">({{ stage.mode }}{{ stage.mode === 'parallel' ? ' · ' + stage.quorum : '' }})</small>
                                            </span>
                                            <i v-if="sIdx < rule.stages.length - 1" class="fa-solid fa-arrow-right text-muted small"></i>
                                        </template>
                                    </div>
                                </div>

                                <div v-if="!usingDefaults" class="d-flex gap-1 flex-shrink-0">
                                    <button @click="openEdit(rule)" class="btn btn-sm btn-outline-secondary" title="Edit Rule" :aria-label="`Edit ${rule.name}`">
                                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                    </button>
                                    <button @click="deleteRule(rule)" class="btn btn-sm btn-outline-danger" title="Delete Rule" :aria-label="`Delete ${rule.name}`">
                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                    </AsyncState>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-dark text-white py-3 px-4">
                        <h6 class="fw-bold mb-0"><i class="fa-solid fa-flask me-2"></i>Workflow Simulator</h6>
                    </div>
                    <div class="card-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Department</label>
                            <select v-model="simForm.department" class="form-select form-select-sm">
                                <option v-for="d in departments.filter(x => x !== '*')" :key="d" :value="d">{{ d }}</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Category</label>
                            <select v-model="simForm.category" class="form-select form-select-sm">
                                <option v-for="c in categories.filter(x => x !== '*')" :key="c" :value="c">{{ c }}</option>
                            </select>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-12 col-sm-5">
                                <label class="form-label small fw-bold text-secondary">Currency</label>
                                <select v-model="simForm.currency" class="form-select form-select-sm">
                                    <option value="USD">USD</option>
                                    <option value="IDR">IDR</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-7">
                                <label class="form-label small fw-bold text-secondary">Amount (USD)</label>
                                <input v-model.number="simForm.amount_usd" type="number" min="0" class="form-control form-control-sm">
                            </div>
                        </div>
                        <div class="form-check mb-3">
                            <input id="simOverBudget" v-model="simForm.is_over_budget" class="form-check-input" type="checkbox">
                            <label class="form-check-label small" for="simOverBudget">Request exceeds budget threshold</label>
                        </div>
                        <button @click="runSimulation" class="btn btn-primary w-100 fw-bold btn-sm" :disabled="simulating">
                            <span v-if="simulating" class="spinner-border spinner-border-sm me-2"></span>
                            Test Matching Rule
                        </button>

                        <div v-if="simResult" class="mt-4 pt-3 border-top">
                            <div class="small text-muted text-uppercase fw-bold mb-1">Matched Policy</div>
                            <div class="fw-bold text-dark mb-2">{{ simResult.rule_name }}</div>
                            <div v-if="simResult.auto_approved" class="alert alert-success py-2 small mb-0">
                                <i class="fa-solid fa-bolt me-1"></i> Auto-approved immediately.
                            </div>
                            <div v-else class="d-flex flex-column gap-2">
                                <div v-for="(step, idx) in simResult.steps" :key="idx" class="p-2 bg-light rounded border small">
                                    <div class="fw-bold">{{ idx + 1 }}. {{ step.name }} <span class="badge bg-secondary ms-1">{{ step.mode }}</span></div>
                                    <div class="text-muted">
                                        SLA: {{ step.sla_hours }}h • Approvers:
                                        <span v-if="step.eligible_approvers?.length">
                                            {{ step.eligible_approvers.map(a => a.name).join(', ') }}
                                        </span>
                                        <span v-else class="text-warning">No active users matched (fallback)</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="showModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showModal" class="modal d-block" tabindex="-1" @click.self="showModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">{{ editingId ? 'Edit Approval Rule' : 'Create Approval Rule' }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-3 mb-3">
                            <div class="col-md-7">
                                <label class="form-label small fw-bold text-secondary">Rule Name</label>
                                <input v-model="form.name" type="text" class="form-control" required placeholder="e.g. IT Hardware Over $2,500">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold text-secondary">Priority (1 = highest)</label>
                                <input v-model.number="form.priority" type="number" min="1" class="form-control" required>
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <div class="form-check form-switch mb-2">
                                    <input id="ruleActive" v-model="form.is_active" class="form-check-input" type="checkbox">
                                    <label class="form-check-label small fw-bold" for="ruleActive">Active</label>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Description</label>
                            <input v-model="form.description" type="text" class="form-control" placeholder="Optional explanation of when this rule applies">
                        </div>

                        <hr>
                        <h6 class="fw-bold text-uppercase small text-muted mb-3">Matching Conditions</h6>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary d-block">Departments</label>
                            <div class="d-flex flex-wrap gap-1">
                                <button
                                    v-for="d in departments"
                                    :key="d"
                                    type="button"
                                    class="btn btn-sm"
                                    :class="form.conditions.departments.includes(d) ? 'btn-dark' : 'btn-outline-secondary'"
                                    @click="toggleConditionItem('departments', d)"
                                >
                                    {{ d === '*' ? 'All Departments' : d }}
                                </button>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary d-block">Categories</label>
                            <div class="d-flex flex-wrap gap-1">
                                <button
                                    v-for="c in categories"
                                    :key="c"
                                    type="button"
                                    class="btn btn-sm"
                                    :class="form.conditions.categories.includes(c) ? 'btn-dark' : 'btn-outline-secondary'"
                                    @click="toggleConditionItem('categories', c)"
                                >
                                    {{ c === '*' ? 'All Categories' : c }}
                                </button>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary d-block">Currencies</label>
                                <div class="d-flex gap-1">
                                    <button
                                        v-for="cur in currencies"
                                        :key="cur"
                                        type="button"
                                        class="btn btn-sm"
                                        :class="form.conditions.currencies.includes(cur) ? 'btn-dark' : 'btn-outline-secondary'"
                                        @click="toggleConditionItem('currencies', cur)"
                                    >
                                        {{ cur === '*' ? 'All' : cur }}
                                    </button>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Min Amount (USD)</label>
                                <input v-model.number="form.conditions.min_amount_usd" type="number" min="0" step="0.01" class="form-control">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Max Amount (USD, blank = ∞)</label>
                                <input v-model.number="form.conditions.max_amount_usd" type="number" min="0" step="0.01" class="form-control">
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-3 mb-3">
                            <div class="form-check">
                                <input id="condOverBudget" v-model="form.conditions.over_budget_only" class="form-check-input" type="checkbox">
                                <label class="form-check-label small fw-bold" for="condOverBudget">Only trigger when request is over budget</label>
                            </div>
                            <div class="form-check">
                                <input id="ruleAutoApprove" v-model="form.auto_approve" class="form-check-input" type="checkbox">
                                <label class="form-check-label small fw-bold text-success" for="ruleAutoApprove">Auto-approve (no manual stages)</label>
                            </div>
                        </div>

                        <div v-if="!form.auto_approve">
                            <hr>
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold text-uppercase small text-muted mb-0">Approval Stages</h6>
                                <button type="button" @click="addStage" class="btn btn-sm btn-outline-primary">
                                    <i class="fa-solid fa-plus me-1"></i>Add Stage
                                </button>
                            </div>

                            <div v-for="(stage, idx) in form.stages" :key="idx" class="card border mb-3">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="badge bg-primary">Stage {{ idx + 1 }}</span>
                                        <button v-if="form.stages.length > 1" type="button" @click="removeStage(idx)" class="btn btn-sm btn-link text-danger p-0">
                                            Remove
                                        </button>
                                    </div>
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-4">
                                            <label class="form-label small fw-bold text-secondary">Stage Label</label>
                                            <input v-model="stage.name" type="text" class="form-control form-control-sm" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label small fw-bold text-secondary">Mode</label>
                                            <select v-model="stage.mode" class="form-select form-select-sm">
                                                <option value="serial">Serial (1 approver)</option>
                                                <option value="parallel">Parallel (multi-approver)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3" v-if="stage.mode === 'parallel'">
                                            <label class="form-label small fw-bold text-secondary">Quorum</label>
                                            <select v-model="stage.quorum" class="form-select form-select-sm">
                                                <option value="all">All Approvers</option>
                                                <option value="any">Any One Approver</option>
                                                <option value="count">Minimum Count</option>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label small fw-bold text-secondary">SLA (hrs)</label>
                                            <input v-model.number="stage.sla_hours" type="number" min="1" class="form-control form-control-sm">
                                        </div>
                                    </div>

                                    <div v-if="stage.mode === 'parallel' && stage.quorum === 'count'" class="mb-2" style="max-width: 180px;">
                                        <label class="form-label small fw-bold text-secondary">Required Approvals</label>
                                        <input v-model.number="stage.quorum_count" type="number" min="1" class="form-control form-control-sm">
                                    </div>

                                    <div class="form-check mb-2">
                                        <input :id="`skipReq-${idx}`" v-model="stage.skip_if_requester" type="checkbox" class="form-check-input">
                                        <label :for="`skipReq-${idx}`" class="form-check-label small text-muted">Skip this stage if requester is an eligible approver (requires another stage)</label>
                                    </div>

                                    <div class="mt-2">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <label class="form-label small fw-bold text-secondary mb-0">Approver Targets</label>
                                            <button type="button" @click="addApprover(stage)" class="btn btn-sm btn-link p-0">+ Add Target</button>
                                        </div>
                                        <div v-for="(ap, aIdx) in stage.approvers" :key="aIdx" class="row g-2 mb-2 align-items-center">
                                            <div class="col-12 col-sm-5">
                                                <select v-model="ap.type" class="form-select form-select-sm" @change="onApproverTypeChange(ap)">
                                                    <option value="department_manager">Department Manager</option>
                                                    <option value="role">Role</option>
                                                    <option value="permission">Permission</option>
                                                    <option value="user">Specific User</option>
                                                </select>
                                            </div>
                                            <div class="col">
                                                <select v-if="ap.type === 'role'" v-model="ap.value" class="form-select form-select-sm">
                                                    <option value="manager">manager</option>
                                                    <option value="vp">vp</option>
                                                    <option value="finance">finance</option>
                                                    <option value="admin">admin</option>
                                                </select>
                                                <select v-else-if="ap.type === 'user' && directoryUsers.length > 0" v-model="ap.value" class="form-select form-select-sm">
                                                    <option value="" disabled>Select user...</option>
                                                    <option v-for="u in directoryUsers" :key="u.id || u._id" :value="u.id || u._id">{{ u.name }} ({{ u.role }})</option>
                                                </select>
                                                <input v-else v-model="ap.value" type="text" class="form-control form-control-sm" placeholder="e.g. manager / approvals.vp / user_id">
                                            </div>
                                            <div v-if="stage.approvers.length > 1" class="col-auto">
                                                <button type="button" @click="removeApprover(stage, aIdx)" class="btn btn-sm btn-outline-danger" aria-label="Remove approver target">
                                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold px-4" @click="saveRule" :disabled="saving || !form.name">
                            <span v-if="saving" class="spinner-border spinner-border-sm me-2"></span>
                            Save Rule
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
