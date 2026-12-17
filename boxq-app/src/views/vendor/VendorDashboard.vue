<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import VendorLayout from '../../layouts/VendorLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import { useI18n } from '../../i18n';
import {
    downloadBlob,
    formatMoney,
    formatShortId,
    getFulfillmentStatusBadge,
    getFulfillmentStatusIcon,
    getPoStatusBadge,
    getRequisitionStatusBadge,
} from '../../utils/formatting';

interface Item { name: string; qty: number; price: number; }
interface Order {
    _id: string;
    id: string | number;
    po_number?: string;
    items: Item[];
    total_price: number;
    currency: string;
    status: string;
    fulfillment_status?: string;
    shipping_carrier?: string;
    tracking_number?: string;
    expected_delivery_date?: string;
    payment_failure_reason?: string;
    created_at: string;
    invoice_attachment?: string;
}
interface VendorPo {
    id: string;
    po_number: string;
    version: number;
    status: string;
    fulfillment_status?: string;
    shipping_carrier?: string;
    tracking_number?: string;
    expected_delivery_date?: string;
    fulfillment_notes?: string;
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
const { t, translateStatus, translateFulfillment } = useI18n();

const orders = ref<Order[]>([]);
const vendorPos = ref<VendorPo[]>([]);
const vendorRfqs = ref<VendorRfqEntry[]>([]);
const loading = ref(true);
const posLoading = ref(true);
const ordersError = ref<string | null>(null);
const posError = ref<string | null>(null);
const searchQuery = ref('');
const fulfillmentFilter = ref('');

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

// Fulfillment update modal
const fulfillingPo = ref<VendorPo | null>(null);
const fulfillmentForm = ref({
    fulfillment_status: 'Shipped' as 'Preparing' | 'Shipped',
    shipping_carrier: '',
    tracking_number: '',
    expected_delivery_date: '',
    fulfillment_notes: '',
});
const isUpdatingFulfillment = ref(false);
const downloadingPoId = ref<string | null>(null);

const pagination = ref({ current_page: 1, last_page: 1, total: 0 });
const posPagination = ref({ current_page: 1, last_page: 1, total: 0 });
let searchTimeout: ReturnType<typeof setTimeout> | null = null;

const selectedOrder = ref<Order | null>(null);
const invoiceFile = ref<File | null>(null);
const invoiceAmountInput = ref<number | null>(null);
const bankCodeInput = ref('');
const accountNumberInput = ref('');
const accountNameInput = ref('');
const isUploadingInvoice = ref(false);

const indonesianBanks = [
    { code: 'BCA', name: 'Bank Central Asia (BCA)' },
    { code: 'MANDIRI', name: 'Bank Mandiri' },
    { code: 'BNI', name: 'Bank Negara Indonesia (BNI)' },
    { code: 'BRI', name: 'Bank Rakyat Indonesia (BRI)' },
    { code: 'PERMATA', name: 'Bank Permata' },
    { code: 'CIMB', name: 'CIMB Niaga' },
];

const fetchOrders = async (page = 1) => {
    loading.value = true;
    ordersError.value = null;
    try {
        const response = await api.get('/vendor-portal/orders', {
            params: {
                page,
                search: searchQuery.value || undefined,
                fulfillment_status: fulfillmentFilter.value || undefined,
            },
        });
        orders.value = response.data.data || [];
        const meta = response.data.meta || response.data;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? orders.value.length,
        };
    } catch (error) {
        ordersError.value = extractApiError(error, t('vendor.ordersLoadError'));
        toast.error(ordersError.value);
    } finally {
        loading.value = false;
    }
};

const fetchVendorPos = async (page = 1) => {
    posLoading.value = true;
    posError.value = null;
    try {
        const res = await api.get('/vendor-portal/purchase-orders', {
            params: {
                page,
                search: searchQuery.value || undefined,
                fulfillment_status: fulfillmentFilter.value || undefined,
            },
        });
        vendorPos.value = res.data.data || [];
        const meta = res.data.meta || res.data;
        posPagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? vendorPos.value.length,
        };
    } catch (error) {
        posError.value = extractApiError(error, t('po.loadError'));
    } finally {
        posLoading.value = false;
    }
};

