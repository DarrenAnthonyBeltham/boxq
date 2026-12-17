<script setup lang="ts">
import { ref, onMounted, watch, computed } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { promptDialog } from '../../composables/useDialog';
import { formatMoney, formatShortId, getRequisitionStatusBadge } from '../../utils/formatting';

interface Item {
    name: string;
    qty: number;
    price: number;
}

interface Requisition {
    _id: string;
    id: string;
    user_id?: string;
    requester: string;
    department: string;
    items: Item[];
    total_price: number;
    currency: string;
    status: string;
    created_at: string;
    can?: { update?: boolean };
}

interface SavedFilter {
    id?: string;
    _id?: string;
    name: string;
    filters: { search?: string; status?: string };
}

interface OnboardingState {
    dismissed: boolean;
    completed?: number;
    total?: number;
    steps: { key: string; title: string; route: string; done: boolean }[];
}

interface VendorOption {
    id?: string;
    _id?: string;
    name: string;
    status?: string;
}

const router = useRouter();
const toast = useToast();
const authStore = useAuthStore();
const { t, translateStatus } = useI18n();

const canBulkApprove = computed(() => ['manager', 'vp', 'finance', 'admin'].includes(authStore.userRole));
const canBulkAssign = computed(() => ['finance', 'admin'].includes(authStore.userRole));
const eligibleVendors = computed(() =>
    vendors.value.filter(v => !v.status || !['blocked', 'suspended'].includes(v.status))
);

const requisitions = ref<Requisition[]>([]);
const savedFilters = ref<SavedFilter[]>([]);
const onboarding = ref<OnboardingState | null>(null);
const vendors = ref<VendorOption[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);

const searchQuery = ref('');
const statusFilter = ref('');
const pagination = ref({ current_page: 1, last_page: 1, total: 0, per_page: 15 });

const selectedIds = ref<string[]>([]);
const bulkVendorId = ref('');
const bulkBusy = ref(false);

let searchTimeout: ReturnType<typeof setTimeout> | null = null;

const reqId = (r: Requisition) => String(r._id || r.id);

const canEditDraft = (req: Requisition) => {
    if (req.status !== 'Draft') return false;
    if (typeof req.can?.update === 'boolean') return req.can.update;
    const currentUserId = String(authStore.currentUser?.id || authStore.currentUser?._id || '');
    return req.user_id === currentUserId || authStore.userRole === 'admin';
};

const fetchRequisitions = async (page = 1) => {
    loading.value = true;
    loadError.value = null;
    selectedIds.value = [];
    try {
        const response = await api.get('/requisitions', {
            params: { page, search: searchQuery.value, status: statusFilter.value },
        });
        requisitions.value = response.data.data || [];
        const meta = response.data.meta || response.data;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? requisitions.value.length,
            per_page: meta.per_page ?? 15,
        };
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Failed to load requisitions.');
    } finally {
        loading.value = false;
    }
};

const fetchExtras = async () => {
    try {
        const [fRes, oRes] = await Promise.all([
            api.get('/saved-filters', { params: { resource: 'requisitions' } }),
            api.get('/onboarding'),
        ]);
        savedFilters.value = fRes.data || [];
        onboarding.value = oRes.data;
        if (canBulkAssign.value) {
            const vRes = await api.get('/vendors', { params: { all: 1 } });
            vendors.value = Array.isArray(vRes.data) ? vRes.data : (vRes.data.data || []);
        }
    } catch {
        // Non-fatal
    }
};

const saveCurrentFilter = async () => {
    const name = await promptDialog({
        title: 'Save Current Filter',
        message: 'Name this search and status filter so you can re-apply it in one click.',
        placeholder: 'e.g. Pending Approvals',
        confirmText: 'Save Filter',
    });
    if (!name?.trim()) return;
    try {
        await api.post('/saved-filters', {
            resource: 'requisitions',
            name: name.trim(),
            filters: { search: searchQuery.value, status: statusFilter.value },
        });
        toast.success('Filter saved.');
        await fetchExtras();
    } catch {
        toast.error('Failed to save filter.');
    }
};

const applySavedFilter = (f: SavedFilter) => {
    searchQuery.value = f.filters?.search || '';
    statusFilter.value = f.filters?.status || '';
    fetchRequisitions(1);
};

const deleteSavedFilter = async (f: SavedFilter) => {
    const id = f.id || f._id;
    if (!id) return;
    try {
        await api.delete(`/saved-filters/${id}`);
        toast.success('Saved filter removed.');
        await fetchExtras();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to remove saved filter.'));
    }
};

const dismissOnboarding = async () => {
    await api.post('/onboarding/dismiss').catch(() => {});
    if (onboarding.value) onboarding.value.dismissed = true;
};

const toggleSelect = (id: string) => {
    const idx = selectedIds.value.indexOf(id);
    if (idx >= 0) selectedIds.value.splice(idx, 1);
    else selectedIds.value.push(id);
};

