<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import axios from 'axios';
import api from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import { useI18n } from '../../i18n';
import { formatShortId } from '../../utils/formatting';

interface Item {
    name: string;
    qty: number;
    price: number;
}

interface Requisition {
    _id: string;
    id: string;
    requester: string;
    department: string;
    items: Item[];
    total_price: number;
    currency: string;
    status: string;
    created_at: string;
    vendor_account_name?: string;
}

interface LineReceiptSummary {
    line_id: string;
    name: string;
    ordered_qty: number;
    accepted_qty: number;
    rejected_qty: number;
    damaged_qty: number;
    remaining_qty: number;
    input_received: number;
    input_rejected: number;
    input_damaged: number;
    rejection_reason: string;
}

interface GrnHistoryItem {
    id: string;
    grn_number: string;
    received_by: string;
    status: string;
    notes?: string;
    total_accepted_qty: number;
    total_rejected_qty: number;
    total_damaged_qty: number;
    created_at: string;
}

const router = useRouter();
const toast = useToast();
const { t } = useI18n();

const receipts = ref<Requisition[]>([]);
const loading = ref(true);
const searchQuery = ref('');
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });
let searchTimeout: ReturnType<typeof setTimeout> | null = null;

// Line-level GRN Modal state
const showGrnModal = ref(false);
const grnLoading = ref(false);
const grnSubmitting = ref(false);
const activeReq = ref<Requisition | null>(null);
const activePoNumber = ref('');
const grnLines = ref<LineReceiptSummary[]>([]);
const grnHistory = ref<GrnHistoryItem[]>([]);
const deliveryNotes = ref('');
const deliveryNoteNumber = ref('');
const warehouseLocation = ref('');

const fetchReceipts = async (page = 1) => {
    loading.value = true;
    try {
        const response = await api.get('/grn', {
            params: { page, search: searchQuery.value || undefined },
        });
        receipts.value = response.data.data || [];
        const meta = response.data.meta || response.data;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? receipts.value.length,
        };
    } catch {
        toast.error('Failed to load incoming deliveries.');
    } finally {
        loading.value = false;
    }
};

const openReceiveModal = async (req: Requisition) => {
    activeReq.value = req;
    showGrnModal.value = true;
    grnLoading.value = true;
    deliveryNotes.value = '';
    deliveryNoteNumber.value = '';
    warehouseLocation.value = '';

    try {
        const res = await api.get(`/grn/requisition/${req.id || req._id}`);
        activePoNumber.value = res.data.po_number || formatId(req.id || req._id);
        grnHistory.value = res.data.receipts || [];
        grnLines.value = (res.data.lines || []).map((l: LineReceiptSummary) => ({
            ...l,
            input_received: l.remaining_qty,
            input_rejected: 0,
            input_damaged: 0,
            rejection_reason: '',
        }));
    } catch {
        toast.error('Failed to load PO line receipt details.');
        showGrnModal.value = false;
    } finally {
        grnLoading.value = false;
    }
};

const submitLineGrn = async () => {
    if (!activeReq.value) return;
    grnSubmitting.value = true;
    try {
        await api.post('/grn', {
            requisition_id: activeReq.value.id || activeReq.value._id,
            delivery_notes: deliveryNotes.value || undefined,
            delivery_note_number: deliveryNoteNumber.value || undefined,
            warehouse_location: warehouseLocation.value || undefined,
            items: grnLines.value.map(line => ({
                line_id: line.line_id,
                name: line.name,
                received_qty: Number(line.input_received) || 0,
                rejected_qty: Number(line.input_rejected) || 0,
                damaged_qty: Number(line.input_damaged) || 0,
                rejection_reason: line.rejection_reason || undefined,
            })),
        });
        toast.success('Goods Receipt Note logged successfully.');
        showGrnModal.value = false;
        await fetchReceipts(pagination.value.current_page);
    } catch (error: unknown) {
        if (axios.isAxiosError(error)) {
            toast.error(error.response?.data?.message || 'Failed to record goods receipt.');
        } else {
            toast.error('Failed to record goods receipt.');
        }
    } finally {
        grnSubmitting.value = false;
    }
};

