<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { formatMoney, formatShortId, getMatchStatusBadge } from '../../utils/formatting';

interface MatchLine {
    po_line_id?: string;
    name: string;
    po_qty: number;
    grn_accepted_qty: number;
    invoice_qty: number;
    po_unit_price: number;
    invoice_unit_price: number;
    qty_variance: number;
    price_variance: number;
    price_variance_pct: number;
    status: string;
    issues: string[];
}

interface MatchReport {
    po_total: number;
    invoice_total: number;
    total_variance: number;
    total_variance_pct: number;
    lines: MatchLine[];
    header_issues: string[];
    duplicate_flags: { type: string; message: string }[];
}

interface InvoiceRecord {
    id: string;
    invoice_number: string;
    vendor_name?: string;
    requisition_id: string;
    currency: string;
    issue_date?: string;
    due_date?: string;
    total_amount: number;
    match_status: string;
    match_report?: MatchReport;
    is_payable: boolean;
    override_by_name?: string;
    override_reason?: string;
    status: string;
}

interface RequisitionOption {
    id: string;
    _id?: string;
    status?: string;
    has_tax?: boolean;
    department: string;
    vendor_account_name?: string;
    vendor_bank_code?: string;
    vendor_account_number?: string;
    total_price: number;
    currency: string;
    items?: { name: string; qty: number; price: number }[];
}

interface AiMatchExplanation {
    invoice_id: string;
    match_status: string;
    recommended_action: string;
    explanations: string[];
}

const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const canOverride = computed(() => ['admin', 'finance'].includes(authStore.userRole));

const invoices = ref<InvoiceRecord[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const matchFilter = ref('');
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });

const selectedInvoice = ref<InvoiceRecord | null>(null);
const aiExplanation = ref<AiMatchExplanation | null>(null);
const aiExplainLoading = ref(false);
const overrideReason = ref('');
const processing = ref(false);

const showCreateModal = ref(false);
const requisitions = ref<RequisitionOption[]>([]);
const selectedReqHasTax = ref(false);
const invoiceFile = ref<File | null>(null);
const defaultCreateForm = () => ({
    requisition_id: '',
    invoice_number: '',
    issue_date: new Date().toISOString().slice(0, 10),
    due_date: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10),
    total_amount: 0,
    vendor_bank_code: '',
    vendor_account_number: '',
    vendor_account_name: '',
    items: [] as { po_line_id: string; name: string; qty: number; unit_price: number }[],
});
const createForm = ref(defaultCreateForm());

const recalculateInvoiceTotal = () => {
    const subtotal = createForm.value.items.reduce((acc, item) => acc + ((Number(item.qty) || 0) * (Number(item.unit_price) || 0)), 0);
    const total = selectedReqHasTax.value ? subtotal * 1.11 : subtotal;
    createForm.value.total_amount = Math.round(total * 100) / 100;
};

const fetchInvoices = async (page = 1) => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get('/invoices', {
            params: { page, match_status: matchFilter.value || undefined },
        });
        invoices.value = res.data.data || [];
        const meta = res.data.meta || res.data;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? invoices.value.length,
        };
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Failed to load invoices.');
    } finally {
        loading.value = false;
    }
};

const openCreateModal = async () => {
    createForm.value = defaultCreateForm();
    selectedReqHasTax.value = false;
    invoiceFile.value = null;
    showCreateModal.value = true;
    try {
        const res = await api.get('/requisitions', { params: { per_page: 100 } });
        const list: RequisitionOption[] = res.data.data || [];
        requisitions.value = list.filter(r =>
            !r.status || ['PO Created', 'Received', 'Partially Paid', 'Payment Failed'].includes(r.status)
        );
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to load requisitions.'));
    }
};

const onSelectRequisition = () => {
    const req = requisitions.value.find(r => (r.id || r._id) === createForm.value.requisition_id);
    if (!req) return;
    selectedReqHasTax.value = Boolean(req.has_tax);
    createForm.value.total_amount = req.total_price;
    createForm.value.vendor_bank_code = req.vendor_bank_code || '';
    createForm.value.vendor_account_number = req.vendor_account_number || '';
    createForm.value.vendor_account_name = req.vendor_account_name || '';
    createForm.value.items = (req.items || []).map((item, idx) => ({
        po_line_id: `line_${idx}`,
        name: item.name,
        qty: item.qty,
        unit_price: item.price,
    }));
};

const onInvoiceFileChange = (event: Event) => {
    const input = event.target as HTMLInputElement;
    invoiceFile.value = input.files && input.files.length > 0 ? (input.files[0] ?? null) : null;
};

