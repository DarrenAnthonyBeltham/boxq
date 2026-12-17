<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { confirmDialog } from '../../composables/useDialog';
import { downloadBlob, formatShortId, getRequisitionStatusBadge } from '../../utils/formatting';
import { Bar, Doughnut, Line } from 'vue-chartjs';
import {
    Chart as ChartJS,
    Title,
    Tooltip,
    Legend,
    BarElement,
    CategoryScale,
    LinearScale,
    ArcElement,
    LineElement,
    PointElement,
    type ChartEvent,
    type ActiveElement,
} from 'chart.js';

ChartJS.register(Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale, ArcElement, LineElement, PointElement);

interface Anomaly {
    rule_code?: string;
    severity?: string;
    type: string;
    description: string;
    requests?: string[];
}

interface ComparisonData {
    mode: string;
    from: string;
    to: string;
    previous_spend_usd: number;
    delta_usd: number;
    delta_pct: number;
}

interface DashboardStats {
    request_count?: number;
    total_spent_this_month_usd: number;
    projected_total_month_spend: number;
    comparison?: ComparisonData | null;
    trend_labels: string[];
    actual_trend: (number | null)[];
    projected_trend: (number | null)[];
    spending_by_department: Record<string, number>;
    spending_by_category?: Record<string, number>;
    vendor_analysis: Record<string, number>;
    top_items: Record<string, number>;
    avg_cycle_time_days: number;
    anomalies: Anomaly[];
}

interface SavedView {
    id?: string;
    _id?: string;
    name: string;
    filters: Record<string, string>;
}

interface ScheduledReport {
    id?: string;
    _id?: string;
    name: string;
    report_type: string;
    format: string;
    frequency: string;
    recipients: string[];
    next_run_at?: string;
}

interface DrilldownRow {
    id: string;
    requester: string;
    department: string;
    vendor_account_name?: string;
    status: string;
    currency: string;
    total_price: number;
    base_amount_usd: number;
    created_at: string;
}

interface NlSpendResultRow {
    id: string;
    requester: string;
    department: string;
    category: string;
    vendor?: string;
    status: string;
    currency: string;
    total_price: number;
    amount_usd: number;
    created_at?: string;
}

interface NlSpendResponse {
    parsed_filters: {
        departments: string[];
        categories: string[];
        currencies: string[];
        min_amount_usd: number | null;
        max_amount_usd: number | null;
        date_from: string;
        date_to: string;
        period_label: string;
    };
    summary: string;
    total_usd: number;
    count: number;
    results: NlSpendResultRow[];
}

const router = useRouter();
const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const canExportOrSchedule = computed(() => ['vp', 'finance', 'admin'].includes(authStore.userRole));
const loading = ref(true);
const loadError = ref<string | null>(null);
const reportError = ref<string | null>(null);
const isExporting = ref(false);
const savingView = ref(false);
const savingSchedule = ref(false);

const now = new Date();
const firstOfMonth = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
const todayStr = now.toISOString().slice(0, 10);

const filters = ref({
    date_from: firstOfMonth,
    date_to: todayStr,
    date_basis: 'approved',
    compare_mode: 'previous_period',
    department: '',
    category: '',
    currency: '',
    status: '',
});

const departments = ['', 'Engineering', 'Marketing', 'Sales', 'HR', 'Finance', 'IT', 'Operations'];
const categories = ['', 'General', 'Hardware', 'Software', 'Office Supplies', 'Cloud & SaaS', 'Travel', 'Professional Services'];

const stats = ref<DashboardStats>({
    total_spent_this_month_usd: 0,
    projected_total_month_spend: 0,
    trend_labels: [],
    actual_trend: [],
    projected_trend: [],
    spending_by_department: {},
    spending_by_category: {},
    vendor_analysis: {},
    top_items: {},
    avg_cycle_time_days: 0,
    anomalies: [],
});

// Active view tab
const activeSection = ref<'overview' | 'reports' | 'schedules'>('overview');
const reportTabs = [
    { slug: 'budget-vs-actual-vs-committed', label: 'Budget vs Actual' },
    { slug: 'aging-payables', label: 'Aging Payables' },
    { slug: 'cycle-time-by-stage', label: 'Cycle Time' },
    { slug: 'approval-bottlenecks-sla', label: 'Bottlenecks & SLA' },
    { slug: 'maverick-spend', label: 'Maverick Spend' },
    { slug: 'vendor-concentration', label: 'Vendor Concentration' },
    { slug: 'price-variance', label: 'Price Variance' },
    { slug: 'tax-summary', label: 'Tax Summary' },
];
const activeReportSlug = ref('budget-vs-actual-vs-committed');
const reportData = ref<Record<string, unknown> | null>(null);
const reportLoading = ref(false);