const runBulkApprove = async () => {
    if (selectedIds.value.length === 0) return;
    bulkBusy.value = true;
    try {
        const res = await api.post('/requisitions/bulk-approve', { ids: selectedIds.value });
        toast.success(`Approved ${res.data.succeeded.length} request(s).${res.data.failed.length ? ` ${res.data.failed.length} skipped.` : ''}`);
        selectedIds.value = [];
        await fetchRequisitions(pagination.value.current_page);
    } catch {
        toast.error('Bulk approval failed.');
    } finally {
        bulkBusy.value = false;
    }
};

const runBulkAssignVendor = async () => {
    if (selectedIds.value.length === 0 || !bulkVendorId.value) return;
    bulkBusy.value = true;
    try {
        const res = await api.post('/requisitions/bulk-assign-vendor', {
            ids: selectedIds.value,
            vendor_id: bulkVendorId.value,
        });
        toast.success(`Created ${res.data.succeeded.length} PO(s).${res.data.failed.length ? ` ${res.data.failed.length} skipped.` : ''}`);
        selectedIds.value = [];
        bulkVendorId.value = '';
        await fetchRequisitions(pagination.value.current_page);
    } catch {
        toast.error('Bulk vendor assignment failed.');
    } finally {
        bulkBusy.value = false;
    }
};

onMounted(() => {
    fetchRequisitions(1);
    fetchExtras();
});

watch(searchQuery, () => {
    if (searchTimeout) clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => fetchRequisitions(1), 400);
});

const viewDetails = (id: string) => router.push(`/requisition/${id}`);

const getStatusBadge = (status: string) => getRequisitionStatusBadge(status);

const formatDate = (dateString: string) =>
    new Date(dateString).toLocaleDateString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric' });
const formatId = (id: string) => '#' + formatShortId(id);
</script>

<script lang="ts">
export default { name: 'RequisitionDashboard' };
</script>

