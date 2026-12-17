<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { formatMoney } from '../../utils/formatting';

interface RfqLine {
    line_id?: string;
    name: string;
    specs?: string;
    qty: number;
    unit?: string;
    baseline_unit_price: number;
}

interface RfqRecord {
    id?: string;
    _id?: string;
    rfq_number: string;
    title: string;
    department: string;
    category: string;
    currency: string;
    status: string;
    submission_deadline?: string;
    items: RfqLine[];
    invited_vendor_ids?: string[];
    converted_requisition_id?: string;
    converted_po_id?: string;
}

interface RankedQuote {
    id: string;
    vendor_id: string;
    vendor_name: string;
    status: string;
    total_amount: number;
    lead_time_days: number;
    payment_terms?: string;
    price_score: number;
    delivery_score: number;
    quality_score: number;
    weighted_score: number;
    savings_vs_baseline: number;
    savings_pct: number;
    is_lowest_price: boolean;
}

interface LineMatrixRow {
    line_id: string;
    name: string;
    qty: number;
    baseline_unit_price: number;
    vendor_quotes: { vendor_name: string; unit_price: number | null; is_lowest: boolean }[];
}

interface ComparisonReport {
    baseline_total: number;
    lowest_quote_total: number | null;
    potential_savings: number;
    ranked_quotes: RankedQuote[];
    line_matrix: LineMatrixRow[];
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
const { t } = useI18n();
const canCreatePo = computed(() => ['admin', 'finance'].includes(authStore.userRole));
const canAward = computed(() => ['vp', 'finance', 'admin'].includes(authStore.userRole));
const eligibleVendors = computed(() =>
    vendors.value.filter(v => !v.status || !['blocked', 'suspended'].includes(v.status))
);

const rfqs = ref<RfqRecord[]>([]);
const vendors = ref<VendorOption[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const processing = ref(false);
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });

const showCreateModal = ref(false);
const defaultCreateForm = () => ({
    title: '',
    description: '',
    department: authStore.currentUser?.department || 'Engineering',
    category: 'Hardware',
    currency: 'USD',
    submission_deadline: new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10),
    invited_vendor_ids: [] as string[],
    items: [{ name: '', specs: '', qty: 1, unit: 'unit', baseline_unit_price: 0 }],
});
const createForm = ref(defaultCreateForm());

const openCreateModal = () => {
    createForm.value = defaultCreateForm();
    showCreateModal.value = true;
};

const activeRfq = ref<RfqRecord | null>(null);
const comparison = ref<ComparisonReport | null>(null);
const showQuoteModal = ref(false);
const quoteForm = ref({
    vendor_id: '',
    lead_time_days: 7,
    payment_terms: 'Net 30',
    items: [] as { rfq_line_id: string; name: string; qty: number; unit_price: number }[],
});

const rfqId = (r: RfqRecord) => String(r.id || r._id || '');
const vendorId = (v: VendorOption) => String(v.id || v._id || '');

const fetchRfqs = async (page = 1) => {
    loading.value = true;
    loadError.value = null;
    try {
        const [rfqRes, venRes] = await Promise.all([
            api.get('/rfqs', { params: { page } }),
            api.get('/vendors', { params: { all: 1 } }),
        ]);
        const payload = rfqRes.data;
        rfqs.value = Array.isArray(payload) ? payload : (payload.data || []);
        const meta = payload.meta || payload;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? rfqs.value.length,
        };
        vendors.value = Array.isArray(venRes.data) ? venRes.data : (venRes.data.data || []);
    } catch (error) {
        loadError.value = extractApiError(error, t('rfq.loadError'));
    } finally {
        loading.value = false;
    }
};

const inspectRfq = async (r: RfqRecord) => {
    try {
        const res = await api.get(`/rfqs/${rfqId(r)}`);
        activeRfq.value = res.data.rfq;
        comparison.value = res.data.comparison;
    } catch {
        toast.error('Failed to load RFQ comparison.');
    }
};

const createRfq = async () => {
    processing.value = true;
    try {
        const res = await api.post('/rfqs', createForm.value);
        toast.success(`RFQ ${res.data.rfq_number} created.`);
        showCreateModal.value = false;
        createForm.value = defaultCreateForm();
        await fetchRfqs(1);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to create RFQ.'));
    } finally {
        processing.value = false;
    }
};

const publishRfq = async (r: RfqRecord) => {
    processing.value = true;
    try {
        await api.post(`/rfqs/${rfqId(r)}/publish`);
        toast.success('RFQ published and invited vendors notified.');
        await fetchRfqs(pagination.value.current_page);
        if (activeRfq.value && rfqId(activeRfq.value) === rfqId(r)) {
            await inspectRfq(r);
        }
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Publish failed.'));
    } finally {
        processing.value = false;
    }
};

