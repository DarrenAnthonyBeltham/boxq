<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import axios from 'axios';
import api from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import { useAuthStore } from '../../stores/auth';
import { confirmDialog } from '../../composables/useDialog';
import { formatMoney, formatShortId, getMatchStatusBadge, getPoStatusBadge, openBlobInNewTab } from '../../utils/formatting';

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

const canManage = computed(() => ['admin', 'finance'].includes(authStore.userRole));
const po = ref<PoDetail | null>(null);
const loading = ref(true);
const processing = ref(false);

const showAmendModal = ref(false);
const amendReason = ref('');
const amendTerms = ref('');
const amendShipping = ref('');
const amendItems = ref<PoLineItem[]>([]);

const showCancelModal = ref(false);
const cancelReason = ref('');

const lifecycleSteps = ['Generated', 'Sent', 'Acknowledged', 'Partially Received', 'Received', 'Closed'];

const fetchPo = async () => {
    loading.value = true;
    try {
        const res = await api.get(`/purchase-orders/${route.params.id}`);
        po.value = res.data;
    } catch {
        toast.error('Failed to load purchase order.');
        router.push('/purchase-orders');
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
        toast.error(axios.isAxiosError(e) ? (e.response?.data?.message || 'Failed to send PO.') : 'Failed to send PO.');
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
        toast.error(axios.isAxiosError(e) ? (e.response?.data?.message || 'Amendment failed.') : 'Amendment failed.');
    } finally {
        processing.value = false;
    }
};

const closePo = async () => {
    if (!po.value) return;
    const confirmed = await confirmDialog({
        title: 'Close Purchase Order',
        message: 'Close this Purchase Order? No further receiving or amendments will be allowed.',
        confirmText: 'Close PO',
        danger: true,
    });
    if (!confirmed) return;
    processing.value = true;
    try {
        await api.post(`/purchase-orders/${po.value.id}/close`);
        toast.success('Purchase Order closed.');
        await fetchPo();
    } catch (e: unknown) {
        toast.error(axios.isAxiosError(e) ? (e.response?.data?.message || 'Cannot close PO.') : 'Cannot close PO.');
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
        toast.error(axios.isAxiosError(e) ? (e.response?.data?.message || 'Cannot cancel PO.') : 'Cannot cancel PO.');
    } finally {
        processing.value = false;
    }
};

const downloadPdf = async () => {
    if (!po.value) return;
    try {
        const res = await api.get(`/purchase-orders/${po.value.id}/pdf`, { responseType: 'blob' });
        openBlobInNewTab(new Blob([res.data], { type: 'application/pdf' }));
    } catch {
        toast.error('Failed to download PDF.');
    }
};

onMounted(() => fetchPo());
</script>

<script lang="ts">
export default { name: 'PurchaseOrderDetail' };
</script>