const submitInvoice = async () => {
    if (createForm.value.due_date && createForm.value.issue_date && createForm.value.due_date < createForm.value.issue_date) {
        toast.warning('Due date must be on or after the issue date.');
        return;
    }
    processing.value = true;
    try {
        if (invoiceFile.value) {
            const fd = new FormData();
            fd.append('requisition_id', createForm.value.requisition_id);
            fd.append('invoice_number', createForm.value.invoice_number);
            if (createForm.value.issue_date) fd.append('issue_date', createForm.value.issue_date);
            if (createForm.value.due_date) fd.append('due_date', createForm.value.due_date);
            fd.append('total_amount', String(createForm.value.total_amount));
            if (createForm.value.vendor_bank_code) fd.append('vendor_bank_code', createForm.value.vendor_bank_code);
            if (createForm.value.vendor_account_number) fd.append('vendor_account_number', createForm.value.vendor_account_number);
            if (createForm.value.vendor_account_name) fd.append('vendor_account_name', createForm.value.vendor_account_name);
            createForm.value.items.forEach((item, idx) => {
                fd.append(`items[${idx}][po_line_id]`, item.po_line_id);
                fd.append(`items[${idx}][name]`, item.name);
                fd.append(`items[${idx}][qty]`, String(item.qty));
                fd.append(`items[${idx}][unit_price]`, String(item.unit_price));
            });
            fd.append('invoice', invoiceFile.value);
            await api.post('/invoices', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        } else {
            const payload = {
                ...createForm.value,
                vendor_bank_code: createForm.value.vendor_bank_code || undefined,
                vendor_account_number: createForm.value.vendor_account_number || undefined,
                vendor_account_name: createForm.value.vendor_account_name || undefined,
            };
            await api.post('/invoices', payload);
        }
        toast.success('Invoice recorded and 3-way matched.');
        showCreateModal.value = false;
        createForm.value = defaultCreateForm();
        invoiceFile.value = null;
        await fetchInvoices(1);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to record invoice.'));
    } finally {
        processing.value = false;
    }
};

const rematchInvoice = async (inv: InvoiceRecord) => {
    processing.value = true;
    try {
        const res = await api.post(`/invoices/${inv.id}/rematch`);
        toast.success(`Re-match complete: ${res.data.match_status}`);
        selectedInvoice.value = res.data;
        aiExplanation.value = null;
        await fetchInvoices(pagination.value.current_page);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to re-match invoice.'));
    } finally {
        processing.value = false;
    }
};

const openInvoiceMatch = (inv: InvoiceRecord) => {
    selectedInvoice.value = inv;
    aiExplanation.value = null;
};

const fetchAiExplanation = async (inv: InvoiceRecord) => {
    aiExplainLoading.value = true;
    try {
        const res = await api.get(`/ai/invoices/${inv.id}/explain-match`);
        aiExplanation.value = res.data;
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to generate AI match explanation.'));
    } finally {
        aiExplainLoading.value = false;
    }
};

const submitOverride = async () => {
    if (!selectedInvoice.value) return;
    processing.value = true;
    try {
        const res = await api.post(`/invoices/${selectedInvoice.value.id}/override`, {
            reason: overrideReason.value,
        });
        toast.success('3-way match exception overridden and approved for payment.');
        selectedInvoice.value = res.data;
        overrideReason.value = '';
        await fetchInvoices(pagination.value.current_page);
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Override failed.'));
    } finally {
        processing.value = false;
    }
};

const matchBadge = (status: string) => getMatchStatusBadge(status);

onMounted(() => fetchInvoices(1));
</script>

<script lang="ts">
export default { name: 'InvoiceMatchingView' };
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('invoices.title') }}</h3>
                <p class="text-muted mb-0">{{ t('invoices.subtitle') }}</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <select v-model="matchFilter" @change="fetchInvoices(1)" class="form-select form-select-sm" style="width: 190px; max-width: 100%;">
                    <option value="">All Match Statuses</option>
                    <option value="matched">Matched</option>
                    <option value="matched_with_tolerance">Within Tolerance</option>
                    <option value="exception">Exception</option>
                    <option value="override_approved">Override Approved</option>
                </select>
                <button v-if="canOverride" @click="openCreateModal" class="btn btn-dark btn-sm fw-bold px-3">
                    <i class="fa-solid fa-plus me-1"></i>Record &amp; Match Invoice
                </button>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3">
            <AsyncState
                :loading="loading"
                :error="loadError"
                :empty="invoices.length === 0"
                empty-title="No invoices recorded yet"
                empty-icon="fa-file-invoice-dollar"
                @retry="fetchInvoices(pagination.current_page)"
            >
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light small text-uppercase text-muted">
                            <tr>
                                <th class="ps-4">Invoice #</th>
                                <th>Vendor</th>
                                <th>Due Date</th>
                                <th class="text-end">Total</th>
                                <th>3-Way Match</th>
                                <th>Status</th>
                                <th class="pe-4 text-end">Inspect</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="inv in invoices" :key="inv.id">
                                <td class="ps-4 font-monospace fw-bold">{{ inv.invoice_number }}</td>
                                <td>{{ inv.vendor_name || '—' }}</td>
                                <td class="small text-muted">{{ inv.due_date || '—' }}</td>
                                <td class="text-end fw-bold">{{ formatMoney(inv.total_amount, inv.currency) }}</td>
                                <td><span class="badge text-uppercase" :class="matchBadge(inv.match_status)">{{ inv.match_status.replace(/_/g, ' ') }}</span></td>
                                <td><span class="badge bg-light text-dark border">{{ inv.status }}</span></td>
                                <td class="pe-4 text-end">
                                    <button @click="openInvoiceMatch(inv)" class="btn btn-sm btn-outline-primary fw-bold">
                                        View Match
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <PaginationBar :current-page="pagination.current_page" :last-page="pagination.last_page" :total="pagination.total" @change="fetchInvoices" />
            </AsyncState>
        </div>

        <!-- 3-Way Match Detail Modal -->
        <div v-if="selectedInvoice" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="selectedInvoice" class="modal d-block" tabindex="-1" @click.self="selectedInvoice = null">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">3-Way Match Report — {{ selectedInvoice.invoice_number }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="selectedInvoice = null"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                            <div>
                                <span class="badge fs-6 text-uppercase me-2" :class="matchBadge(selectedInvoice.match_status)">
                                    {{ selectedInvoice.match_status.replace(/_/g, ' ') }}
                                </span>
                                <span class="small text-muted">
                                    PO Total: <strong>{{ formatMoney(selectedInvoice.match_report?.po_total ?? 0, selectedInvoice.currency) }}</strong> vs
                                    Invoice Total: <strong>{{ formatMoney(selectedInvoice.match_report?.invoice_total ?? 0, selectedInvoice.currency) }}</strong>
                                    (Variance: {{ formatMoney(selectedInvoice.match_report?.total_variance ?? 0, selectedInvoice.currency) }} / {{ selectedInvoice.match_report?.total_variance_pct }}%)
                                </span>
                            </div>
                            <div class="d-flex gap-2">
                                <button @click="fetchAiExplanation(selectedInvoice)" class="btn btn-sm btn-outline-primary fw-bold" :disabled="aiExplainLoading">
                                    <span v-if="aiExplainLoading" class="spinner-border spinner-border-sm me-1"></span>
                                    <i v-else class="fa-solid fa-wand-magic-sparkles me-1"></i>AI Explain Match
                                </button>
                                <button @click="rematchInvoice(selectedInvoice)" class="btn btn-sm btn-outline-dark fw-bold" :disabled="processing">
                                    <i class="fa-solid fa-rotate me-1"></i>Re-run Match
                                </button>
                            </div>
                        </div>

                        <div v-if="aiExplanation" class="alert alert-info border-0 shadow-sm mb-3 small">
                            <div class="fw-bold text-dark mb-1">
                                <i class="fa-solid fa-wand-magic-sparkles text-primary me-1"></i>
                                Recommended Action: {{ aiExplanation.recommended_action }}
                            </div>
                            <ul class="mb-0 ps-3">
                                <li v-for="(exp, eIdx) in aiExplanation.explanations" :key="eIdx">{{ exp }}</li>
                            </ul>
                        </div>

                        <div v-if="selectedInvoice.match_report?.duplicate_flags?.length" class="alert alert-danger py-2 small">
                            <strong><i class="fa-solid fa-copy me-1"></i>Duplicate Detection Alert:</strong>
                            <ul class="mb-0 mt-1">
                                <li v-for="(flag, i) in selectedInvoice.match_report.duplicate_flags" :key="i">{{ flag.message }}</li>
                            </ul>
                        </div>

                        <div v-if="selectedInvoice.match_report?.header_issues?.length" class="alert alert-warning py-2 small">
                            <ul class="mb-0">
                                <li v-for="(msg, i) in selectedInvoice.match_report.header_issues" :key="i">{{ msg }}</li>
                            </ul>
                        </div>

                        <div class="table-responsive mb-4">
                            <table class="table table-bordered table-sm align-middle">
                                <thead class="bg-light">
                                    <tr>
                                        <th>Line Item</th>
                                        <th class="text-center">PO Qty</th>
                                        <th class="text-center">GRN Accepted</th>
                                        <th class="text-center">Invoice Qty</th>
                                        <th class="text-end">PO Unit Price</th>
                                        <th class="text-end">Invoice Unit Price</th>
                                        <th>Status &amp; Findings</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(line, idx) in (selectedInvoice.match_report?.lines || [])" :key="idx">
                                        <td class="fw-bold small">{{ line.name }}</td>
                                        <td class="text-center">{{ line.po_qty }}</td>
                                        <td class="text-center fw-bold text-primary">{{ line.grn_accepted_qty }}</td>
                                        <td class="text-center fw-bold">{{ line.invoice_qty }}</td>
                                        <td class="text-end">{{ formatMoney(line.po_unit_price, selectedInvoice.currency) }}</td>
                                        <td class="text-end">{{ formatMoney(line.invoice_unit_price, selectedInvoice.currency) }}</td>
                                        <td class="small">
                                            <span class="badge me-1" :class="line.status === 'matched' ? 'bg-success' : (line.status === 'tolerance' ? 'bg-warning text-dark' : 'bg-danger')">
                                                {{ line.status }}
                                            </span>
                                            <span v-for="(iss, j) in line.issues" :key="j" class="text-muted d-block">{{ iss }}</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div v-if="selectedInvoice.override_reason" class="alert alert-primary py-2 small">
                            <strong>Override Approved by {{ selectedInvoice.override_by_name }}:</strong> {{ selectedInvoice.override_reason }}
                        </div>

                        <div v-if="canOverride && selectedInvoice.match_status === 'exception'" class="card border-danger">
                            <div class="card-body">
                                <h6 class="fw-bold text-danger mb-2">Finance Director Exception Override</h6>
                                <textarea v-model="overrideReason" class="form-control mb-2" rows="2" placeholder="Mandatory justification (min 10 characters) to authorize payment despite 3-way match exception..."></textarea>
                                <div v-if="overrideReason.length > 0 && overrideReason.length < 10" class="form-text text-danger mb-2">Enter at least 10 characters ({{ 10 - overrideReason.length }} more).</div>
                                <button @click="submitOverride" class="btn btn-danger btn-sm fw-bold" :disabled="processing || overrideReason.length < 10">
                                    Approve Override
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Record Invoice Modal -->
        <div v-if="showCreateModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showCreateModal" class="modal d-block" tabindex="-1" @click.self="showCreateModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Record Vendor Invoice &amp; Run 3-Way Match</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showCreateModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-secondary">Requisition / PO</label>
                                <select v-model="createForm.requisition_id" @change="onSelectRequisition" class="form-select form-select-sm">
                                    <option value="" disabled>Select order...</option>
                                    <option v-for="r in requisitions" :key="r.id || r._id" :value="r.id || r._id">
                                        #{{ formatShortId(r.id || r._id) }} — {{ r.vendor_account_name || r.department }} ({{ formatMoney(r.total_price, r.currency) }})
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-secondary">Invoice Number</label>
                                <input v-model="createForm.invoice_number" type="text" class="form-control form-control-sm" placeholder="e.g. INV-2026-0091">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Issue Date</label>
                                <input v-model="createForm.issue_date" type="date" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Due Date</label>
                                <input v-model="createForm.due_date" type="date" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">
                                    Invoice Total <span v-if="selectedReqHasTax" class="badge bg-light text-dark border ms-1">incl. 11% VAT</span>
                                </label>
                                <input v-model.number="createForm.total_amount" type="number" step="0.01" min="0" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Vendor Bank Code (Optional)</label>
                                <input v-model="createForm.vendor_bank_code" type="text" class="form-control form-control-sm" placeholder="e.g. BCA">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Vendor Account #</label>
                                <input v-model="createForm.vendor_account_number" type="text" class="form-control form-control-sm" placeholder="Account number">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold text-secondary">Vendor Account Name</label>
                                <input v-model="createForm.vendor_account_name" type="text" class="form-control form-control-sm" placeholder="Beneficiary name">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-secondary">Invoice Document (PDF/JPG/PNG, Optional)</label>
                                <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm" @change="onInvoiceFileChange">
                            </div>
                        </div>

                        <div v-if="createForm.items.length > 0">
                            <h6 class="small text-uppercase fw-bold text-muted mb-2">Invoice Lines (Matched to PO Lines)</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered mb-0">
                                    <thead class="bg-light"><tr><th>Line Item</th><th style="width:100px;">Qty</th><th style="width:140px;">Unit Price</th></tr></thead>
                                    <tbody>
                                        <tr v-for="(item, idx) in createForm.items" :key="idx">
                                            <td><input v-model="item.name" class="form-control form-control-sm"></td>
                                            <td><input v-model.number="item.qty" @input="recalculateInvoiceTotal" type="number" min="0" step="1" class="form-control form-control-sm"></td>
                                            <td><input v-model.number="item.unit_price" @input="recalculateInvoiceTotal" type="number" min="0" step="0.01" class="form-control form-control-sm"></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showCreateModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="submitInvoice" :disabled="processing || !createForm.requisition_id || !createForm.invoice_number">
                            Save &amp; Match
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
