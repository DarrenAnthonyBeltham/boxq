<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { useToast } from 'vue-toastification';
import api from '../../services/api';
import VendorLayout from '../../layouts/VendorLayout.vue';

interface Item { name: string; qty: number; price: number; }
interface Order {
    _id: string; id: number; items: Item[]; total_price: number; currency: string; status: string; created_at: string; invoice_attachment?: string;
}
interface VendorPo {
    id: string;
    po_number: string;
    version: number;
    status: string;
    currency: string;
    total_amount: number;
    acknowledged_at?: string;
    created_at: string;
}

interface VendorRfqEntry {
    rfq: {
        id?: string;
        _id?: string;
        rfq_number: string;
        title: string;
        currency: string;
        status: string;
        submission_deadline?: string;
        items: { line_id?: string; name: string; qty: number }[];
    };
    quote: {
        status: string;
        total_amount?: number;
    };
}

const toast = useToast();
const orders = ref<Order[]>([]);
const vendorPos = ref<VendorPo[]>([]);
const vendorRfqs = ref<VendorRfqEntry[]>([]);
const loading = ref(true);
const searchQuery = ref('');

const biddingRfq = ref<VendorRfqEntry['rfq'] | null>(null);
const bidLeadDays = ref(7);
const bidTerms = ref('Net 30');
const bidItems = ref<{ rfq_line_id: string; name: string; qty: number; unit_price: number }[]>([]);
const isSubmittingBid = ref(false);

const signingPo = ref<VendorPo | null>(null);
const signerName = ref('');
const signerTitle = ref('');
const isSigning = ref(false);
const signatureCanvas = ref<HTMLCanvasElement | null>(null);
let isDrawing = false;

const pagination = ref({ current_page: 1, last_page: 1, total: 0 });
let searchTimeout: ReturnType<typeof setTimeout> | null = null;

const selectedOrder = ref<Order | null>(null);
const invoiceFile = ref<File | null>(null);
const invoiceAmountInput = ref<number | null>(null);
const bankCodeInput = ref('');
const accountNumberInput = ref('');
const accountNameInput = ref('');
const isUploadingInvoice = ref(false);

const indonesianBanks = [
    { code: 'BCA', name: 'Bank Central Asia (BCA)' }, { code: 'MANDIRI', name: 'Bank Mandiri' },
    { code: 'BNI', name: 'Bank Negara Indonesia (BNI)' }, { code: 'BRI', name: 'Bank Rakyat Indonesia (BRI)' }
];

const fetchOrders = async (page = 1) => {
    loading.value = true;
    try {
        const response = await api.get('/vendor-portal/orders', { params: { page, search: searchQuery.value } });
        orders.value = response.data.data;
        const meta = response.data.meta || response.data;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? orders.value.length
        };
    } catch (error) {
        toast.error("Failed to load orders.");
    } finally {
        loading.value = false;
    }
};

const fetchVendorPos = async () => {
    try {
        const res = await api.get('/vendor-portal/purchase-orders');
        vendorPos.value = res.data.data || [];
    } catch {
        // Non-fatal
    }
};

const hasSignatureStroke = ref(false);

const openSignModal = (po: VendorPo) => {
    signingPo.value = po;
    signerName.value = '';
    signerTitle.value = '';
    hasSignatureStroke.value = false;
};

const getCanvasCoords = (e: PointerEvent) => {
    const canvas = signatureCanvas.value!;
    const rect = canvas.getBoundingClientRect();
    const scaleX = rect.width > 0 ? canvas.width / rect.width : 1;
    const scaleY = rect.height > 0 ? canvas.height / rect.height : 1;
    return {
        x: (e.clientX - rect.left) * scaleX,
        y: (e.clientY - rect.top) * scaleY,
    };
};

const startDraw = (e: PointerEvent) => {
    if (!signatureCanvas.value) return;
    signatureCanvas.value.setPointerCapture?.(e.pointerId);
    isDrawing = true;
    const ctx = signatureCanvas.value.getContext('2d');
    if (!ctx) return;
    const { x, y } = getCanvasCoords(e);
    ctx.beginPath();
    ctx.moveTo(x, y);
};