// Drill-down drawer state
const showDrilldown = ref(false);
const drilldownLoading = ref(false);
const drilldownTitle = ref('');
const drilldownRows = ref<DrilldownRow[]>([]);

// Natural-language AI spend query
const nlQuery = ref('');
const nlLoading = ref(false);
const nlResult = ref<NlSpendResponse | null>(null);
const nlExamples = [
    'show me IT spend above $10k this quarter',
    'Marketing spend this month',
    'Hardware spend over $5k this year',
];

const runNlSpendQuery = async (overrideQuery?: string) => {
    const prompt = (overrideQuery ?? nlQuery.value).trim();
    if (prompt.length < 3) return;
    nlQuery.value = prompt;
    nlLoading.value = true;
    try {
        const res = await api.post('/ai/spend-query', { query: prompt });
        nlResult.value = res.data;
    } catch {
        toast.error('Failed to run AI spend query.');
    } finally {
        nlLoading.value = false;
    }
};

// Saved views & schedules
const savedViews = ref<SavedView[]>([]);
const scheduledReports = ref<ScheduledReport[]>([]);
const showSaveViewModal = ref(false);
const newViewName = ref('');
const showScheduleModal = ref(false);
const scheduleForm = ref({
    name: '',
    report_type: 'dashboard',
    format: 'pdf',
    frequency: 'weekly',
    recipientsText: '',
});

const buildParams = () => ({
    date_from: filters.value.date_from || undefined,
    date_to: filters.value.date_to || undefined,
    date_basis: filters.value.date_basis,
    compare_mode: filters.value.compare_mode,
    department: filters.value.department || undefined,
    category: filters.value.category || undefined,
    currency: filters.value.currency || undefined,
    status: filters.value.status || undefined,
});

const fetchDashboard = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get('/analytics/dashboard', { params: buildParams() });
        stats.value = res.data;
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Failed to load analytics data.');
    } finally {
        loading.value = false;
    }
};

const fetchReport = async (slug = activeReportSlug.value) => {
    activeReportSlug.value = slug;
    reportLoading.value = true;
    reportError.value = null;
    try {
        const res = await api.get(`/analytics/reports/${slug}`, { params: buildParams() });
        reportData.value = res.data;
    } catch (e: unknown) {
        reportError.value = extractApiError(e, 'Failed to load report.');
    } finally {
        reportLoading.value = false;
    }
};

const openDrilldown = async (dimension: 'department' | 'vendor' | 'category' | 'item', value: string) => {
    showDrilldown.value = true;
    drilldownLoading.value = true;
    drilldownTitle.value = `${dimension.toUpperCase()}: ${value}`;
    try {
        const res = await api.get('/analytics/drilldown', {
            params: { ...buildParams(), dimension, value },
        });
        drilldownRows.value = res.data.data || [];
    } catch {
        toast.error('Failed to load underlying transactions.');
    } finally {
        drilldownLoading.value = false;
    }
};

const applyFilters = () => {
    if (filters.value.date_from && filters.value.date_to && filters.value.date_to < filters.value.date_from) {
        toast.warning('End date must be on or after the start date.');
        return;
    }
    fetchDashboard();
    if (activeSection.value === 'reports') {
        fetchReport(activeReportSlug.value);
    }
};

const exportFile = async (format: 'csv' | 'excel' | 'pdf') => {
    isExporting.value = true;
    toast.info(`Generating ${format.toUpperCase()} export...`);
    try {
        const res = await api.get('/analytics/export', {
            params: { ...buildParams(), format },
            responseType: 'blob',
        });
        const ext = format === 'excel' ? 'xls' : format;
        downloadBlob(new Blob([res.data]), `boxq_analytics_${filters.value.date_from}.${ext}`);
        toast.success(`${format.toUpperCase()} export downloaded.`);
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Export failed.'));
    } finally {
        isExporting.value = false;
    }
};

const fetchViewsAndSchedules = async () => {
    try {
        const vRes = await api.get('/analytics/views');
        savedViews.value = vRes.data || [];
        if (canExportOrSchedule.value) {
            const sRes = await api.get('/analytics/scheduled-reports');
            scheduledReports.value = sRes.data || [];
        }
    } catch {
        // Non-fatal
    }
};