const openRecordQuote = () => {
    if (!activeRfq.value) return;
    quoteForm.value = {
        vendor_id: '',
        lead_time_days: 7,
        payment_terms: 'Net 30',
        items: (activeRfq.value.items || []).map((i, idx) => ({
            rfq_line_id: i.line_id || `line_${idx}`,
            name: i.name,
            qty: i.qty,
            unit_price: i.baseline_unit_price || 0,
        })),
    };
    showQuoteModal.value = true;
};

const submitQuote = async () => {
    if (!activeRfq.value) return;
    processing.value = true;
    try {
        await api.post(`/rfqs/${rfqId(activeRfq.value)}/quotes`, quoteForm.value);
        toast.success('Vendor quote recorded.');
        showQuoteModal.value = false;
        await inspectRfq(activeRfq.value);
        await fetchRfqs(pagination.value.current_page);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to record quote.'));
    } finally {
        processing.value = false;
    }
};

const awardQuote = async (quoteId: string, createPo: boolean) => {
    if (!activeRfq.value) return;
    processing.value = true;
    try {
        const res = await api.post(`/rfqs/${rfqId(activeRfq.value)}/award/${quoteId}`, { create_po: createPo });
        toast.success(createPo ? 'Quote awarded and converted directly to Purchase Order!' : 'Quote awarded and converted to Draft Requisition!');
        await fetchRfqs(pagination.value.current_page);
        await inspectRfq(activeRfq.value);
        if (res.data.purchase_order?.id) {
            router.push(`/purchase-orders/${res.data.purchase_order.id}`);
        }
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Award failed.'));
    } finally {
        processing.value = false;
    }
};

const toggleVendorInvite = (id: string) => {
    const idx = createForm.value.invited_vendor_ids.indexOf(id);
    if (idx >= 0) createForm.value.invited_vendor_ids.splice(idx, 1);
    else createForm.value.invited_vendor_ids.push(id);
};

onMounted(() => fetchRfqs());
</script>