const downloadPoPdf = async (po: VendorPo) => {
    downloadingPoId.value = po.id;
    try {
        const res = await api.get(`/vendor-portal/purchase-orders/${po.id}/pdf`, { responseType: 'blob' });
        downloadBlob(new Blob([res.data], { type: 'application/pdf' }), `${po.po_number}.pdf`);
        toast.success(`${po.po_number}.pdf`);
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to download PO PDF.'));
    } finally {
        downloadingPoId.value = null;
    }
};

const openFulfillmentModal = (po: VendorPo) => {
    fulfillingPo.value = po;
    fulfillmentForm.value = {
        fulfillment_status: po.fulfillment_status === 'Preparing' ? 'Shipped' : 'Preparing',
        shipping_carrier: po.shipping_carrier || '',
        tracking_number: po.tracking_number || '',
        expected_delivery_date: po.expected_delivery_date || '',
        fulfillment_notes: po.fulfillment_notes || '',
    };
};

const submitFulfillment = async () => {
    if (!fulfillingPo.value) return;
    if (
        fulfillmentForm.value.fulfillment_status === 'Shipped' &&
        (!fulfillmentForm.value.shipping_carrier.trim() || !fulfillmentForm.value.tracking_number.trim())
    ) {
        toast.warning('Carrier and tracking number are required when marking as Shipped.');
        return;
    }
    isUpdatingFulfillment.value = true;
    try {
        await api.post(`/vendor-portal/purchase-orders/${fulfillingPo.value.id}/fulfillment`, {
            fulfillment_status: fulfillmentForm.value.fulfillment_status,
            shipping_carrier: fulfillmentForm.value.shipping_carrier.trim() || undefined,
            tracking_number: fulfillmentForm.value.tracking_number.trim() || undefined,
            expected_delivery_date: fulfillmentForm.value.expected_delivery_date || undefined,
            fulfillment_notes: fulfillmentForm.value.fulfillment_notes.trim() || undefined,
        });
        toast.success(`Fulfillment updated to ${fulfillmentForm.value.fulfillment_status}.`);
        fulfillingPo.value = null;
        await Promise.all([fetchVendorPos(), fetchOrders(pagination.value.current_page)]);
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to update fulfillment status.'));
    } finally {
        isUpdatingFulfillment.value = false;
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
        await Promise.all([fetchVendorPos(), fetchOrders(pagination.value.current_page)]);
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to acknowledge purchase order.'));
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
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to submit quote.'));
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
    searchTimeout = setTimeout(() => {
        fetchOrders(1);
        fetchVendorPos(1);
    }, 400);
});

watch(fulfillmentFilter, () => {
    fetchOrders(1);
    fetchVendorPos(1);
});

const handleInvoiceSelect = (event: Event) => {
    const target = event.target as HTMLInputElement;
    invoiceFile.value = target.files?.[0] || null;
};

const canSubmitOrderInvoice = (order: Order) => {
    if (order.status === 'Payment Failed') return true;
    return !order.invoice_attachment && ['PO Created', 'Received'].includes(order.status);
};

const openUploadModal = (order: Order) => {
    selectedOrder.value = order;
    invoiceFile.value = null;
    invoiceAmountInput.value = order.total_price || null;
    bankCodeInput.value = '';
    accountNumberInput.value = '';
    accountNameInput.value = '';
};