const draw = (e: PointerEvent) => {
    if (!isDrawing || !signatureCanvas.value) return;
    const ctx = signatureCanvas.value.getContext('2d');
    if (!ctx) return;
    const { x, y } = getCanvasCoords(e);
    ctx.lineWidth = 2.2;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#1e293b';
    ctx.lineTo(x, y);
    ctx.stroke();
    hasSignatureStroke.value = true;
};

const endDraw = () => {
    isDrawing = false;
};

const clearSignature = () => {
    if (!signatureCanvas.value) return;
    const ctx = signatureCanvas.value.getContext('2d');
    ctx?.clearRect(0, 0, signatureCanvas.value.width, signatureCanvas.value.height);
    hasSignatureStroke.value = false;
};

const submitAcknowledgement = async () => {
    if (!signingPo.value || !signerName.value.trim()) return;
    if (!hasSignatureStroke.value) {
        toast.warning('Please draw your signature in the signature pad before submitting.');
        return;
    }
    isSigning.value = true;
    try {
        const signatureData = signatureCanvas.value ? signatureCanvas.value.toDataURL('image/png') : undefined;
        await api.post(`/vendor-portal/purchase-orders/${signingPo.value.id}/acknowledge`, {
            signer_name: signerName.value.trim(),
            signer_title: signerTitle.value.trim() || undefined,
            signature_data: signatureData,
        });
        toast.success(`PO ${signingPo.value.po_number} electronically signed and acknowledged.`);
        signingPo.value = null;
        hasSignatureStroke.value = false;
        await fetchVendorPos();
    } catch {
        toast.error('Failed to acknowledge purchase order.');
    } finally {
        isSigning.value = false;
    }
};

const fetchVendorRfqs = async () => {
    try {
        const res = await api.get('/vendor-portal/rfqs');
        vendorRfqs.value = res.data || [];
    } catch {
        // Non-fatal
    }
};

const openBidModal = (rfq: VendorRfqEntry['rfq']) => {
    biddingRfq.value = rfq;
    bidLeadDays.value = 7;
    bidTerms.value = 'Net 30';
    bidItems.value = (rfq.items || []).map((i, idx) => ({
        rfq_line_id: i.line_id || `line_${idx}`,
        name: i.name,
        qty: i.qty,
        unit_price: 0,
    }));
};

const submitVendorBid = async () => {
    if (!biddingRfq.value) return;
    const id = biddingRfq.value.id || biddingRfq.value._id;
    if (!id) return;
    isSubmittingBid.value = true;
    try {
        await api.post(`/vendor-portal/rfqs/${id}/quote`, {
            lead_time_days: bidLeadDays.value,
            payment_terms: bidTerms.value,
            items: bidItems.value,
        });
        toast.success(`Quote submitted for ${biddingRfq.value.rfq_number}.`);
        biddingRfq.value = null;
        await fetchVendorRfqs();
    } catch {
        toast.error('Failed to submit quote.');
    } finally {
        isSubmittingBid.value = false;
    }
};

onMounted(() => {
    fetchOrders();
    fetchVendorPos();
    fetchVendorRfqs();
});

watch(searchQuery, () => {
    if (searchTimeout) clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => fetchOrders(1), 500);
});

const handleInvoiceSelect = (event: Event) => {
    const target = event.target as HTMLInputElement;
    invoiceFile.value = target.files?.[0] || null;
};

const openUploadModal = (order: Order) => {
    selectedOrder.value = order;
    invoiceFile.value = null; invoiceAmountInput.value = null; bankCodeInput.value = ''; accountNumberInput.value = ''; accountNameInput.value = '';
};