<script lang="ts">
export default { name: 'RfqHubView' };
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('rfq.title') }}</h3>
                <p class="text-muted mb-0">{{ t('rfq.subtitle') }}</p>
            </div>
            <button @click="openCreateModal" class="btn btn-dark shadow-sm px-4 fw-bold">
                <i class="fa-solid fa-plus me-2"></i>{{ t('rfq.newRfq') }}
            </button>
        </div>

        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white py-3 px-4 fw-bold">Quote Requests</div>
                    <AsyncState
                        :loading="loading"
                        :error="loadError"
                        :empty="!loading && !loadError && rfqs.length === 0"
                        :empty-message="t('rfq.empty')"
                        empty-icon="fa-solid fa-scale-unbalanced"
                        @retry="fetchRfqs(pagination.current_page)"
                    >
                        <div class="list-group list-group-flush">
                            <button
                                v-for="r in rfqs"
                                :key="rfqId(r)"
                                type="button"
                                class="list-group-item list-group-item-action p-3 text-start"
                                :class="activeRfq && rfqId(activeRfq) === rfqId(r) ? 'bg-primary bg-opacity-10' : ''"
                                @click="inspectRfq(r)"
                            >
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="font-monospace fw-bold text-primary">{{ r.rfq_number }}</span>
                                    <span class="badge text-uppercase" :class="r.status === 'awarded' ? 'bg-success' : (r.status === 'open' || r.status === 'evaluating' ? 'bg-primary' : 'bg-secondary')">{{ r.status }}</span>
                                </div>
                                <div class="fw-bold text-dark">{{ r.title }}</div>
                                <div class="small text-muted">{{ r.department }} • {{ r.category }} • {{ r.items?.length || 0 }} item(s) • Due {{ r.submission_deadline || 'N/A' }}</div>
                            </button>
                        </div>
                        <PaginationBar :current-page="pagination.current_page" :last-page="pagination.last_page" :total="pagination.total" @change="fetchRfqs" />
                    </AsyncState>
                </div>
            </div>

            <div class="col-lg-7">
                <div v-if="!activeRfq" class="card border-0 shadow-sm p-5 text-center text-muted">
                    <i class="fa-solid fa-scale-unbalanced fs-1 mb-3 opacity-25"></i>
                    Select an RFQ to view invited vendors, record quotes, and compare bids side-by-side.
                </div>

                <div v-else class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="fw-bold mb-0">{{ activeRfq.rfq_number }} — {{ activeRfq.title }}</h5>
                            <span class="small text-muted">Currency: {{ activeRfq.currency }} • Status: {{ activeRfq.status }}</span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <router-link v-if="activeRfq.converted_requisition_id" :to="`/requisition/${activeRfq.converted_requisition_id}`" class="btn btn-outline-primary btn-sm fw-bold">
                                <i class="fa-solid fa-file-lines me-1"></i>Open Requisition
                            </router-link>
                            <router-link v-if="activeRfq.converted_po_id" :to="`/purchase-orders/${activeRfq.converted_po_id}`" class="btn btn-success btn-sm fw-bold">
                                <i class="fa-solid fa-file-contract me-1"></i>Open Purchase Order
                            </router-link>
                            <button v-if="activeRfq.status === 'draft'" @click="publishRfq(activeRfq)" class="btn btn-primary btn-sm fw-bold" :disabled="processing">
                                Publish &amp; Invite Vendors
                            </button>
                            <button v-if="['open', 'evaluating'].includes(activeRfq.status)" @click="openRecordQuote" class="btn btn-outline-dark btn-sm fw-bold">
                                + Record Quote
                            </button>
                        </div>
                    </div>

                    <div class="card-body p-4" v-if="comparison">
                        <div class="row g-2 mb-4">
                            <div class="col-12 col-sm-4"><div class="bg-light p-2 px-3 rounded h-100"><div class="small text-muted">Baseline</div><div class="fw-bold">{{ formatMoney(comparison.baseline_total, activeRfq.currency) }}</div></div></div>
                            <div class="col-12 col-sm-4"><div class="bg-light p-2 px-3 rounded h-100"><div class="small text-muted">Lowest Bid</div><div class="fw-bold text-primary">{{ comparison.lowest_quote_total !== null ? formatMoney(comparison.lowest_quote_total, activeRfq.currency) : '—' }}</div></div></div>
                            <div class="col-12 col-sm-4"><div class="bg-success bg-opacity-10 p-2 px-3 rounded h-100"><div class="small text-success">Potential Savings</div><div class="fw-bold text-success">{{ formatMoney(comparison.potential_savings, activeRfq.currency) }}</div></div></div>
                        </div>

                        <h6 class="small text-uppercase fw-bold text-muted mb-2">Ranked Bids (60% Price · 25% Lead Time · 15% Vendor Score)</h6>
                        <div class="table-responsive mb-4">
                            <table class="table table-sm table-bordered align-middle">
                                <thead class="bg-light">
                                    <tr><th>Vendor</th><th class="text-end">Total</th><th class="text-center">Lead Time</th><th class="text-center">Score</th><th class="text-end">Savings</th><th class="text-end">Award</th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="q in comparison.ranked_quotes" :key="q.id">
                                        <td class="fw-bold small">
                                            {{ q.vendor_name }}
                                            <span v-if="q.is_lowest_price" class="badge bg-success ms-1">Lowest</span>
                                        </td>
                                        <td class="text-end fw-bold">{{ q.total_amount.toLocaleString() }}</td>
                                        <td class="text-center small">{{ q.lead_time_days }}d</td>
                                        <td class="text-center"><span class="badge bg-dark">{{ q.weighted_score }}</span></td>
                                        <td class="text-end text-success small fw-bold">{{ q.savings_vs_baseline.toLocaleString() }} ({{ q.savings_pct }}%)</td>
                                        <td class="text-end text-nowrap">
                                            <template v-if="activeRfq.status !== 'awarded'">
                                                <button v-if="canAward" @click="awardQuote(q.id, false)" class="btn btn-sm btn-outline-primary me-1" :disabled="processing">To Req</button>
                                                <button v-if="canCreatePo" @click="awardQuote(q.id, true)" class="btn btn-sm btn-success fw-bold" :disabled="processing">To PO</button>
                                            </template>
                                            <span v-else-if="q.status === 'awarded'" class="badge bg-success">Winner</span>
                                        </td>
                                    </tr>
                                    <tr v-if="comparison.ranked_quotes.length === 0"><td colspan="6" class="text-center text-muted small py-3">No quotes submitted yet.</td></tr>
                                </tbody>
                            </table>
                        </div>

                        <div v-if="comparison.line_matrix.length > 0 && comparison.ranked_quotes.length > 0">
                            <h6 class="small text-uppercase fw-bold text-muted mb-2">Line-by-Line Comparison</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered small mb-0">
                                    <thead class="bg-light">
                                        <tr>
                                            <th>Item (Qty)</th>
                                            <th class="text-end">Baseline</th>
                                            <th v-for="q in comparison.ranked_quotes" :key="q.id" class="text-end">{{ q.vendor_name }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="row in comparison.line_matrix" :key="row.line_id">
                                            <td class="fw-bold">{{ row.name }} (×{{ row.qty }})</td>
                                            <td class="text-end text-muted">{{ row.baseline_unit_price.toLocaleString() }}</td>
                                            <td
                                                v-for="(vq, idx) in row.vendor_quotes"
                                                :key="idx"
                                                class="text-end"
                                                :class="vq.is_lowest ? 'bg-success bg-opacity-10 fw-bold text-success' : ''"
                                            >
                                                {{ vq.unit_price !== null ? vq.unit_price.toLocaleString() : '—' }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Create RFQ Modal -->
        <div v-if="showCreateModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showCreateModal" class="modal d-block" tabindex="-1" @click.self="showCreateModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Create Request for Quotation (RFQ)</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showCreateModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-2 mb-3">
                            <div class="col-md-8"><label class="form-label small fw-bold text-secondary">Title</label><input v-model="createForm.title" class="form-control form-control-sm" placeholder="e.g. Q1 Engineering Workstations"></div>
                            <div class="col-md-4"><label class="form-label small fw-bold text-secondary">Deadline</label><input v-model="createForm.submission_deadline" type="date" class="form-control form-control-sm"></div>
                            <div class="col-md-4"><label class="form-label small fw-bold text-secondary">Department</label><input v-model="createForm.department" class="form-control form-control-sm"></div>
                            <div class="col-md-4"><label class="form-label small fw-bold text-secondary">Category</label><input v-model="createForm.category" class="form-control form-control-sm"></div>
                            <div class="col-md-4"><label class="form-label small fw-bold text-secondary">Currency</label><select v-model="createForm.currency" class="form-select form-select-sm"><option value="USD">USD</option><option value="IDR">IDR</option></select></div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary d-block">Invite Vendors</label>
                            <div class="d-flex flex-wrap gap-1">
                                <button
                                    v-for="v in eligibleVendors"
                                    :key="vendorId(v)"
                                    type="button"
                                    class="btn btn-sm"
                                    :class="createForm.invited_vendor_ids.includes(vendorId(v)) ? 'btn-dark' : 'btn-outline-secondary'"
                                    @click="toggleVendorInvite(vendorId(v))"
                                >
                                    {{ v.name }}
                                </button>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label small fw-bold text-secondary mb-0">Requested Line Items</label>
                            <button type="button" @click="createForm.items.push({ name: '', specs: '', qty: 1, unit: 'unit', baseline_unit_price: 0 })" class="btn btn-sm btn-outline-primary">+ Add Line</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="bg-light"><tr><th>Item</th><th style="width:90px;">Qty</th><th style="width:140px;">Baseline Price</th><th style="width:44px;"></th></tr></thead>
                                <tbody>
                                    <tr v-for="(item, idx) in createForm.items" :key="idx">
                                        <td><input v-model="item.name" class="form-control form-control-sm" placeholder="Item description"></td>
                                        <td><input v-model.number="item.qty" type="number" min="1" class="form-control form-control-sm"></td>
                                        <td><input v-model.number="item.baseline_unit_price" type="number" min="0" step="0.01" class="form-control form-control-sm"></td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-link text-danger p-0" :disabled="createForm.items.length === 1" aria-label="Remove item" @click="createForm.items.splice(idx, 1)">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showCreateModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="createRfq" :disabled="processing || !createForm.title.trim() || createForm.items.length === 0 || createForm.items.some(i => !i.name.trim())">Create Draft RFQ</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Record Quote Modal -->
        <div v-if="showQuoteModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showQuoteModal" class="modal d-block" tabindex="-1" @click.self="showQuoteModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Record Vendor Quote</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showQuoteModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-secondary">Vendor</label>
                                <select v-model="quoteForm.vendor_id" class="form-select form-select-sm">
                                    <option value="" disabled>Select vendor...</option>
                                    <option v-for="v in eligibleVendors" :key="vendorId(v)" :value="vendorId(v)">{{ v.name }}</option>
                                </select>
                            </div>
                            <div class="col-md-3"><label class="form-label small fw-bold text-secondary">Lead Time (days)</label><input v-model.number="quoteForm.lead_time_days" type="number" min="1" class="form-control form-control-sm"></div>
                            <div class="col-md-3"><label class="form-label small fw-bold text-secondary">Terms</label><input v-model="quoteForm.payment_terms" class="form-control form-control-sm"></div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="bg-light"><tr><th>Item</th><th style="width:90px;">Qty</th><th style="width:140px;">Quoted Unit Price</th></tr></thead>
                                <tbody>
                                    <tr v-for="(item, idx) in quoteForm.items" :key="idx">
                                        <td class="small fw-bold">{{ item.name }}</td>
                                        <td><input v-model.number="item.qty" type="number" min="1" class="form-control form-control-sm"></td>
                                        <td><input v-model.number="item.unit_price" type="number" min="0" step="0.01" class="form-control form-control-sm"></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showQuoteModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="submitQuote" :disabled="processing || !quoteForm.vendor_id">Save Quote</button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
