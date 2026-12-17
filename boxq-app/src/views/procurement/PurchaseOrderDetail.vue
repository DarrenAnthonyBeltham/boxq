<script setup lang="ts">
import { ref, onMounted, computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { confirmDialog } from '../../composables/useDialog';
import {
    FULFILLMENT_STATUSES,
    formatMoney,
    formatShortId,
    getFulfillmentStatusBadge,
    getFulfillmentStatusIcon,
    getMatchStatusBadge,
    getPoStatusBadge,
    openBlobInNewTab,
} from '../../utils/formatting';

interface PoLineItem {
    line_id?: string;
    name: string;
    qty: number;
    unit_price: number;
    line_total?: number;
    received_qty?: number;
}

interface AmendmentRecord {
    version: number;
    reason: string;
    previous_total: number;
    new_total: number;
    delta: number;
    amended_by: string;
    created_at: string;
}

interface VendorSignature {
    signer_name: string;
    signer_title?: string;
    signed_at: string;
    ip_address?: string;
    document_hash_sha256?: string;
    po_version?: number;
}

interface FulfillmentHistoryEntry {
    status: string;
    actor: string;
    carrier?: string | null;
    tracking_number?: string | null;
    expected_delivery_date?: string | null;
    notes?: string | null;
    timestamp: string;
}

interface PoDetail {
    id: string;
    po_number: string;
    version: number;
    requisition_id: string;
    vendor_name: string;
    vendor_email?: string;
    department: string;
    currency: string;
    status: string;
    fulfillment_status?: string;
    shipping_carrier?: string;
    tracking_number?: string;
    expected_delivery_date?: string;
    shipped_at?: string;
    delivered_at?: string;
    fulfillment_notes?: string;
    fulfillment_history?: FulfillmentHistoryEntry[];
    subtotal: number;
    tax_amount: number;
    total_amount: number;
    payment_terms?: string;
    delivery_date?: string;
    shipping_address?: string;
    items: PoLineItem[];
    amendments: AmendmentRecord[];
    vendor_signature?: VendorSignature | null;
    sent_at?: string;
    acknowledged_at?: string;
    closed_at?: string;
    cancelled_at?: string;
    cancel_reason?: string;
    goods_receipts?: { id: string; grn_number: string; status: string; received_by: string; created_at: string }[];
    invoices?: { id: string; invoice_number: string; total_amount: number; match_status: string; status: string }[];
}

const route = useRoute();
const router = useRouter();
const toast = useToast();
const authStore = useAuthStore();
const { t, translateStatus, translateFulfillment } = useI18n();

const canManage = computed(() => ['admin', 'finance'].includes(authStore.userRole));
const po = ref<PoDetail | null>(null);
const loading = ref(true);
const loadError = ref<string | null>(null);
const processing = ref(false);

const showAmendModal = ref(false);
const amendReason = ref('');
const amendTerms = ref('');
const amendShipping = ref('');
const amendItems = ref<PoLineItem[]>([]);

const showCancelModal = ref(false);
const cancelReason = ref('');

const showFulfillmentModal = ref(false);
const fulfillmentForm = ref({
    fulfillment_status: 'Shipped',
    shipping_carrier: '',
    tracking_number: '',
    expected_delivery_date: '',
    fulfillment_notes: '',
});

const lifecycleSteps = ['Generated', 'Sent', 'Acknowledged', 'Partially Received', 'Received', 'Closed'];

const fetchPo = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get(`/purchase-orders/${route.params.id}`);
        po.value = res.data;
    } catch (error) {
        loadError.value = extractApiError(error, t('po.detailLoadError'));
        toast.error(loadError.value);
    } finally {
        loading.value = false;
    }
};

const sendToVendor = async () => {
    if (!po.value) return;
    processing.value = true;
    try {
        await api.post(`/purchase-orders/${po.value.id}/send`);
        toast.success('Purchase Order sent to vendor.');
        await fetchPo();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to send PO.'));
    } finally {
        processing.value = false;
    }
};