watch(searchQuery, () => {
    if (searchTimeout) clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => fetchReceipts(1), 400);
});

onMounted(() => fetchReceipts(1));

const viewDetails = (id: string) => router.push(`/requisition/${id}`);
const formatId = (id: string) => 'PO-' + formatShortId(id);
const formatDate = (dateString: string) =>
    new Date(dateString).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
</script>

<script lang="ts">
export default { name: 'GoodsReceiptView' };
</script>

<template>
    <MainLayout>
        <div class="mb-4">
            <h3 class="fw-bold text-dark mb-1">{{ t('grn.title') }}</h3>
            <p class="text-muted mb-0">{{ t('grn.subtitle') }}</p>
        </div>

        <div class="card border-0 shadow-sm rounded-3 overflow-hidden">
            <div class="card-header bg-white border-bottom p-3">
                <div class="input-group" style="max-width: 400px;">
                    <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                    <input v-model="searchQuery" type="text" class="form-control border-start-0 bg-light" placeholder="Search POs, vendors, or items...">
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light text-muted small fw-bold text-uppercase">
                        <tr>
                            <th class="py-3 px-4 border-0">Order Ref</th>
                            <th class="py-3 border-0">Vendor</th>
                            <th class="py-3 border-0">Primary Item</th>
                            <th class="py-3 border-0">Total Ordered</th>
                            <th class="py-3 border-0">Status</th>
                            <th class="py-3 border-0">Ordered On</th>
                            <th class="py-3 px-4 border-0 text-end">Delivery Action</th>
                        </tr>
                    </thead>
                    <tbody v-if="loading">
                        <tr><td colspan="7" class="text-center py-5"><div class="spinner-border text-primary" role="status"></div></td></tr>
                    </tbody>
                    <tbody v-else-if="receipts.length === 0">
                        <tr><td colspan="7" class="text-center py-5 text-muted">No pending deliveries found.</td></tr>
                    </tbody>
                    <tbody v-else>
                        <tr v-for="req in receipts" :key="req._id || req.id" class="border-bottom">
                            <td class="px-4 py-3"><span class="text-dark fw-bold font-monospace">{{ formatId(req._id || req.id) }}</span></td>
                            <td class="py-3 fw-medium text-dark">{{ req.vendor_account_name || 'Pending Vendor Assign' }}</td>
                            <td class="py-3 text-muted">{{ req.items?.[0]?.name || 'N/A' }} <span v-if="req.items && req.items.length > 1" class="small text-secondary">(+{{ req.items.length - 1 }} more)</span></td>
                            <td class="py-3 fw-bold">{{ (req.items || []).reduce((sum, item) => sum + (item.qty || 0), 0) }} Units</td>
                            <td class="py-3">
                                <span v-if="req.status === 'PO Created'" class="badge bg-warning text-dark px-3 py-2 rounded-pill"><i class="fa-solid fa-truck-fast me-1"></i> In Transit</span>
                                <span v-else class="badge bg-primary px-3 py-2 rounded-pill"><i class="fa-solid fa-box-open me-1"></i> Received / Partial</span>
                            </td>
                            <td class="py-3 text-muted small">{{ formatDate(req.created_at) }}</td>
                            <td class="px-4 py-3 text-end text-nowrap">
                                <div class="d-inline-flex justify-content-end gap-2">
                                    <button @click="viewDetails(req._id || req.id)" class="btn btn-light border btn-sm px-3">Details</button>
                                    <button @click="openReceiveModal(req)" class="btn btn-primary btn-sm px-3 fw-bold shadow-sm">
                                        <i class="fa-solid fa-clipboard-check me-1"></i> Receive / Log GRN
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <PaginationBar
                :current-page="pagination.current_page"
                :last-page="pagination.last_page"
                :total="pagination.total"
                @change="fetchReceipts"
            />
        </div>

        <!-- Line-Level GRN Modal -->
        <div v-if="showGrnModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showGrnModal" class="modal d-block" tabindex="-1" @click.self="showGrnModal = false">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Line-Level Goods Receipt — {{ activePoNumber }}</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showGrnModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div v-if="grnLoading" class="text-center py-5"><div class="spinner-border text-primary"></div></div>
                        <div v-else>
                            <div class="row g-3 mb-4">
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-secondary">Delivery Note / Packing Slip #</label>
                                    <input v-model="deliveryNoteNumber" type="text" class="form-control form-control-sm" placeholder="e.g. DN-2026-884">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-secondary">Warehouse / Receiving Location</label>
                                    <input v-model="warehouseLocation" type="text" class="form-control form-control-sm" placeholder="e.g. Jakarta HQ Receiving Dock">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-secondary">Delivery Notes</label>
                                    <input v-model="deliveryNotes" type="text" class="form-control form-control-sm" placeholder="Condition notes...">
                                </div>
                            </div>

                            <h6 class="text-uppercase small fw-bold text-muted mb-2">Line Item Quantities</h6>
                            <div class="table-responsive mb-4">
                                <table class="table table-bordered align-middle table-sm">
                                    <thead class="bg-light">
                                        <tr>
                                            <th>Item</th>
                                            <th class="text-center">Ordered</th>
                                            <th class="text-center">Prev. Accepted</th>
                                            <th class="text-center">Remaining</th>
                                            <th class="text-center" style="width: 110px;">Received</th>
                                            <th class="text-center" style="width: 100px;">Rejected</th>
                                            <th class="text-center" style="width: 100px;">Damaged</th>
                                            <th style="width: 180px;">Discrepancy Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="line in grnLines" :key="line.line_id">
                                            <td class="fw-bold small">{{ line.name }}</td>
                                            <td class="text-center">{{ line.ordered_qty }}</td>
                                            <td class="text-center text-success fw-bold">{{ line.accepted_qty }}</td>
                                            <td class="text-center fw-bold" :class="line.remaining_qty > 0 ? 'text-primary' : 'text-muted'">{{ line.remaining_qty }}</td>
                                            <td><input v-model.number="line.input_received" type="number" min="0" :max="line.remaining_qty" class="form-control form-control-sm text-center"></td>
                                            <td><input v-model.number="line.input_rejected" type="number" min="0" class="form-control form-control-sm text-center"></td>
                                            <td><input v-model.number="line.input_damaged" type="number" min="0" class="form-control form-control-sm text-center"></td>
                                            <td><input v-model="line.rejection_reason" type="text" class="form-control form-control-sm" placeholder="If rejected/damaged..."></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div v-if="grnHistory.length > 0">
                                <h6 class="text-uppercase small fw-bold text-muted mb-2">Previous GRNs for this Order ({{ grnHistory.length }})</h6>
                                <div class="list-group list-group-flush border rounded">
                                    <div v-for="h in grnHistory" :key="h.id" class="list-group-item d-flex justify-content-between align-items-center small">
                                        <div>
                                            <span class="font-monospace fw-bold me-2">{{ h.grn_number }}</span>
                                            <span class="text-muted">by {{ h.received_by }} on {{ formatDate(h.created_at) }}</span>
                                        </div>
                                        <div class="d-flex gap-2 align-items-center">
                                            <span class="badge bg-success bg-opacity-10 text-success">Acc: {{ h.total_accepted_qty }}</span>
                                            <span v-if="h.total_rejected_qty > 0" class="badge bg-danger">Rej: {{ h.total_rejected_qty }}</span>
                                            <span v-if="h.total_damaged_qty > 0" class="badge bg-warning text-dark">Dmg: {{ h.total_damaged_qty }}</span>
                                            <span class="badge bg-secondary">{{ h.status }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showGrnModal = false">Close</button>
                        <button
                            type="button"
                            class="btn btn-primary fw-bold px-4"
                            :disabled="grnSubmitting || grnLines.every(l => l.remaining_qty <= 0)"
                            @click="submitLineGrn"
                        >
                            <span v-if="grnSubmitting" class="spinner-border spinner-border-sm me-2"></span>
                            Record Goods Receipt
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