const saveCurrentView = async () => {
    if (!newViewName.value.trim() || savingView.value) return;
    savingView.value = true;
    try {
        await api.post('/analytics/views', {
            name: newViewName.value.trim(),
            report_type: activeSection.value === 'reports' ? activeReportSlug.value : 'dashboard',
            is_shared: true,
            filters: { ...filters.value },
        });
        toast.success('Analytics view saved.');
        newViewName.value = '';
        showSaveViewModal.value = false;
        await fetchViewsAndSchedules();
    } catch {
        toast.error('Failed to save view.');
    } finally {
        savingView.value = false;
    }
};

const loadSavedView = (v: SavedView) => {
    Object.assign(filters.value, v.filters);
    applyFilters();
    toast.info(`Loaded view: ${v.name}`);
};

const deleteSavedView = async (v: SavedView) => {
    const id = v.id || v._id;
    if (!id) return;
    try {
        await api.delete(`/analytics/views/${id}`);
        toast.success(`Deleted saved view "${v.name}".`);
        await fetchViewsAndSchedules();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to delete saved view.'));
    }
};

const createSchedule = async () => {
    const recipients = scheduleForm.value.recipientsText
        .split(',')
        .map(s => s.trim())
        .filter(Boolean);
    if (!scheduleForm.value.name || recipients.length === 0 || savingSchedule.value) return;

    savingSchedule.value = true;
    try {
        await api.post('/analytics/scheduled-reports', {
            name: scheduleForm.value.name,
            report_type: scheduleForm.value.report_type,
            format: scheduleForm.value.format,
            frequency: scheduleForm.value.frequency,
            recipients,
            filters: { ...filters.value },
        });
        toast.success('Scheduled report created.');
        showScheduleModal.value = false;
        scheduleForm.value = { name: '', report_type: 'dashboard', format: 'pdf', frequency: 'weekly', recipientsText: '' };
        await fetchViewsAndSchedules();
    } catch {
        toast.error('Failed to schedule report.');
    } finally {
        savingSchedule.value = false;
    }
};

const deleteSchedule = async (s: ScheduledReport) => {
    const id = s.id || s._id;
    if (!id) return;
    const confirmed = await confirmDialog({
        title: 'Remove Scheduled Report',
        message: `Remove recurring report "${s.name}"?`,
        confirmText: 'Remove',
        danger: true,
    });
    if (!confirmed) return;
    try {
        await api.delete(`/analytics/scheduled-reports/${id}`);
        toast.success('Scheduled report removed.');
        await fetchViewsAndSchedules();
    } catch {
        toast.error('Failed to remove schedule.');
    }
};

const lineChartData = computed(() => ({
    labels: stats.value.trend_labels || [],
    datasets: [
        { label: 'Actual Spend (USD)', borderColor: '#0d6efd', backgroundColor: '#0d6efd', data: stats.value.actual_trend || [], tension: 0.3 },
        { label: 'Projected Spend (USD)', borderColor: '#6c757d', backgroundColor: '#6c757d', borderDash: [5, 5], data: stats.value.projected_trend || [], tension: 0.3 },
    ],
}));

const deptLabels = computed(() => Object.keys(stats.value.spending_by_department || {}));
const barChartData = computed(() => ({
    labels: deptLabels.value,
    datasets: [{ label: 'Spend (USD)', backgroundColor: '#0d6efd', borderRadius: 6, data: Object.values(stats.value.spending_by_department || {}) }],
}));

const itemLabels = computed(() => Object.keys(stats.value.top_items || {}));
const doughnutChartData = computed(() => ({
    labels: itemLabels.value,
    datasets: [{ backgroundColor: ['#0d6efd', '#198754', '#ffc107', '#dc3545', '#0dcaf0', '#6610f2', '#fd7e14'], data: Object.values(stats.value.top_items || {}) }],
}));

const baseChartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: { legend: { position: 'bottom' as const } },
};

const deptBarOptions = {
    ...baseChartOptions,
    onClick: (_event: ChartEvent, elements: ActiveElement[]) => {
        const first = elements[0];
        if (first && deptLabels.value[first.index]) {
            openDrilldown('department', deptLabels.value[first.index]!);
        }
    },
};

const itemDoughnutOptions = {
    ...baseChartOptions,
    onClick: (_event: ChartEvent, elements: ActiveElement[]) => {
        const first = elements[0];
        if (first && itemLabels.value[first.index]) {
            openDrilldown('item', itemLabels.value[first.index]!);
        }
    },
};