const submitInvoice = async () => {
    if (!selectedOrder.value || !invoiceFile.value || !invoiceAmountInput.value || !bankCodeInput.value || !accountNumberInput.value) return;
    
    isUploadingInvoice.value = true;
    try {
        const formData = new FormData();
        formData.append('invoice', invoiceFile.value);
        formData.append('invoice_amount', String(invoiceAmountInput.value));
        formData.append('vendor_bank_code', bankCodeInput.value);
        formData.append('vendor_account_number', accountNumberInput.value);
        formData.append('vendor_account_name', accountNameInput.value);
        
        await api.post(`/vendor-portal/orders/${selectedOrder.value._id || selectedOrder.value.id}/invoice`, formData, { headers: { 'Content-Type': 'multipart/form-data' } });
        toast.success("Invoice successfully submitted for processing!");
        selectedOrder.value = null;
        fetchOrders(pagination.value.current_page);
    } catch (error) {
        toast.error("Failed to upload invoice.");
    } finally {
        isUploadingInvoice.value = false;
    }
};

const formatId = (id: string | number) => 'PO-' + String(id).slice(-6).toUpperCase();
const formatDate = (dateString: string) => new Date(dateString).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });

const getStatusBadge = (status: string) => {
    const map: Record<string, string> = {
        'PO Created': 'bg-info text-dark',
        'Received': 'bg-primary text-white',
        'Processing Payment': 'bg-warning text-dark',
        'Partially Paid': 'bg-info text-dark',
        'Payment Failed': 'bg-danger text-white',
        'Paid': 'bg-success text-white',
        'Reconciled': 'bg-dark text-white',
    };
    return map[status] || 'bg-secondary text-white';
};
</script>

<script lang="ts"> export default { name: 'VendorDashboard' } </script>