const openFulfillmentModal = () => {
    if (!po.value) return;
    fulfillmentForm.value = {
        fulfillment_status: po.value.fulfillment_status || 'Preparing',
        shipping_carrier: po.value.shipping_carrier || '',
        tracking_number: po.value.tracking_number || '',
        expected_delivery_date: po.value.expected_delivery_date || '',
        fulfillment_notes: po.value.fulfillment_notes || '',
    };
    showFulfillmentModal.value = true;
};

const submitFulfillment = async () => {
    if (!po.value) return;
    processing.value = true;
    try {
        await api.patch(`/purchase-orders/${po.value.id}/fulfillment`, {
            fulfillment_status: fulfillmentForm.value.fulfillment_status,
            shipping_carrier: fulfillmentForm.value.shipping_carrier.trim() || undefined,
            tracking_number: fulfillmentForm.value.tracking_number.trim() || undefined,
            expected_delivery_date: fulfillmentForm.value.expected_delivery_date || undefined,
            fulfillment_notes: fulfillmentForm.value.fulfillment_notes.trim() || undefined,
        });
        toast.success('Fulfillment status updated.');
        showFulfillmentModal.value = false;
        await fetchPo();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Failed to update fulfillment status.'));
    } finally {
        processing.value = false;
    }
};

const openAmend = () => {
    if (!po.value) return;
    amendReason.value = '';
    amendTerms.value = po.value.payment_terms || '';
    amendShipping.value = po.value.shipping_address || '';
    amendItems.value = JSON.parse(JSON.stringify(po.value.items || []));
    showAmendModal.value = true;
};

const submitAmend = async () => {
    if (!po.value) return;
    processing.value = true;
    try {
        await api.post(`/purchase-orders/${po.value.id}/amend`, {
            reason: amendReason.value,
            payment_terms: amendTerms.value || undefined,
            shipping_address: amendShipping.value || undefined,
            items: amendItems.value.map(i => ({
                line_id: i.line_id,
                name: i.name,
                qty: Number(i.qty),
                unit_price: Number(i.unit_price),
                received_qty: i.received_qty ?? 0,
            })),
        });
        toast.success('PO amended and new version PDF generated.');
        showAmendModal.value = false;
        await fetchPo();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Amendment failed.'));
    } finally {
        processing.value = false;
    }
};

const closePo = async () => {
    if (!po.value) return;
    const confirmed = await confirmDialog({
        title: t('po.closePo'),
        message: 'Close this Purchase Order? No further receiving or amendments will be allowed.',
        confirmText: t('po.closePo'),
        danger: true,
    });
    if (!confirmed) return;
    processing.value = true;
    try {
        await api.post(`/purchase-orders/${po.value.id}/close`);
        toast.success('Purchase Order closed.');
        await fetchPo();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Cannot close PO.'));
    } finally {
        processing.value = false;
    }
};

const cancelPo = async () => {
    if (!po.value) return;
    processing.value = true;
    try {
        await api.post(`/purchase-orders/${po.value.id}/cancel`, { reason: cancelReason.value });
        toast.success('Purchase Order cancelled.');
        showCancelModal.value = false;
        await fetchPo();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Cannot cancel PO.'));
    } finally {
        processing.value = false;
    }
};

const downloadPdf = async () => {
    if (!po.value) return;
    try {
        const res = await api.get(`/purchase-orders/${po.value.id}/pdf`, { responseType: 'blob' });
        openBlobInNewTab(new Blob([res.data], { type: 'application/pdf' }));
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to download PDF.'));
    }
};

watch(() => route.params.id, (nextId, prevId) => {
    if (nextId && nextId !== prevId) {
        fetchPo();
    }
});

onMounted(() => fetchPo());
</script>

<script lang="ts">
export default { name: 'PurchaseOrderDetail' };
</script>