<template>
    <MainLayout>
        <div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('dashboard.title', 'Overview') }}</h3>
                <p class="text-muted mb-0">{{ t('dashboard.subtitle', 'Track, bulk-process, and manage purchase requests.') }}</p>
            </div>
            <router-link to="/create" class="btn btn-dark fw-bold shadow-sm px-4">
                <i class="fa-solid fa-plus me-2"></i>{{ t('dashboard.newRequest', 'New Request') }}
            </router-link>
        </div>

        <!-- Role-Aware Onboarding Checklist -->
        <div
            v-if="onboarding && !onboarding.dismissed && Array.isArray(onboarding.steps) && onboarding.steps.some(s => !s.done)"
            class="card border-0 shadow-sm mb-4 border-start border-primary border-4"
        >
            <div class="card-body p-3 px-4">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div class="fw-bold text-dark small">
                        <i class="fa-solid fa-rocket text-primary me-2"></i>
                        Getting Started ({{ onboarding.completed }}/{{ onboarding.total }} completed)
                    </div>
                    <button @click="dismissOnboarding" class="btn btn-sm btn-link text-muted text-decoration-none p-0">Dismiss</button>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <router-link
                        v-for="step in onboarding.steps"
                        :key="step.key"
                        :to="step.route"
                        class="badge text-decoration-none p-2 px-3"
                        :class="step.done ? 'bg-success bg-opacity-10 text-success' : 'bg-light text-dark border'"
                    >
                        <i class="fa-solid me-1" :class="step.done ? 'fa-check-circle' : 'fa-circle-dot text-primary'"></i>
                        {{ step.title }}
                    </router-link>
                </div>
            </div>
        </div>

        <!-- Bulk Action Bar -->
        <div v-if="selectedIds.length > 0 && (canBulkApprove || canBulkAssign)" class="alert alert-dark d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 py-2 px-3 shadow-sm">
            <span class="fw-bold small">{{ selectedIds.length }} requisition(s) selected</span>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <button v-if="canBulkApprove" @click="runBulkApprove" class="btn btn-success btn-sm fw-bold" :disabled="bulkBusy">
                    <i class="fa-solid fa-check-double me-1"></i>{{ t('dashboard.bulkApprove', 'Bulk Approve') }}
                </button>
                <div v-if="canBulkAssign" class="input-group input-group-sm" style="width: 260px;">
                    <select v-model="bulkVendorId" class="form-select">
                        <option value="" disabled>Bulk assign vendor...</option>
                        <option v-for="v in eligibleVendors" :key="v.id || v._id" :value="v.id || v._id">{{ v.name }}</option>
                    </select>
                    <button @click="runBulkAssignVendor" class="btn btn-primary fw-bold" :disabled="bulkBusy || !bulkVendorId">Assign</button>
                </div>
                <button @click="selectedIds = []" class="btn btn-outline-light btn-sm">Clear</button>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3 overflow-hidden">
            <div class="card-header bg-white border-bottom p-3">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
                    <div class="input-group" style="max-width: 350px;">
                        <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                        <input v-model="searchQuery" type="text" class="form-control border-start-0 bg-light" :placeholder="t('dashboard.searchPlaceholder', 'Search by name, dept, or details...')">
                    </div>

                    <div class="d-flex gap-2 align-items-center">
                        <select v-model="statusFilter" @change="fetchRequisitions(1)" class="form-select bg-light" style="max-width: 200px;">
                            <option value="">{{ t('dashboard.allStatuses', 'All Statuses') }}</option>
                            <option value="Draft">Draft</option>
                            <option value="Pending">Pending</option>
                            <option value="Approved">Approved</option>
                            <option value="PO Created">PO Created</option>
                            <option value="Received">Received</option>
                            <option value="Processing Payment">Processing Payment</option>
                            <option value="Partially Paid">Partially Paid</option>
                            <option value="Payment Failed">Payment Failed</option>
                            <option value="Paid">Paid</option>
                            <option value="Reconciled">Reconciled</option>
                            <option value="Rejected">Rejected</option>
                            <option value="Cancelled">Cancelled</option>
                        </select>
                        <button @click="saveCurrentFilter" class="btn btn-outline-secondary btn-sm text-nowrap" title="Save current filter" aria-label="Save current filter">
                            <i class="fa-solid fa-bookmark" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div v-if="savedFilters.length > 0" class="d-flex flex-wrap gap-1 mt-2 pt-2 border-top small align-items-center">
                    <span class="text-muted fw-bold me-1">Saved:</span>
                    <span v-for="f in savedFilters" :key="f.id || f._id" class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-sm btn-light border rounded-start-pill py-0 px-2" @click="applySavedFilter(f)">
                            {{ f.name }}
                        </button>
                        <button type="button" class="btn btn-sm btn-light border border-start-0 rounded-end-pill py-0 px-2 text-danger" :aria-label="`Delete filter ${f.name}`" @click="deleteSavedFilter(f)">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                        </button>
                    </span>
                </div>
            </div>

            <AsyncState
                :loading="loading"
                :error="loadError"
                :empty="requisitions.length === 0"
                :empty-title="t('dashboard.noRequests')"
                empty-icon="fa-file-invoice"
                @retry="fetchRequisitions(pagination.current_page)"
            >
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light text-muted small fw-bold text-uppercase">
                            <tr>
                                <th v-if="canBulkApprove || canBulkAssign" class="py-3 ps-4 border-0" style="width: 36px;"></th>
                                <th class="py-3 px-4 border-0">ID</th>
                                <th class="py-3 border-0">Requester</th>
                                <th class="py-3 border-0">Department</th>
                                <th class="py-3 border-0 text-center">Items</th>
                                <th class="py-3 border-0">Total</th>
                                <th class="py-3 border-0">Status</th>
                                <th class="py-3 border-0">Date</th>
                                <th class="py-3 px-4 border-0 text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="req in requisitions" :key="reqId(req)" class="border-bottom">
                                <td v-if="canBulkApprove || canBulkAssign" class="ps-4">
                                    <input
                                        type="checkbox"
                                        class="form-check-input"
                                        :checked="selectedIds.includes(reqId(req))"
                                        @change="toggleSelect(reqId(req))"
                                    >
                                </td>
                                <td class="px-4 py-3">
                                    <router-link :to="`/requisition/${reqId(req)}`" class="text-primary fw-bold font-monospace text-decoration-none">
                                        {{ formatId(reqId(req)) }}
                                    </router-link>
                                </td>
                                <td class="py-3 fw-bold text-dark">{{ req.requester }}</td>
                                <td class="py-3"><span class="badge border text-dark bg-white shadow-sm">{{ req.department }}</span></td>
                                <td class="py-3 text-center text-muted">{{ req.items ? req.items.length : 0 }}</td>
                                <td class="py-3 fw-bold text-dark">{{ formatMoney(req.total_price, req.currency) }}</td>
                                <td class="py-3"><span class="badge rounded-pill px-3 py-2 fw-medium" :class="getStatusBadge(req.status)">{{ translateStatus(req.status) }}</span></td>
                                <td class="py-3 text-muted small">{{ formatDate(req.created_at) }}</td>
                                <td class="px-4 py-3 text-end text-nowrap">
                                    <router-link v-if="canEditDraft(req)" :to="`/create?id=${reqId(req)}`" class="btn btn-outline-primary btn-sm px-3 fw-bold shadow-sm me-1">
                                        Edit Draft
                                    </router-link>
                                    <button v-else-if="req.status === 'Approved'" @click="viewDetails(reqId(req))" class="btn btn-primary btn-sm px-3 fw-bold shadow-sm">Process</button>
                                    <button v-else @click="viewDetails(reqId(req))" class="btn btn-light border btn-sm px-3 shadow-sm text-dark">{{ t('dashboard.view') }}</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <PaginationBar
                    :current-page="pagination.current_page"
                    :last-page="pagination.last_page"
                    :total="pagination.total"
                    @change="fetchRequisitions"
                />
            </AsyncState>
        </div>
    </MainLayout>
</template>