<template>
    <VendorLayout>
        <div class="mb-4 text-center text-md-start fade-in">
            <h2 class="fw-bold text-dark mb-1">Purchase Orders</h2>
            <p class="text-muted">Acknowledge POs via e-signature and submit invoices securely.</p>
        </div>

        <div v-if="vendorRfqs.some(r => ['open', 'evaluating'].includes(r.rfq.status) && r.quote.status === 'invited')" class="card border-0 shadow-sm rounded-4 mb-4 border-start border-warning border-4">
            <div class="card-body p-3">
                <h6 class="fw-bold text-dark mb-2"><i class="fa-solid fa-gavel text-warning me-2"></i>Open Quote Invitations (RFQs)</h6>
                <div class="d-flex flex-column gap-2">
                    <div v-for="entry in vendorRfqs.filter(r => ['open', 'evaluating'].includes(r.rfq.status) && r.quote.status === 'invited')" :key="entry.rfq.rfq_number" class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light p-2 px-3 rounded">
                        <div class="small">
                            <strong class="font-monospace">{{ entry.rfq.rfq_number }}</strong> — {{ entry.rfq.title }}
                            <span class="text-muted ms-2">Due {{ entry.rfq.submission_deadline || 'ASAP' }}</span>
                        </div>
                        <button @click="openBidModal(entry.rfq)" class="btn btn-sm btn-warning text-dark fw-bold rounded-pill px-3">
                            Submit Quote
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="vendorPos.some(p => ['Generated', 'Sent'].includes(p.status))" class="card border-0 shadow-sm rounded-4 mb-4 border-start border-primary border-4">
            <div class="card-body p-3">
                <h6 class="fw-bold text-primary mb-2"><i class="fa-solid fa-file-signature me-2"></i>POs Awaiting Your E-Signature Acceptance</h6>
                <div class="d-flex flex-column gap-2">
                    <div v-for="po in vendorPos.filter(p => ['Generated', 'Sent'].includes(p.status))" :key="po.id" class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light p-2 px-3 rounded">
                        <div class="small">
                            <strong class="font-monospace">{{ po.po_number }} (v{{ po.version }})</strong>
                            <span class="text-muted ms-2">{{ po.currency === 'USD' ? '$' : 'Rp' }}{{ Number(po.total_amount).toLocaleString() }}</span>
                        </div>
                        <button @click="openSignModal(po)" class="btn btn-sm btn-primary fw-bold rounded-pill px-3">
                            <i class="fa-solid fa-signature me-1"></i>Review &amp; E-Sign
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 overflow-hidden fade-in">
            <div class="card-header bg-white border-bottom p-3">
                <div class="input-group">
                    <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                    <input v-model="searchQuery" type="text" class="form-control border-start-0 bg-light" placeholder="Search PO Number...">
                </div>
            </div>

            <div class="table-responsive d-none d-lg-block">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light text-muted small fw-bold text-uppercase">
                        <tr>
                            <th class="py-3 px-4 border-0">PO Number</th>
                            <th class="py-3 border-0">Items</th>
                            <th class="py-3 border-0">Total Value</th>
                            <th class="py-3 border-0">Status</th>
                            <th class="py-3 border-0">Date</th>
                            <th class="py-3 px-4 border-0 text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody v-if="loading">
                        <tr><td colspan="6" class="text-center py-5"><div class="spinner-border text-primary" role="status"></div></td></tr>
                    </tbody>
                    <tbody v-else-if="orders.length === 0">
                        <tr><td colspan="6" class="text-center py-5 text-muted">No purchase orders found for your account.</td></tr>
                    </tbody>
                    <tbody v-else>
                        <tr v-for="order in orders" :key="order._id || order.id" class="border-bottom hover-row transition-all">
                            <td class="px-4 py-3 fw-bold text-dark">{{ formatId(order._id || order.id) }}</td>
                            <td class="py-3 text-muted">{{ order.items?.[0]?.name || 'Unknown' }} <span v-if="order.items?.length > 1" class="small text-secondary">(+{{ order.items.length - 1 }})</span></td>
                            <td class="py-3 fw-bold">{{ order.currency === 'USD' ? '$' : 'Rp' }}{{ Number(order.total_price).toLocaleString() }}</td>
                            <td class="py-3"><span class="badge rounded-pill px-3 py-2 fw-medium" :class="getStatusBadge(order.status)">{{ order.status }}</span></td>
                            <td class="py-3 text-muted small">{{ formatDate(order.created_at) }}</td>
                            <td class="px-4 py-3 text-end">
                                <button v-if="!order.invoice_attachment && ['PO Created', 'Received'].includes(order.status)" @click="openUploadModal(order)" class="btn btn-primary btn-sm px-3 fw-bold shadow-sm rounded-pill"><i class="fa-solid fa-cloud-arrow-up me-2"></i>Submit Invoice</button>
                                <span v-else-if="order.invoice_attachment" class="badge bg-light text-success border border-success px-3 py-2 rounded-pill"><i class="fa-solid fa-check-circle me-1"></i> Invoice Processed</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="d-block d-lg-none p-3 bg-light">
                <div v-if="loading" class="text-center py-4"><div class="spinner-border text-primary" role="status"></div></div>
                <div v-else-if="orders.length === 0" class="text-center py-4 text-muted">No orders found.</div>
                <div v-else class="d-flex flex-column gap-3">
                    <div v-for="order in orders" :key="order._id || order.id" class="card border-0 shadow-sm rounded-4 overflow-hidden smooth-card">
                        <div class="card-body p-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold text-dark fs-5">{{ formatId(order._id || order.id) }}</span>
                                <span class="badge rounded-pill" :class="getStatusBadge(order.status)">{{ order.status }}</span>
                            </div>
                            <p class="text-muted mb-2 small text-truncate"><i class="fa-solid fa-box me-2"></i>{{ order.items?.[0]?.name || 'Unknown' }}</p>
                            <div class="d-flex justify-content-between align-items-center border-top pt-2 mt-2">
                                <span class="fw-bold fs-5 text-primary">{{ order.currency === 'USD' ? '$' : 'Rp' }}{{ Number(order.total_price).toLocaleString() }}</span>
                                <span class="text-muted small">{{ formatDate(order.created_at) }}</span>
                            </div>
                        </div>
                        <div class="card-footer bg-white border-top-0 p-3 pt-0">
                            <button v-if="!order.invoice_attachment && ['PO Created', 'Received'].includes(order.status)" @click="openUploadModal(order)" class="btn btn-primary w-100 fw-bold shadow-sm rounded-pill py-2"><i class="fa-solid fa-cloud-arrow-up me-2"></i>Upload Invoice</button>
                            <div v-else-if="order.invoice_attachment" class="text-center text-success small fw-bold bg-success bg-opacity-10 py-2 rounded-pill"><i class="fa-solid fa-check-circle me-2"></i>Invoice Submitted</div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div v-if="!loading && pagination.last_page > 1" class="card-footer bg-white border-top p-3 d-flex justify-content-between align-items-center">
                <span class="text-muted small">Page <strong>{{ pagination.current_page }}</strong> of {{ pagination.last_page }}</span>
                <div class="btn-group shadow-sm">
                    <button @click="fetchOrders(pagination.current_page - 1)" class="btn btn-light border btn-sm" :disabled="pagination.current_page === 1"><i class="fa-solid fa-chevron-left"></i></button>
                    <button @click="fetchOrders(pagination.current_page + 1)" class="btn btn-light border btn-sm" :disabled="pagination.current_page === pagination.last_page"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>
        </div>

        <div v-if="selectedOrder" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="selectedOrder" class="modal fade show d-block" tabindex="-1" @click.self="selectedOrder = null">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden modal-zoom">
                    <div class="modal-header bg-primary text-white border-0 py-3">
                        <h5 class="modal-title fw-bold"><i class="fa-solid fa-file-invoice me-2"></i>Submit Invoice</h5>
                        <button type="button" class="btn-close btn-close-white shadow-none" @click="selectedOrder = null"></button>
                    </div>
                    <div class="modal-body p-4 bg-light">
                        <div class="alert alert-info border-0 shadow-sm mb-4 bg-info bg-opacity-10 d-flex align-items-center">
                            <i class="fa-solid fa-circle-info fs-4 text-info me-3"></i>
                            <div class="small text-dark">Uploading invoice for PO <strong>{{ formatId(selectedOrder._id || selectedOrder.id) }}</strong>. Expected value: <strong>{{ selectedOrder.currency === 'USD' ? '$' : 'Rp' }}{{ Number(selectedOrder.total_price).toLocaleString() }}</strong>.</div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Actual Invoice Amount</label>
                            <input type="number" v-model.number="invoiceAmountInput" min="0.01" class="form-control form-control-lg shadow-sm border-0" placeholder="0.00" step="0.01">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Bank / Routing Code</label>
                            <select v-model="bankCodeInput" class="form-select form-select-lg shadow-sm border-0">
                                <option value="" disabled>Select receiving bank...</option>
                                <option v-for="bank in indonesianBanks" :key="bank.code" :value="bank.code">{{ bank.name }}</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Account Number</label>
                            <input type="text" v-model="accountNumberInput" class="form-control form-control-lg shadow-sm border-0" placeholder="e.g. 1234567890">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Beneficiary Name</label>
                            <input type="text" v-model="accountNameInput" class="form-control form-control-lg shadow-sm border-0" placeholder="Your Company Name">
                        </div>
                        <div class="mb-4">
                            <label class="form-label small fw-bold text-secondary">Attach PDF/Image</label>
                            <input type="file" @change="handleInvoiceSelect" class="form-control form-control-lg shadow-sm border-0 bg-white" accept=".pdf,.jpg,.png">
                        </div>
                    </div>
                    <div class="modal-footer border-0 p-3 bg-white">
                        <button type="button" class="btn btn-light rounded-pill px-4" @click="selectedOrder = null" :disabled="isUploadingInvoice">Cancel</button>
                        <button type="button" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm" @click="submitInvoice" :disabled="!invoiceFile || !invoiceAmountInput || !bankCodeInput || !accountNumberInput || !accountNameInput || isUploadingInvoice">
                            <span v-if="isUploadingInvoice" class="spinner-border spinner-border-sm me-2"></span>
                            <span v-else><i class="fa-solid fa-paper-plane me-2"></i>Submit Document</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <!-- Vendor RFQ Bid Modal -->
        <div v-if="biddingRfq" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="biddingRfq" class="modal fade show d-block" tabindex="-1" @click.self="biddingRfq = null">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Submit Quote — {{ biddingRfq.rfq_number }}</h5>
                        <button type="button" class="btn-close btn-close-white" aria-label="Close" @click="biddingRfq = null"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-2 mb-3">
                            <div class="col-12 col-sm-6"><label class="form-label small fw-bold text-secondary">Lead Time (days)</label><input v-model.number="bidLeadDays" type="number" min="1" class="form-control form-control-sm"></div>
                            <div class="col-12 col-sm-6"><label class="form-label small fw-bold text-secondary">Payment Terms</label><input v-model="bidTerms" class="form-control form-control-sm"></div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="bg-light"><tr><th>Item</th><th style="width:90px;">Qty</th><th style="width:150px;">Unit Price ({{ biddingRfq.currency }})</th></tr></thead>
                                <tbody>
                                    <tr v-for="(item, idx) in bidItems" :key="idx">
                                        <td class="small fw-bold">{{ item.name }}</td>
                                        <td><input v-model.number="item.qty" type="number" min="1" class="form-control form-control-sm"></td>
                                        <td><input v-model.number="item.unit_price" type="number" min="0.01" step="0.01" class="form-control form-control-sm"></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div v-if="bidItems.some(i => i.unit_price <= 0)" class="small text-muted mt-2">Enter a unit price greater than 0 for every line item to submit.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="biddingRfq = null">Cancel</button>
                        <button type="button" class="btn btn-primary fw-bold px-4" @click="submitVendorBid" :disabled="isSubmittingBid || bidItems.some(i => i.unit_price <= 0)">
                            Submit Quote
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Vendor PO E-Signature Modal -->
        <div v-if="signingPo" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="signingPo" class="modal fade show d-block" tabindex="-1" @click.self="signingPo = null">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold"><i class="fa-solid fa-file-signature me-2"></i>Accept &amp; E-Sign {{ signingPo.po_number }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="signingPo = null"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Authorized Signer Name</label>
                            <input v-model="signerName" type="text" class="form-control" placeholder="Full legal name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Title / Role</label>
                            <input v-model="signerTitle" type="text" class="form-control" placeholder="e.g. Sales Director">
                        </div>
                        <div class="mb-2">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-bold text-secondary mb-0">Draw Signature</label>
                                <button type="button" @click="clearSignature" class="btn btn-sm btn-link p-0">Clear</button>
                            </div>
                            <canvas
                                ref="signatureCanvas"
                                width="420"
                                height="120"
                                class="border rounded bg-white w-100"
                                style="cursor: crosshair; touch-action: none;"
                                @pointerdown.prevent="startDraw"
                                @pointermove.prevent="draw"
                                @pointerup="endDraw"
                                @pointercancel="endDraw"
                            ></canvas>
                            <div v-if="!hasSignatureStroke" class="text-muted mt-1" style="font-size: 0.72rem;">Draw your signature above with mouse, stylus, or finger.</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="signingPo = null">Cancel</button>
                        <button type="button" class="btn btn-primary fw-bold px-4" @click="submitAcknowledgement" :disabled="isSigning || signerName.trim().length < 2 || !hasSignatureStroke">
                            <span v-if="isSigning" class="spinner-border spinner-border-sm me-2"></span>
                            Sign &amp; Acknowledge PO
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </VendorLayout>
</template>

<style scoped>
.fade-in {
    animation: fadeIn 0.4s ease-in-out;
}
@keyframes fadeIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: translateY(0); }
}
.smooth-card {
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.smooth-card:active {
    transform: scale(0.98);
}
.hover-row:hover {
    background-color: #f8f9fa !important;
}
.modal-zoom {
    animation: zoomIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275);
}
@keyframes zoomIn {
    from { opacity: 0; transform: scale(0.95); }
    to { opacity: 1; transform: scale(1); }
}
.form-control:focus, .form-select:focus {
    box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.15) !important;
}
</style>