<template>
    <MainLayout>
        <AsyncState :loading="loading" :error="loadError" @retry="fetchPo">
            <template #error-actions>
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="router.push('/purchase-orders')">
                    {{ t('common.back') }}
                </button>
            </template>

            <div v-if="po">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <div class="d-flex align-items-center gap-3">
                        <button @click="router.push('/purchase-orders')" class="btn btn-outline-secondary" aria-label="Back to purchase orders">
                            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h3 class="fw-bold text-dark mb-0 d-flex align-items-center flex-wrap gap-2">
                                <span>{{ po.po_number }}</span>
                                <span class="badge bg-light text-dark border fs-6">v{{ po.version }}</span>
                                <span class="badge fs-6" :class="getPoStatusBadge(po.status)">
                                    {{ translateStatus(po.status) }}
                                </span>
                                <span class="badge fs-6" :class="getFulfillmentStatusBadge(po.fulfillment_status)" data-testid="po-detail-fulfillment">
                                    <i class="fa-solid me-1" :class="getFulfillmentStatusIcon(po.fulfillment_status)"></i>
                                    {{ translateFulfillment(po.fulfillment_status) }}
                                </span>
                            </h3>
                            <p class="text-muted small mb-0">
                                {{ po.vendor_name }} • {{ po.department }} • Terms: {{ po.payment_terms || 'Net 30' }}
                                <span v-if="po.requisition_id">
                                    • <router-link :to="`/requisition/${po.requisition_id}`" class="text-decoration-none fw-semibold">Req #{{ formatShortId(po.requisition_id) }}</router-link>
                                </span>
                            </p>
                        </div>
                    </div>

                    <div class="d-flex gap-2 flex-wrap">
                        <button @click="downloadPdf" class="btn btn-outline-dark btn-sm fw-bold">
                            <i class="fa-solid fa-file-pdf me-1"></i>{{ t('po.downloadPdf') }}
                        </button>
                        <button v-if="canManage && !['Closed', 'Cancelled'].includes(po.status)" @click="sendToVendor" class="btn btn-info text-dark btn-sm fw-bold" :disabled="processing">
                            <i class="fa-solid fa-paper-plane me-1"></i>{{ t('po.sendToVendor') }}
                        </button>
                        <button v-if="canManage && !['Closed', 'Cancelled'].includes(po.status)" @click="openFulfillmentModal" class="btn btn-outline-info text-dark btn-sm fw-bold" :disabled="processing" data-testid="po-update-fulfillment-btn">
                            <i class="fa-solid fa-truck-fast me-1"></i>{{ t('fulfillment.updateBtn') }}
                        </button>
                        <button v-if="canManage && !['Closed', 'Cancelled'].includes(po.status)" @click="openAmend" class="btn btn-outline-primary btn-sm fw-bold" :disabled="processing">
                            <i class="fa-solid fa-pen-to-square me-1"></i>{{ t('po.amendPo') }}
                        </button>
                        <button v-if="canManage && ['Acknowledged', 'Partially Received', 'Received'].includes(po.status)" @click="closePo" class="btn btn-dark btn-sm fw-bold" :disabled="processing">
                            <i class="fa-solid fa-lock me-1"></i>{{ t('po.closePo') }}
                        </button>
                        <button v-if="canManage && !['Closed', 'Cancelled', 'Received'].includes(po.status)" @click="showCancelModal = true" class="btn btn-outline-danger btn-sm fw-bold" :disabled="processing">
                            {{ t('po.cancelPo') }}
                        </button>
                    </div>
                </div>

                <!-- Lifecycle Bar -->
                <div v-if="po.status !== 'Cancelled'" class="card border-0 shadow-sm mb-4 p-3">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div
                            v-for="(step, idx) in lifecycleSteps"
                            :key="step"
                            class="d-flex align-items-center gap-2 small fw-bold"
                            :class="lifecycleSteps.indexOf(po.status) >= idx ? 'text-primary' : 'text-muted opacity-50'"
                        >
                            <i class="fa-solid" :class="lifecycleSteps.indexOf(po.status) >= idx ? 'fa-circle-check' : 'fa-circle'"></i>
                            <span>{{ translateStatus(step) }}</span>
                        </div>
                    </div>
                </div>

                <div class="row g-4">
                    <div class="col-lg-8">
                        <div class="card border-0 shadow-sm mb-4">
                            <div class="card-header bg-white py-3 px-4 fw-bold">{{ t('po.lineItems') }}</div>
                            <div class="table-responsive">
                                <table class="table align-middle mb-0">
                                    <thead class="bg-light small text-uppercase text-muted">
                                        <tr>
                                            <th class="ps-4">Description</th>
                                            <th class="text-center">Ordered</th>
                                            <th class="text-center">Received</th>
                                            <th class="text-end">Unit Price</th>
                                            <th class="text-end pe-4">Line Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="(item, idx) in po.items" :key="item.line_id || idx">
                                            <td class="ps-4 fw-medium">{{ item.name }}</td>
                                            <td class="text-center">{{ item.qty }}</td>
                                            <td class="text-center">
                                                <span class="badge" :class="(item.received_qty || 0) >= item.qty ? 'bg-success' : 'bg-light text-dark border'">
                                                    {{ item.received_qty || 0 }} / {{ item.qty }}
                                                </span>
                                            </td>
                                            <td class="text-end">{{ formatMoney(item.unit_price, po.currency) }}</td>
                                            <td class="text-end pe-4 fw-bold">{{ formatMoney(item.qty * item.unit_price, po.currency) }}</td>
                                        </tr>
                                    </tbody>
                                    <tfoot class="bg-light">
                                        <tr>
                                            <td colspan="4" class="text-end fw-bold">Grand Total</td>
                                            <td class="text-end pe-4 fw-bold fs-5 text-primary">{{ formatMoney(po.total_amount, po.currency) }}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>

                        <div v-if="po.amendments && po.amendments.length > 0" class="card border-0 shadow-sm mb-4">
                            <div class="card-header bg-white py-3 px-4 fw-bold">{{ t('po.amendmentHistory') }}</div>
                            <div class="list-group list-group-flush">
                                <div v-for="(am, idx) in po.amendments" :key="idx" class="list-group-item px-4 py-3 small">
                                    <div class="d-flex justify-content-between">
                                        <strong>v{{ am.version }} → v{{ am.version + 1 }} by {{ am.amended_by }}</strong>
                                        <span class="text-muted">{{ new Date(am.created_at).toLocaleString() }}</span>
                                    </div>
                                    <div class="text-muted mt-1">Reason: {{ am.reason }}</div>
                                    <div class="mt-1">
                                        Total: {{ formatMoney(am.previous_total, po.currency) }} → <strong>{{ formatMoney(am.new_total, po.currency) }}</strong>
                                        <span class="badge ms-1" :class="am.delta >= 0 ? 'bg-warning text-dark' : 'bg-success'">
                                            {{ am.delta >= 0 ? '+' : '' }}{{ formatMoney(am.delta, po.currency) }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <!-- Fulfillment & Shipment Tracking Card -->
                        <div class="card border-0 shadow-sm mb-4 border-top border-info border-3">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-dark mb-0">
                                        <i class="fa-solid fa-truck-fast text-info me-2"></i>{{ t('fulfillment.title') }}
                                    </h6>
                                    <span class="badge" :class="getFulfillmentStatusBadge(po.fulfillment_status)">
                                        {{ translateFulfillment(po.fulfillment_status) }}
                                    </span>
                                </div>
                                <div class="small text-dark">
                                    <div v-if="po.shipping_carrier" class="d-flex justify-content-between mb-1">
                                        <span class="text-muted">{{ t('fulfillment.carrier') }}:</span>
                                        <span class="fw-bold">{{ po.shipping_carrier }}</span>
                                    </div>
                                    <div v-if="po.tracking_number" class="d-flex justify-content-between mb-1">
                                        <span class="text-muted">{{ t('fulfillment.trackingNumber') }}:</span>
                                        <span class="font-monospace fw-bold">{{ po.tracking_number }}</span>
                                    </div>
                                    <div v-if="po.expected_delivery_date" class="d-flex justify-content-between mb-1">
                                        <span class="text-muted">{{ t('fulfillment.expectedDelivery') }}:</span>
                                        <span class="fw-bold">{{ po.expected_delivery_date }}</span>
                                    </div>
                                    <div v-if="!po.tracking_number && !po.shipping_carrier" class="text-muted mb-2">
                                        {{ t('fulfillment.noTracking') }}
                                    </div>
                                    <div v-if="po.fulfillment_notes" class="bg-light p-2 rounded border mt-2 text-muted">
                                        {{ po.fulfillment_notes }}
                                    </div>
                                </div>

                                <div v-if="po.fulfillment_history && po.fulfillment_history.length > 0" class="mt-3 pt-3 border-top">
                                    <div class="small fw-bold text-uppercase text-muted mb-2">{{ t('fulfillment.timeline') }}</div>
                                    <div class="d-flex flex-column gap-2">
                                        <div v-for="(entry, idx) in po.fulfillment_history" :key="idx" class="small border-start border-2 border-info ps-2">
                                            <div class="fw-bold text-dark">
                                                {{ translateFulfillment(entry.status) }}
                                                <span class="fw-normal text-muted">• {{ entry.actor }}</span>
                                            </div>
                                            <div v-if="entry.tracking_number" class="font-monospace text-primary" style="font-size: 0.72rem;">
                                                {{ entry.carrier }}: {{ entry.tracking_number }}
                                            </div>
                                            <div v-if="entry.notes" class="text-muted" style="font-size: 0.75rem;">{{ entry.notes }}</div>
                                            <div class="text-secondary" style="font-size: 0.7rem;">{{ new Date(entry.timestamp).toLocaleString() }}</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="po.vendor_signature" class="card border-0 shadow-sm mb-4 border-top border-success border-3">
                            <div class="card-body p-4">
                                <h6 class="fw-bold text-success mb-2"><i class="fa-solid fa-file-signature me-2"></i>{{ t('po.eSignatureVerified') }}</h6>
                                <div class="small">
                                    <div><strong>Signed By:</strong> {{ po.vendor_signature.signer_name }} <span v-if="po.vendor_signature.signer_title">({{ po.vendor_signature.signer_title }})</span></div>
                                    <div><strong>Version:</strong> v{{ po.vendor_signature.po_version || po.version }}</div>
                                    <div><strong>Date:</strong> {{ new Date(po.vendor_signature.signed_at).toLocaleString() }}</div>
                                    <div v-if="po.vendor_signature.document_hash_sha256" class="text-muted font-monospace mt-2 text-truncate" style="font-size: 0.7rem;">
                                        SHA-256: {{ po.vendor_signature.document_hash_sha256 }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="card border-0 shadow-sm mb-4">
                            <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center">
                                <span class="fw-bold">{{ t('po.linkedGrns') }} ({{ po.goods_receipts?.length || 0 }})</span>
                                <router-link to="/receipts" class="small text-decoration-none fw-semibold">Open GRNs</router-link>
                            </div>
                            <div class="list-group list-group-flush small">
                                <div v-for="g in (po.goods_receipts || [])" :key="g.id" class="list-group-item d-flex justify-content-between">
                                    <span class="font-monospace fw-bold">{{ g.grn_number }}</span>
                                    <span class="badge bg-secondary">{{ g.status }}</span>
                                </div>
                                <div v-if="!po.goods_receipts?.length" class="list-group-item text-muted text-center py-3">No GRNs recorded yet.</div>
                            </div>
                        </div>

                        <div class="card border-0 shadow-sm">
                            <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center">
                                <span class="fw-bold">{{ t('po.linkedInvoices') }} ({{ po.invoices?.length || 0 }})</span>
                                <router-link to="/invoices" class="small text-decoration-none fw-semibold">3-Way Match</router-link>
                            </div>
                            <div class="list-group list-group-flush small">
                                <div v-for="inv in (po.invoices || [])" :key="inv.id" class="list-group-item d-flex justify-content-between align-items-center">
                                    <div>
                                        <span class="font-monospace fw-bold d-block">{{ inv.invoice_number }}</span>
                                        <span class="text-muted">{{ formatMoney(inv.total_amount, po.currency) }}</span>
                                    </div>
                                    <span class="badge text-uppercase" :class="getMatchStatusBadge(inv.match_status)">{{ inv.match_status.replace(/_/g, ' ') }}</span>
                                </div>
                                <div v-if="!po.invoices?.length" class="list-group-item text-muted text-center py-3">No invoices linked yet.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AsyncState>

        <!-- Update Fulfillment Modal -->
        <div v-if="showFulfillmentModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showFulfillmentModal" class="modal d-block" tabindex="-1" @click.self="showFulfillmentModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold"><i class="fa-solid fa-truck-fast me-2"></i>{{ t('fulfillment.updateBtn') }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showFulfillmentModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.status') }}</label>
                            <select v-model="fulfillmentForm.fulfillment_status" class="form-select">
                                <option v-for="st in FULFILLMENT_STATUSES" :key="st" :value="st">{{ translateFulfillment(st) }}</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.carrier') }}</label>
                            <input v-model="fulfillmentForm.shipping_carrier" type="text" class="form-control" placeholder="e.g. JNE Cargo, DHL">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.trackingNumber') }}</label>
                            <input v-model="fulfillmentForm.tracking_number" type="text" class="form-control font-monospace" placeholder="e.g. JNE-2026-9988">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.expectedDelivery') }}</label>
                            <input v-model="fulfillmentForm.expected_delivery_date" type="date" class="form-control">
                        </div>
                        <div>
                            <label class="form-label small fw-bold text-secondary">{{ t('fulfillment.notes') }}</label>
                            <textarea v-model="fulfillmentForm.fulfillment_notes" class="form-control" rows="2"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showFulfillmentModal = false">{{ t('common.cancel') }}</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="submitFulfillment" :disabled="processing">
                            {{ t('fulfillment.saveBtn') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Amend PO Modal -->
        <div v-if="showAmendModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showAmendModal" class="modal d-block" tabindex="-1" @click.self="showAmendModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">{{ t('po.amendPo') }} (v{{ (po?.version || 1) + 1 }})</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showAmendModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Reason for Amendment (Required)</label>
                            <textarea v-model="amendReason" class="form-control" rows="2" placeholder="Explain price/quantity/terms adjustment..."></textarea>
                            <div v-if="amendReason.length > 0 && amendReason.length < 5" class="form-text text-danger">Enter at least 5 characters.</div>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">Payment Terms</label>
                                <input v-model="amendTerms" type="text" class="form-control form-control-sm">
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small fw-bold text-secondary">Shipping Address</label>
                                <input v-model="amendShipping" type="text" class="form-control form-control-sm">
                            </div>
                        </div>
                        <h6 class="small text-uppercase fw-bold text-muted mb-2">{{ t('req.lineItems') }}</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="bg-light"><tr><th>Name</th><th style="width:100px;">Qty</th><th style="width:140px;">Unit Price</th></tr></thead>
                                <tbody>
                                    <tr v-for="(item, idx) in amendItems" :key="idx">
                                        <td><input v-model="item.name" class="form-control form-control-sm"></td>
                                        <td><input v-model.number="item.qty" type="number" min="1" class="form-control form-control-sm"></td>
                                        <td><input v-model.number="item.unit_price" type="number" min="0" step="0.01" class="form-control form-control-sm"></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showAmendModal = false">{{ t('common.cancel') }}</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="submitAmend" :disabled="processing || amendReason.length < 5">
                            Publish Amended PO
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Cancel PO Modal -->
        <div v-if="showCancelModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showCancelModal" class="modal d-block" tabindex="-1" @click.self="showCancelModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title fw-bold">{{ t('po.cancelPo') }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showCancelModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <label class="form-label small fw-bold text-secondary">Cancellation Reason</label>
                        <textarea v-model="cancelReason" class="form-control" rows="3" placeholder="Required reason for cancelling this PO..."></textarea>
                        <div v-if="cancelReason.length > 0 && cancelReason.length < 5" class="form-text text-danger">Enter at least 5 characters.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showCancelModal = false">{{ t('common.cancel') }}</button>
                        <button type="button" class="btn btn-danger fw-bold" @click="cancelPo" :disabled="processing || cancelReason.length < 5">
                            {{ t('po.cancelPo') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