<template>
    <MainLayout>
        <div v-if="loading" class="text-center py-5"><div class="spinner-border text-primary"></div></div>

        <div v-else-if="po">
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
                                {{ po.status }}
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
                        <i class="fa-solid fa-file-pdf me-1"></i>Download PDF
                    </button>
                    <button v-if="canManage && !['Closed', 'Cancelled'].includes(po.status)" @click="sendToVendor" class="btn btn-info text-dark btn-sm fw-bold" :disabled="processing">
                        <i class="fa-solid fa-paper-plane me-1"></i>Send to Vendor
                    </button>
                    <button v-if="canManage && !['Closed', 'Cancelled'].includes(po.status)" @click="openAmend" class="btn btn-outline-primary btn-sm fw-bold" :disabled="processing">
                        <i class="fa-solid fa-pen-to-square me-1"></i>Amend PO
                    </button>
                    <button v-if="canManage && ['Acknowledged', 'Partially Received', 'Received'].includes(po.status)" @click="closePo" class="btn btn-dark btn-sm fw-bold" :disabled="processing">
                        <i class="fa-solid fa-lock me-1"></i>Close PO
                    </button>
                    <button v-if="canManage && !['Closed', 'Cancelled', 'Received'].includes(po.status)" @click="showCancelModal = true" class="btn btn-outline-danger btn-sm fw-bold" :disabled="processing">
                        Cancel PO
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
                        <span>{{ step }}</span>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <div class="col-lg-8">
                    <div class="card border-0 shadow-sm mb-4">
                        <div class="card-header bg-white py-3 px-4 fw-bold">PO Line Items</div>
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
                                        <td class="text-end">{{ po.currency === 'IDR' ? 'Rp' : '$' }}{{ Number(item.unit_price).toLocaleString() }}</td>
                                        <td class="text-end pe-4 fw-bold">{{ po.currency === 'IDR' ? 'Rp' : '$' }}{{ Number(item.qty * item.unit_price).toLocaleString() }}</td>
                                    </tr>
                                </tbody>
                                <tfoot class="bg-light">
                                    <tr>
                                        <td colspan="4" class="text-end fw-bold">Grand Total</td>
                                        <td class="text-end pe-4 fw-bold fs-5 text-primary">{{ po.currency === 'IDR' ? 'Rp' : '$' }}{{ Number(po.total_amount).toLocaleString() }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                    <div v-if="po.amendments && po.amendments.length > 0" class="card border-0 shadow-sm mb-4">
                        <div class="card-header bg-white py-3 px-4 fw-bold">Amendment History</div>
                        <div class="list-group list-group-flush">
                            <div v-for="(am, idx) in po.amendments" :key="idx" class="list-group-item px-4 py-3 small">
                                <div class="d-flex justify-content-between">
                                    <strong>v{{ am.version }} → v{{ am.version + 1 }} by {{ am.amended_by }}</strong>
                                    <span class="text-muted">{{ new Date(am.created_at).toLocaleString() }}</span>
                                </div>
                                <div class="text-muted mt-1">Reason: {{ am.reason }}</div>
                                <div class="mt-1">
                                    Total: {{ am.previous_total.toLocaleString() }} → <strong>{{ am.new_total.toLocaleString() }}</strong>
                                    <span class="badge ms-1" :class="am.delta >= 0 ? 'bg-warning text-dark' : 'bg-success'">
                                        {{ am.delta >= 0 ? '+' : '' }}{{ am.delta.toLocaleString() }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div v-if="po.vendor_signature" class="card border-0 shadow-sm mb-4 border-top border-success border-3">
                        <div class="card-body p-4">
                            <h6 class="fw-bold text-success mb-2"><i class="fa-solid fa-file-signature me-2"></i>Vendor E-Signature Verified</h6>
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
                            <span class="fw-bold">Linked GRNs ({{ po.goods_receipts?.length || 0 }})</span>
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
                            <span class="fw-bold">Linked Invoices ({{ po.invoices?.length || 0 }})</span>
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

        <!-- Amend PO Modal -->
        <div v-if="showAmendModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showAmendModal" class="modal d-block" tabindex="-1" @click.self="showAmendModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Amend Purchase Order (Creates v{{ (po?.version || 1) + 1 }})</h5>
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
                        <h6 class="small text-uppercase fw-bold text-muted mb-2">Line Items</h6>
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
                        <button type="button" class="btn btn-light" @click="showAmendModal = false">Cancel</button>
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
                        <h5 class="modal-title fw-bold">Cancel Purchase Order</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showCancelModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <label class="form-label small fw-bold text-secondary">Cancellation Reason</label>
                        <textarea v-model="cancelReason" class="form-control" rows="3" placeholder="Required reason for cancelling this PO..."></textarea>
                        <div v-if="cancelReason.length > 0 && cancelReason.length < 5" class="form-text text-danger">Enter at least 5 characters.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showCancelModal = false">Keep PO</button>
                        <button type="button" class="btn btn-danger fw-bold" @click="cancelPo" :disabled="processing || cancelReason.length < 5">
                            Confirm Cancel
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