const formatCurrency = (val: number) =>
    new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(val || 0);

const reportRows = computed<Record<string, unknown>[]>(() => {
    if (!reportData.value) return [];
    return (reportData.value.rows as Record<string, unknown>[]) || [];
});

const reportBuckets = computed<Record<string, unknown> | null>(() => {
    if (!reportData.value || !reportData.value.buckets || typeof reportData.value.buckets !== 'object') return null;
    return reportData.value.buckets as Record<string, unknown>;
});

const reportOverdueRequests = computed<Record<string, unknown>[]>(() => {
    if (!reportData.value || !Array.isArray(reportData.value.overdue_requests)) return [];
    return reportData.value.overdue_requests as Record<string, unknown>[];
});

onMounted(async () => {
    await Promise.all([fetchDashboard(), fetchViewsAndSchedules()]);
});
</script>

<script lang="ts">
export default { name: 'AnalyticsDashboardView' };
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-0">{{ t('analytics.title') }}</h3>
                <p class="text-muted mb-0 small">{{ t('analytics.subtitle') }}</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button @click="showSaveViewModal = true" class="btn btn-outline-secondary btn-sm fw-bold">
                    <i class="fa-solid fa-bookmark me-1"></i>{{ t('analytics.saveView') }}
                </button>
                <button v-if="canExportOrSchedule" @click="showScheduleModal = true" class="btn btn-outline-primary btn-sm fw-bold">
                    <i class="fa-solid fa-clock me-1"></i>{{ t('analytics.scheduleEmail') }}
                </button>
                <div v-if="canExportOrSchedule" class="btn-group btn-group-sm">
                    <button @click="exportFile('csv')" class="btn btn-dark fw-bold" :disabled="isExporting">CSV</button>
                    <button @click="exportFile('excel')" class="btn btn-outline-dark fw-bold" :disabled="isExporting">Excel</button>
                    <button @click="exportFile('pdf')" class="btn btn-outline-dark fw-bold" :disabled="isExporting">PDF</button>
                </div>
            </div>
        </div>

        <!-- Ask AI About Spend -->
        <div class="card border-0 shadow-sm mb-3 p-3 border-start border-primary border-4">
            <div class="d-flex align-items-center justify-content-between mb-2 flex-wrap gap-2">
                <div class="small fw-bold text-dark">
                    <i class="fa-solid fa-wand-magic-sparkles text-primary me-2"></i>{{ t('analytics.askAi') }}
                </div>
                <div class="d-flex flex-wrap gap-1">
                    <button
                        v-for="ex in nlExamples"
                        :key="ex"
                        type="button"
                        class="btn btn-sm btn-light border rounded-pill py-0 px-2"
                        style="font-size: 0.72rem;"
                        @click="runNlSpendQuery(ex)"
                    >
                        "{{ ex }}"
                    </button>
                </div>
            </div>
            <div class="input-group input-group-sm">
                <input
                    v-model="nlQuery"
                    type="text"
                    class="form-control"
                    :placeholder="t('analytics.askPlaceholder')"
                    @keyup.enter="runNlSpendQuery()"
                >
                <button class="btn btn-primary fw-bold px-3" type="button" :disabled="nlLoading || nlQuery.trim().length < 3" @click="runNlSpendQuery()">
                    <span v-if="nlLoading" class="spinner-border spinner-border-sm me-1"></span>
                    <i v-else class="fa-solid fa-magnifying-glass-chart me-1"></i>{{ t('analytics.askBtn') }}
                </button>
                <button v-if="nlResult" class="btn btn-outline-secondary" type="button" @click="nlResult = null">{{ t('common.clear') }}</button>
            </div>

            <div v-if="nlResult" class="mt-3 pt-3 border-top">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <div class="fw-bold text-dark small">{{ nlResult.summary }}</div>
                    <div class="d-flex flex-wrap gap-1 small">
                        <span class="badge bg-light text-dark border">{{ nlResult.parsed_filters.date_from }} → {{ nlResult.parsed_filters.date_to }}</span>
                        <span v-for="d in nlResult.parsed_filters.departments" :key="d" class="badge bg-primary bg-opacity-10 text-primary border">{{ d }}</span>
                        <span v-for="c in nlResult.parsed_filters.categories" :key="c" class="badge bg-info bg-opacity-10 text-dark border">{{ c }}</span>
                        <span v-if="nlResult.parsed_filters.min_amount_usd !== null" class="badge bg-warning bg-opacity-25 text-dark border">≥ ${{ nlResult.parsed_filters.min_amount_usd.toLocaleString() }}</span>
                        <span v-if="nlResult.parsed_filters.max_amount_usd !== null" class="badge bg-warning bg-opacity-25 text-dark border">≤ ${{ nlResult.parsed_filters.max_amount_usd.toLocaleString() }}</span>
                    </div>
                </div>
                <div v-if="nlResult.results.length > 0" class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="bg-light text-muted text-uppercase">
                            <tr><th>ID</th><th>Requester</th><th>Dept / Category</th><th>Vendor</th><th>Status</th><th class="text-end">USD Equiv.</th><th></th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in nlResult.results.slice(0, 10)" :key="r.id">
                                <td class="font-monospace fw-bold">#{{ formatShortId(r.id) }}</td>
                                <td>{{ r.requester }}</td>
                                <td>{{ r.department }} <span class="text-muted">/ {{ r.category }}</span></td>
                                <td>{{ r.vendor || '—' }}</td>
                                <td><span class="badge" :class="getRequisitionStatusBadge(r.status)">{{ r.status }}</span></td>
                                <td class="text-end fw-bold">{{ formatCurrency(r.amount_usd) }}</td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" @click="router.push(`/requisition/${r.id}`)">Open</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Multi-Dimensional Filter Toolbar -->
        <div class="card border-0 shadow-sm mb-4 p-3">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label small fw-bold text-secondary mb-1">From</label>
                    <input v-model="filters.date_from" type="date" class="form-control form-control-sm">
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label small fw-bold text-secondary mb-1">To</label>
                    <input v-model="filters.date_to" type="date" class="form-control form-control-sm">
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label small fw-bold text-secondary mb-1">Date Basis</label>
                    <select v-model="filters.date_basis" class="form-select form-select-sm">
                        <option value="approved">Approved Date</option>
                        <option value="po">PO Issued Date</option>
                        <option value="paid">Paid Date</option>
                        <option value="created">Created Date</option>
                    </select>
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label small fw-bold text-secondary mb-1">Department</label>
                    <select v-model="filters.department" class="form-select form-select-sm">
                        <option value="">All Departments</option>
                        <option v-for="d in departments.filter(Boolean)" :key="d" :value="d">{{ d }}</option>
                    </select>
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label small fw-bold text-secondary mb-1">Category</label>
                    <select v-model="filters.category" class="form-select form-select-sm">
                        <option value="">All Categories</option>
                        <option v-for="c in categories.filter(Boolean)" :key="c" :value="c">{{ c }}</option>
                    </select>
                </div>
                <div class="col-6 col-md-2 col-xl-1">
                    <label class="form-label small fw-bold text-secondary mb-1">Curr.</label>
                    <select v-model="filters.currency" class="form-select form-select-sm">
                        <option value="">All</option>
                        <option value="USD">USD</option>
                        <option value="IDR">IDR</option>
                    </select>
                </div>
                <div class="col-12 col-md-2 col-xl-1">
                    <button @click="applyFilters" class="btn btn-primary btn-sm w-100 fw-bold">{{ t('analytics.apply') }}</button>
                </div>
            </div>

            <div v-if="savedViews.length > 0" class="mt-2 pt-2 border-top d-flex align-items-center gap-2 flex-wrap small">
                <span class="text-muted fw-bold">Saved Views:</span>
                <span
                    v-for="v in savedViews"
                    :key="v.id || v._id"
                    class="btn-group btn-group-sm"
                >
                    <button
                        type="button"
                        @click="loadSavedView(v)"
                        class="btn btn-sm btn-light border rounded-start-pill py-0 px-2"
                    >
                        {{ v.name }}
                    </button>
                    <button
                        type="button"
                        @click="deleteSavedView(v)"
                        class="btn btn-sm btn-light border border-start-0 rounded-end-pill py-0 px-2 text-danger"
                        :aria-label="`Delete view ${v.name}`"
                    >
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </span>
            </div>
        </div>

        <!-- Section Navigation -->
        <ul class="nav nav-pills mb-4 gap-2 flex-wrap">
            <li class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeSection === 'overview' }" @click="activeSection = 'overview'">Executive Overview</button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeSection === 'reports' }" @click="activeSection = 'reports'; fetchReport()">Financial &amp; Ops Reports (8)</button>
            </li>
            <li v-if="canExportOrSchedule" class="nav-item">
                <button class="nav-link fw-bold" :class="{ active: activeSection === 'schedules' }" @click="activeSection = 'schedules'">Scheduled Reports ({{ scheduledReports.length }})</button>
            </li>
        </ul>

        <!-- SECTION 1: OVERVIEW -->
        <div v-if="activeSection === 'overview'">
            <AsyncState :loading="loading" :error="loadError" @retry="fetchDashboard">
                <div>
                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <div class="card border-0 shadow-sm bg-primary text-white h-100">
                            <div class="card-body p-4">
                                <h6 class="text-uppercase fw-bold opacity-75 mb-1">Period Spend ({{ filters.date_basis }})</h6>
                                <h2 class="fw-bold mb-1 display-6">{{ formatCurrency(stats.total_spent_this_month_usd) }}</h2>
                                <div v-if="stats.comparison" class="small opacity-75">
                                    <span class="badge bg-white text-dark me-1">
                                        {{ stats.comparison.delta_pct >= 0 ? '+' : '' }}{{ stats.comparison.delta_pct }}%
                                    </span>
                                    vs prior period ({{ formatCurrency(stats.comparison.previous_spend_usd) }})
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card border-0 shadow-sm bg-dark text-white h-100">
                            <div class="card-body p-4">
                                <h6 class="text-uppercase fw-bold opacity-75 mb-1">Projected Period End</h6>
                                <h2 class="fw-bold mb-1 display-6 text-info">{{ formatCurrency(stats.projected_total_month_spend) }}</h2>
                                <div class="small opacity-75">{{ stats.request_count ?? 0 }} spend transactions in window</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card border-0 shadow-sm bg-white h-100">
                            <div class="card-body p-4 d-flex flex-column justify-content-center align-items-center text-center">
                                <h6 class="text-uppercase text-muted fw-bold mb-1">Avg Cycle Time (Req to Pay)</h6>
                                <h2 class="fw-bold text-dark mb-0 display-6">{{ stats.avg_cycle_time_days }} <span class="fs-5 text-muted">Days</span></h2>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Expanded Anomalies -->
                <div v-if="stats.anomalies.length > 0" class="card border-0 shadow-sm border-start border-danger border-4 mb-4">
                    <div class="card-body">
                        <h6 class="fw-bold text-danger mb-2"><i class="fa-solid fa-shield-halved me-2"></i>Anomalies Detected ({{ stats.anomalies.length }})</h6>
                        <div class="d-flex flex-column gap-2 small">
                            <div v-for="(anomaly, index) in stats.anomalies" :key="index" class="d-flex justify-content-between align-items-center bg-light p-2 px-3 rounded">
                                <div>
                                    <span class="badge me-2 text-uppercase" :class="anomaly.severity === 'high' ? 'bg-danger' : 'bg-warning text-dark'">{{ anomaly.severity || 'medium' }}</span>
                                    <strong>{{ anomaly.type }}:</strong> {{ anomaly.description }}
                                </div>
                                <span v-if="anomaly.requests?.length" class="badge bg-secondary">{{ anomaly.requests.length }} req(s)</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold text-dark mb-3">Burn Rate &amp; Forecast</h6>
                        <div style="height: 320px;">
                            <Line v-if="lineChartData.labels.length" :data="lineChartData" :options="baseChartOptions" />
                        </div>
                    </div>
                </div>

                <div class="row g-4 mb-4">
                    <div class="col-lg-8">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-dark mb-0">Department Spend Distribution</h6>
                                    <span class="small text-muted">Click any bar to drill down</span>
                                </div>
                                <div style="height: 300px;">
                                    <Bar v-if="barChartData.labels.length" :data="barChartData" :options="deptBarOptions" />
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-dark mb-0">Top Spending Items</h6>
                                    <span class="small text-muted">Click slice</span>
                                </div>
                                <div style="height: 300px;">
                                    <Doughnut v-if="doughnutChartData.labels.length" :data="doughnutChartData" :options="itemDoughnutOptions" />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card border-0 shadow-sm boxq-cv-auto">
                    <div class="card-body p-4">
                        <h6 class="fw-bold text-dark mb-3">Vendor Spend Analysis (Click vendor to drill down)</h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="bg-light">
                                    <tr>
                                        <th class="small text-secondary">Vendor Name</th>
                                        <th class="small text-secondary text-end">Total Volume (USD)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="(amount, vendor) in stats.vendor_analysis"
                                        :key="vendor"
                                        style="cursor: pointer;"
                                        @click="openDrilldown('vendor', String(vendor))"
                                    >
                                        <td class="fw-bold text-primary">{{ vendor }}</td>
                                        <td class="text-end fw-bold">{{ formatCurrency(amount) }}</td>
                                    </tr>
                                    <tr v-if="Object.keys(stats.vendor_analysis || {}).length === 0">
                                        <td colspan="2" class="text-center text-muted py-3">No vendor spend in selected period.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            </AsyncState>
        </div>

        <!-- SECTION 2: 8 REPORTS -->
        <div v-if="activeSection === 'reports'">
            <div class="d-flex flex-wrap gap-2 mb-3">
                <button
                    v-for="tab in reportTabs"
                    :key="tab.slug"
                    class="btn btn-sm fw-bold"
                    :class="activeReportSlug === tab.slug ? 'btn-dark' : 'btn-outline-secondary'"
                    @click="fetchReport(tab.slug)"
                >
                    {{ tab.label }}
                </button>
            </div>

            <div class="card border-0 shadow-sm p-4">
                <AsyncState :loading="reportLoading" :error="reportError" @retry="fetchReport(activeReportSlug)">
                <div v-if="reportData">
                    <div v-if="reportData.summary" class="row g-2 mb-4">
                        <div v-for="(val, key) in (reportData.summary as Record<string, unknown>)" :key="key" class="col-md-3">
                            <div class="bg-light p-3 rounded">
                                <div class="small text-muted text-uppercase fw-bold">{{ String(key).replace(/_/g, ' ') }}</div>
                                <div class="fs-5 fw-bold text-dark">{{ typeof val === 'number' ? val.toLocaleString() : val }}</div>
                            </div>
                        </div>
                    </div>

                    <div v-if="reportBuckets" class="row g-2 mb-4">
                        <div v-for="(val, key) in reportBuckets" :key="key" class="col-6 col-md-3">
                            <div class="bg-light p-3 rounded border h-100">
                                <div class="small text-muted text-uppercase fw-bold">{{ String(key).replace(/_/g, ' ') }}</div>
                                <div class="fs-5 fw-bold text-dark mt-1">
                                    {{ typeof val === 'number' ? formatCurrency(val) : (typeof val === 'object' && val !== null ? formatCurrency(Number((val as Record<string, unknown>).amount_usd ?? (val as Record<string, unknown>).total ?? 0)) : val) }}
                                </div>
                                <div v-if="typeof val === 'object' && val !== null && 'count' in (val as Record<string, unknown>)" class="small text-muted">
                                    {{ (val as Record<string, unknown>).count }} invoice(s)
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive" v-if="reportRows.length > 0">
                        <table class="table table-sm table-hover align-middle">
                            <thead class="bg-light small text-uppercase text-muted">
                                <tr>
                                    <th v-for="col in Object.keys(reportRows[0] || {})" :key="col">{{ col.replace(/_/g, ' ') }}</th>
                                </tr>
                            </thead>
                            <tbody class="small">
                                <tr v-for="(row, idx) in reportRows" :key="idx">
                                    <td v-for="col in Object.keys(reportRows[0] || {})" :key="col">
                                        {{ Array.isArray(row[col]) ? (row[col] as string[]).join(', ') : (row[col] ?? '—') }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div v-if="reportOverdueRequests.length > 0" class="mt-4">
                        <h6 class="fw-bold text-danger small text-uppercase mb-2">Overdue Approval Requests ({{ reportOverdueRequests.length }})</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead class="bg-light small text-uppercase text-muted">
                                    <tr>
                                        <th v-for="col in Object.keys(reportOverdueRequests[0] || {})" :key="col">{{ col.replace(/_/g, ' ') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="small">
                                    <tr v-for="(row, idx) in reportOverdueRequests" :key="idx">
                                        <td v-for="col in Object.keys(reportOverdueRequests[0] || {})" :key="col">
                                            {{ row[col] ?? '—' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div v-if="reportRows.length === 0 && !reportBuckets && reportOverdueRequests.length === 0" class="text-center text-muted py-4 small">No records matched this report for the current filter window.</div>
                </div>
                </AsyncState>
            </div>
        </div>

        <!-- SECTION 3: SCHEDULED REPORTS -->
        <div v-if="activeSection === 'schedules'" class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="bg-light text-uppercase text-muted">
                        <tr><th class="ps-4">Name</th><th>Report</th><th>Format</th><th>Frequency</th><th>Recipients</th><th class="pe-4 text-end">Action</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in scheduledReports" :key="s.id || s._id">
                            <td class="ps-4 fw-bold">{{ s.name }}</td>
                            <td>{{ s.report_type }}</td>
                            <td class="text-uppercase"><span class="badge bg-dark">{{ s.format }}</span></td>
                            <td class="text-capitalize">{{ s.frequency }}</td>
                            <td class="text-muted">{{ s.recipients.join(', ') }}</td>
                            <td class="pe-4 text-end">
                                <button @click="deleteSchedule(s)" class="btn btn-sm btn-outline-danger">Remove</button>
                            </td>
                        </tr>
                        <tr v-if="scheduledReports.length === 0"><td colspan="6" class="text-center py-4 text-muted">No scheduled email reports configured yet.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Drill-Down Modal -->
        <div v-if="showDrilldown" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showDrilldown" class="modal d-block" tabindex="-1" @click.self="showDrilldown = false">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Transaction Drill-Down — {{ drilldownTitle }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showDrilldown = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div v-if="drilldownLoading" class="text-center py-4"><div class="spinner-border text-primary"></div></div>
                        <div v-else class="table-responsive">
                            <table class="table table-hover table-sm align-middle small mb-0">
                                <thead class="bg-light text-uppercase text-muted">
                                    <tr><th>ID</th><th>Requester</th><th>Dept</th><th>Vendor</th><th>Status</th><th class="text-end">USD Equiv.</th><th></th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="row in drilldownRows" :key="row.id">
                                        <td class="font-monospace fw-bold">#{{ formatShortId(row.id) }}</td>
                                        <td>{{ row.requester }}</td>
                                        <td>{{ row.department }}</td>
                                        <td>{{ row.vendor_account_name || '—' }}</td>
                                        <td><span class="badge" :class="getRequisitionStatusBadge(row.status)">{{ row.status }}</span></td>
                                        <td class="text-end fw-bold">{{ formatCurrency(row.base_amount_usd) }}</td>
                                        <td class="text-end"><button @click="router.push(`/requisition/${row.id}`)" class="btn btn-sm btn-outline-primary">Open</button></td>
                                    </tr>
                                    <tr v-if="drilldownRows.length === 0"><td colspan="7" class="text-center text-muted py-4">No transactions found.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Save View Modal -->
        <div v-if="showSaveViewModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showSaveViewModal" class="modal d-block" tabindex="-1" @click.self="showSaveViewModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Save Current Analytics View</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showSaveViewModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <label class="form-label small fw-bold text-secondary">View Name</label>
                        <input v-model="newViewName" type="text" class="form-control" placeholder="e.g. Q4 IT Hardware Spend (Paid Basis)">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showSaveViewModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="saveCurrentView" :disabled="savingView || !newViewName.trim()">
                            <span v-if="savingView" class="spinner-border spinner-border-sm me-2"></span>Save View
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Schedule Report Modal -->
        <div v-if="showScheduleModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showScheduleModal" class="modal d-block" tabindex="-1" @click.self="showScheduleModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Schedule Recurring Email Report</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showScheduleModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-2"><label class="form-label small fw-bold text-secondary">Schedule Name</label><input v-model="scheduleForm.name" class="form-control form-control-sm" placeholder="Weekly CFO Spend Digest"></div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold text-secondary">Report Type</label>
                            <select v-model="scheduleForm.report_type" class="form-select form-select-sm">
                                <option value="dashboard">Executive Dashboard Overview</option>
                                <option v-for="tab in reportTabs" :key="tab.slug" :value="tab.slug">{{ tab.label }}</option>
                            </select>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-bold text-secondary">Format</label>
                                <select v-model="scheduleForm.format" class="form-select form-select-sm"><option value="pdf">PDF</option><option value="excel">Excel</option><option value="csv">CSV</option></select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-bold text-secondary">Frequency</label>
                                <select v-model="scheduleForm.frequency" class="form-select form-select-sm"><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option></select>
                            </div>
                        </div>
                        <div>
                            <label class="form-label small fw-bold text-secondary">Recipients (comma-separated emails)</label>
                            <input v-model="scheduleForm.recipientsText" class="form-control form-control-sm" placeholder="cfo@company.com, finance@company.com">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showScheduleModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="createSchedule" :disabled="savingSchedule || !scheduleForm.name || !scheduleForm.recipientsText">
                            <span v-if="savingSchedule" class="spinner-border spinner-border-sm me-2"></span>Create Schedule
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