const submitInvoice = async () => {
    if (!selectedOrder.value || !invoiceFile.value || !invoiceAmountInput.value || !bankCodeInput.value || !accountNumberInput.value || !accountNameInput.value) return;

    isUploadingInvoice.value = true;
    try {
        const formData = new FormData();
        formData.append('invoice', invoiceFile.value);
        formData.append('invoice_amount', String(invoiceAmountInput.value));
        formData.append('vendor_bank_code', bankCodeInput.value);
        formData.append('vendor_account_number', accountNumberInput.value);
        formData.append('vendor_account_name', accountNameInput.value);

        await api.post(`/vendor-portal/orders/${selectedOrder.value._id || selectedOrder.value.id}/invoice`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        toast.success('Invoice successfully submitted for processing!');
        selectedOrder.value = null;
        fetchOrders(pagination.value.current_page);
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to upload invoice.'));
    } finally {
        isUploadingInvoice.value = false;
    }
};

const formatOrderPo = (order: Order) => order.po_number || ('PO-' + formatShortId(order._id || order.id));
const formatDate = (dateString: string) => new Date(dateString).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
</script>

<script lang="ts">
export default { name: 'VendorDashboard' };
</script>

<template>
    <VendorLayout>
        <div class="mb-4 text-center text-md-start fade-in">
            <h2 class="fw-bold text-dark mb-1">{{ t('vendor.title') }}</h2>
            <p class="text-muted">{{ t('vendor.subtitle') }}</p>
        </div>

        <div v-if="vendorRfqs.length > 0" class="card border-0 shadow-sm rounded-4 mb-4 border-start border-warning border-4">
            <div class="card-body p-3">
                <h6 class="fw-bold text-dark mb-2"><i class="fa-solid fa-gavel text-warning me-2"></i>{{ t('vendor.openRfqs') }}</h6>
                <div class="d-flex flex-column gap-2">
                    <div v-for="entry in vendorRfqs" :key="entry.rfq.rfq_number" class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light p-2 px-3 rounded">
                        <div class="small">
                            <strong class="font-monospace">{{ entry.rfq.rfq_number }}</strong> — {{ entry.rfq.title }}
                            <span class="text-muted ms-2">Due {{ entry.rfq.submission_deadline || 'ASAP' }}</span>
                            <span v-if="entry.quote.total_amount" class="ms-2 fw-semibold text-primary">
                                · {{ formatMoney(entry.quote.total_amount, entry.rfq.currency) }}
                            </span>
                        </div>
                        <button
                            v-if="['open', 'evaluating'].includes(entry.rfq.status) && entry.quote.status === 'invited'"
                            @click="openBidModal(entry.rfq)"
                            class="btn btn-sm btn-warning text-dark fw-bold rounded-pill px-3"
                        >
                            {{ t('vendor.submitQuote') }}
                        </button>
                        <span
                            v-else
                            class="badge rounded-pill text-uppercase px-3 py-2"
                            :class="entry.quote.status === 'awarded' ? 'bg-success' : (entry.quote.status === 'submitted' ? 'bg-info text-dark' : 'bg-secondary')"
                        >
                            {{ entry.quote.status }}
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Active Purchase Orders & Fulfillment Panel -->
        <div v-if="posLoading || posError || vendorPos.length > 0" class="card border-0 shadow-sm rounded-4 mb-4 border-start border-primary border-4">
            <div class="card-body p-3">
                <h6 class="fw-bold text-primary mb-3"><i class="fa-solid fa-truck-fast me-2"></i>{{ t('vendor.activePos') }}</h6>
                <AsyncState :loading="posLoading" :error="posError" compact @retry="fetchVendorPos(posPagination.current_page)">
                    <div class="d-flex flex-column gap-2">
                        <div
                            v-for="po in vendorPos"
                            :key="po.id"
                            class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light p-3 rounded-3 border"
                        >
                            <div class="small">
                                <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                                    <strong class="font-monospace">{{ po.po_number }} (v{{ po.version }})</strong>
                                    <span class="badge" :class="getPoStatusBadge(po.status)">{{ translateStatus(po.status) }}</span>
                                    <span class="badge" :class="getFulfillmentStatusBadge(po.fulfillment_status)" data-testid="po-fulfillment-badge">
                                        <i class="fa-solid me-1" :class="getFulfillmentStatusIcon(po.fulfillment_status)"></i>
                                        {{ translateFulfillment(po.fulfillment_status) }}
                                    </span>
                                </div>
                                <div class="text-muted">
                                    {{ formatMoney(po.total_amount, po.currency) }}
                                    <span v-if="po.tracking_number" class="ms-2 font-monospace text-dark">
                                        • {{ po.shipping_carrier }}: {{ po.tracking_number }}
                                    </span>
                                    <span v-if="po.expected_delivery_date" class="ms-2">
                                        • ETA: {{ po.expected_delivery_date }}
                                    </span>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button
                                    @click="downloadPoPdf(po)"
                                    class="btn btn-sm btn-outline-dark rounded-pill px-3"
                                    :disabled="downloadingPoId === po.id"
                                >
                                    <span v-if="downloadingPoId === po.id" class="spinner-border spinner-border-sm me-1"></span>
                                    <i v-else class="fa-solid fa-file-pdf me-1"></i>{{ t('vendor.downloadPo') }}
                                </button>
                                <button
                                    v-if="['Generated', 'Sent'].includes(po.status)"
                                    @click="openSignModal(po)"
                                    class="btn btn-sm btn-primary fw-bold rounded-pill px-3"
                                >
                                    <i class="fa-solid fa-signature me-1"></i>{{ t('vendor.reviewSign') }}
                                </button>
                                <button
                                    v-if="!['Closed', 'Cancelled', 'Received'].includes(po.status)"
                                    data-testid="open-fulfillment-btn"
                                    @click="openFulfillmentModal(po)"
                                    class="btn btn-sm btn-info text-dark fw-bold rounded-pill px-3"
                                >
                                    <i class="fa-solid fa-truck-fast me-1"></i>{{ t('vendor.updateFulfillment') }}
                                </button>
                            </div>
                        </div>
                    </div>
                    <PaginationBar
                        v-if="posPagination.last_page > 1"
                        :current-page="posPagination.current_page"
                        :last-page="posPagination.last_page"
                        :total="posPagination.total"
                        @change="fetchVendorPos"
                    />
                </AsyncState>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 overflow-hidden fade-in">
            <div class="card-header bg-white border-bottom p-3 d-flex flex-column flex-md-row gap-2 justify-content-between">
                <div class="input-group" style="max-width: 380px;">
                    <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                    <input v-model="searchQuery" type="text" class="form-control border-start-0 bg-light" :placeholder="t('vendor.searchPlaceholder')">
                </div>
                <select v-model="fulfillmentFilter" class="form-select bg-light" style="max-width: 220px;" aria-label="Filter by fulfillment status">
                    <option value="">{{ t('po.allFulfillment') }}</option>
                    <option value="Pending">{{ t('fulfillment.Pending') }}</option>
                    <option value="Acknowledged">{{ t('fulfillment.Acknowledged') }}</option>
                    <option value="Preparing">{{ t('fulfillment.Preparing') }}</option>
                    <option value="Shipped">{{ t('fulfillment.Shipped') }}</option>
                    <option value="Partially Delivered">{{ t('fulfillment.Partially Delivered') }}</option>
                    <option value="Delivered">{{ t('fulfillment.Delivered') }}</option>
                </select>
            </div>

            <div class="p-3" v-if="loading || ordersError || orders.length === 0">
                <AsyncState
                    :loading="loading"
                    :error="ordersError"
                    :empty="!loading && !ordersError && orders.length === 0"
                    :empty-title="t('vendor.noOrders')"
                    empty-icon="fa-file-invoice"
                    @retry="fetchOrders(pagination.current_page)"
                />
            </div>

            <template v-else>
                <div class="table-responsive d-none d-lg-block">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light text-muted small fw-bold text-uppercase">
                            <tr>
                                <th class="py-3 px-4 border-0">{{ t('po.poNumber') }}</th>
                                <th class="py-3 border-0">{{ t('req.lineItems') }}</th>
                                <th class="py-3 border-0">{{ t('po.amount') }}</th>
                                <th class="py-3 border-0">{{ t('po.fulfillment') }}</th>
                                <th class="py-3 border-0">{{ t('po.status') }}</th>
                                <th class="py-3 border-0">{{ t('po.dateGenerated') }}</th>
                                <th class="py-3 px-4 border-0 text-end">{{ t('po.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="order in orders" :key="order._id || order.id" class="border-bottom hover-row transition-all">
                                <td class="px-4 py-3 fw-bold font-monospace text-dark">{{ formatOrderPo(order) }}</td>
                                <td class="py-3 text-muted">{{ order.items?.[0]?.name || 'Unknown' }} <span v-if="order.items?.length > 1" class="small text-secondary">(+{{ order.items.length - 1 }})</span></td>
                                <td class="py-3 fw-bold">{{ formatMoney(order.total_price, order.currency) }}</td>
                                <td class="py-3">
                                    <span class="badge px-2 py-1" :class="getFulfillmentStatusBadge(order.fulfillment_status)">
                                        <i class="fa-solid me-1" :class="getFulfillmentStatusIcon(order.fulfillment_status)"></i>
                                        {{ translateFulfillment(order.fulfillment_status) }}
                                    </span>
                                    <div v-if="order.tracking_number" class="small text-muted font-monospace mt-1" style="font-size: 0.72rem;">
                                        {{ order.shipping_carrier }}: {{ order.tracking_number }}
                                    </div>
                                </td>
                                <td class="py-3">
                                    <span class="badge rounded-pill px-3 py-2 fw-medium" :class="getRequisitionStatusBadge(order.status)">{{ translateStatus(order.status) }}</span>
                                    <div v-if="order.status === 'Payment Failed' && order.payment_failure_reason" class="small text-danger mt-1">
                                        {{ order.payment_failure_reason }}
                                    </div>
                                </td>
                                <td class="py-3 text-muted small">{{ formatDate(order.created_at) }}</td>
                                <td class="px-4 py-3 text-end">
                                    <button
                                        v-if="canSubmitOrderInvoice(order)"
                                        @click="openUploadModal(order)"
                                        class="btn btn-sm px-3 fw-bold shadow-sm rounded-pill"
                                        :class="order.status === 'Payment Failed' ? 'btn-danger' : 'btn-primary'"
                                    >
                                        <i class="fa-solid fa-cloud-arrow-up me-2"></i>
                                        {{ order.status === 'Payment Failed' ? t('vendor.fixInvoice') : t('vendor.submitInvoice') }}
                                    </button>
                                    <span v-else-if="order.invoice_attachment" class="badge bg-light text-success border border-success px-3 py-2 rounded-pill">
                                        <i class="fa-solid fa-check-circle me-1"></i> {{ t('vendor.invoiceProcessed') }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="d-block d-lg-none p-3 bg-light">
                    <div class="d-flex flex-column gap-3">
                        <div v-for="order in orders" :key="order._id || order.id" class="card border-0 shadow-sm rounded-4 overflow-hidden smooth-card">
                            <div class="card-body p-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold text-dark font-monospace fs-6">{{ formatOrderPo(order) }}</span>
                                    <span class="badge rounded-pill" :class="getRequisitionStatusBadge(order.status)">{{ translateStatus(order.status) }}</span>
                                </div>
                                <div class="mb-2">
                                    <span class="badge" :class="getFulfillmentStatusBadge(order.fulfillment_status)">
                                        <i class="fa-solid me-1" :class="getFulfillmentStatusIcon(order.fulfillment_status)"></i>
                                        {{ translateFulfillment(order.fulfillment_status) }}
                                    </span>
                                </div>
                                <p class="text-muted mb-2 small text-truncate"><i class="fa-solid fa-box me-2"></i>{{ order.items?.[0]?.name || 'Unknown' }}</p>
                                <div class="d-flex justify-content-between align-items-center border-top pt-2 mt-2">
                                    <span class="fw-bold fs-5 text-primary">{{ formatMoney(order.total_price, order.currency) }}</span>
                                    <span class="text-muted small">{{ formatDate(order.created_at) }}</span>
                                </div>
                            </div>
                            <div class="card-footer bg-white border-top-0 p-3 pt-0">
                                <button
                                    v-if="canSubmitOrderInvoice(order)"
                                    @click="openUploadModal(order)"
                                    class="btn w-100 fw-bold shadow-sm rounded-pill py-2"
                                    :class="order.status === 'Payment Failed' ? 'btn-danger' : 'btn-primary'"
                                >
                                    <i class="fa-solid fa-cloud-arrow-up me-2"></i>
                                    {{ order.status === 'Payment Failed' ? t('vendor.fixInvoice') : t('vendor.submitInvoice') }}
                                </button>
                                <div v-else-if="order.invoice_attachment" class="text-center text-success small fw-bold bg-success bg-opacity-10 py-2 rounded-pill">
                                    <i class="fa-solid fa-check-circle me-2"></i>{{ t('vendor.invoiceSubmitted') }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <PaginationBar
                    :current-page="pagination.current_page"
                    :last-page="pagination.last_page"
                    :total="pagination.total"
                    @change="fetchOrders"
                />
            </template>
        </div>

        <!-- Fulfillment Update Modal -->
        <div v-if="fulfillingPo" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="fulfillingPo" class="modal fade show d-block" tabindex="-1" @click.self="fulfillingPo = null">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">
                            <i class="fa-solid fa-truck-fast me-2"></i>{{ t('fulfillment.updateBtn') }} — {{ fulfillingPo.po_number }}
                        </h5>
                        <button type="button" class="btn-close btn-close-white" @click="fulfillingPo = null"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.status') }}</label>
                            <select v-model="fulfillmentForm.fulfillment_status" class="form-select" data-testid="fulfillment-status-select">
                                <option value="Preparing">{{ t('fulfillment.Preparing') }}</option>
                                <option value="Shipped">{{ t('fulfillment.Shipped') }}</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">
                                {{ t('fulfillment.carrier') }} <span v-if="fulfillmentForm.fulfillment_status === 'Shipped'" class="text-danger">*</span>
                            </label>
                            <input v-model="fulfillmentForm.shipping_carrier" type="text" class="form-control" placeholder="e.g. JNE Cargo, DHL, FedEx" data-testid="fulfillment-carrier-input">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">
                                {{ t('fulfillment.trackingNumber') }} <span v-if="fulfillmentForm.fulfillment_status === 'Shipped'" class="text-danger">*</span>
                            </label>
                            <input v-model="fulfillmentForm.tracking_number" type="text" class="form-control font-monospace" placeholder="e.g. JNE-2026-9988" data-testid="fulfillment-tracking-input">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.expectedDelivery') }}</label>
                            <input v-model="fulfillmentForm.expected_delivery_date" type="date" class="form-control">
                        </div>
                        <div>
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.notes') }}</label>
                            <textarea v-model="fulfillmentForm.fulfillment_notes" class="form-control" rows="2" placeholder="Dispatch / packaging notes..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="fulfillingPo = null" :disabled="isUpdatingFulfillment">{{ t('common.cancel') }}</button>
                        <button
                            type="button"
                            data-testid="submit-fulfillment-btn"
                            class="btn btn-dark fw-bold px-4"
                            @click="submitFulfillment"
                            :disabled="isUpdatingFulfillment || (fulfillmentForm.fulfillment_status === 'Shipped' && (!fulfillmentForm.shipping_carrier.trim() || !fulfillmentForm.tracking_number.trim()))"
                        >
                            <span v-if="isUpdatingFulfillment" class="spinner-border spinner-border-sm me-2"></span>
                            {{ t('fulfillment.saveBtn') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Invoice Upload Modal -->
        <div v-if="selectedOrder" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="selectedOrder" class="modal fade show d-block" tabindex="-1" @click.self="selectedOrder = null">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden modal-zoom">
                    <div class="modal-header bg-primary text-white border-0 py-3">
                        <h5 class="modal-title fw-bold"><i class="fa-solid fa-file-invoice me-2"></i>{{ t('vendor.submitInvoice') }}</h5>
                        <button type="button" class="btn-close btn-close-white shadow-none" @click="selectedOrder = null"></button>
                    </div>
                    <div class="modal-body p-4 bg-light">
                        <div class="alert alert-info border-0 shadow-sm mb-4 bg-info bg-opacity-10 d-flex align-items-center">
                            <i class="fa-solid fa-circle-info fs-4 text-info me-3"></i>
                            <div class="small text-dark">
                                PO <strong>{{ formatOrderPo(selectedOrder) }}</strong> • <strong>{{ formatMoney(selectedOrder.total_price, selectedOrder.currency) }}</strong>
                            </div>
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
                            <input type="file" @change="handleInvoiceSelect" class="form-control form-control-lg shadow-sm border-0 bg-white" accept=".pdf,.jpg,.jpeg,.png">
                        </div>
                    </div>
                    <div class="modal-footer border-0 p-3 bg-white">
                        <button type="button" class="btn btn-light rounded-pill px-4" @click="selectedOrder = null" :disabled="isUploadingInvoice">{{ t('common.cancel') }}</button>
                        <button type="button" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm" @click="submitInvoice" :disabled="!invoiceFile || !invoiceAmountInput || !bankCodeInput || !accountNumberInput || !accountNameInput || isUploadingInvoice">
                            <span v-if="isUploadingInvoice" class="spinner-border spinner-border-sm me-2"></span>
                            <span v-else><i class="fa-solid fa-paper-plane me-2"></i>{{ t('vendor.submitInvoice') }}</span>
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
                        <h5 class="modal-title fw-bold">{{ t('vendor.submitQuote') }} — {{ biddingRfq.rfq_number }}</h5>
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
                        <button type="button" class="btn btn-light" @click="biddingRfq = null">{{ t('common.cancel') }}</button>
                        <button type="button" class="btn btn-primary fw-bold px-4" @click="submitVendorBid" :disabled="isSubmittingBid || bidItems.some(i => i.unit_price <= 0)">
                            {{ t('vendor.submitQuote') }}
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
                        <h5 class="modal-title fw-bold"><i class="fa-solid fa-file-signature me-2"></i>{{ t('vendor.reviewSign') }} — {{ signingPo.po_number }}</h5>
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
                                <button type="button" @click="clearSignature" class="btn btn-sm btn-link p-0">{{ t('common.clear') }}</button>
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
                        <button type="button" class="btn btn-light" @click="signingPo = null">{{ t('common.cancel') }}</button>
                        <button type="button" class="btn btn-primary fw-bold px-4" @click="submitAcknowledgement" :disabled="isSigning || signerName.trim().length < 2 || !hasSignatureStroke">
                            <span v-if="isSigning" class="spinner-border spinner-border-sm me-2"></span>
                            {{ t('vendor.reviewSign') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </VendorLayout>
</template>

<style scoped>
.fade-in { animation: fadeIn 0.4s ease-in-out; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
.smooth-card { transition: transform 0.2s ease, box-shadow 0.2s ease; }
.smooth-card:active { transform: scale(0.98); }
.hover-row:hover { background-color: #f8f9fa !important; }
.modal-zoom { animation: zoomIn 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
@keyframes zoomIn { from { opacity: 0; transform: scale(0.95); } to { opacity: 1; transform: scale(1); } }
.form-control:focus, .form-select:focus { box-shadow: 0 0 0 0.25rem rgba(13, 110, 253, 0.15) !important; }
</style>
