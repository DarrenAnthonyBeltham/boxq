<script setup lang="ts">
import { ref, onMounted, watch, computed } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import {
    FULFILLMENT_STATUSES,
    formatMoney,
    formatShortId,
    getFulfillmentStatusBadge,
    getFulfillmentStatusIcon,
    getPoStatusBadge,
    openBlobInNewTab,
} from '../../utils/formatting';

interface PurchaseOrder {
    _id?: string | { $oid: string };
    id?: string;
    po_number: string;
    version?: number;
    vendor_name?: string;
    department?: string;
    currency?: string;
    status: string;
    fulfillment_status?: string;
    shipping_carrier?: string | null;
    tracking_number?: string | null;
    expected_delivery_date?: string | null;
    total_amount: number;
    pdf_url: string;
    created_at: string;
}

interface Requisition {
    _id?: string | { $oid: string };
    id?: string;
    department: string;
    currency?: string;
    total_price: number;
    status: string;
}

interface Vendor {
    _id?: string | { $oid: string };
    id?: string;
    name: string;
}

interface Identifiable {
    _id?: string | { $oid: string };
    id?: string;
}

const toast = useToast();
const authStore = useAuthStore();
const { t, translateStatus, translateFulfillment } = useI18n();
const canCreate = computed(() => ['admin', 'finance'].includes(authStore.userRole));
const pos = ref<PurchaseOrder[]>([]);
const approvedReqs = ref<Requisition[]>([]);
const vendors = ref<Vendor[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const showModal = ref(false);
const submitting = ref(false);
const searchQuery = ref('');
const fulfillmentFilter = ref('');
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });
let searchTimeout: ReturnType<typeof setTimeout> | null = null;

const form = ref({
    requisition_id: '',
    vendor_id: ''
});

const getSafeId = (item: Identifiable) => {
    if (item.id) return String(item.id);
    if (item._id) return typeof item._id === 'object' ? String(item._id.$oid) : String(item._id);
    return Math.random().toString();
};

const fetchData = async (page = 1) => {
    loading.value = true;
    loadError.value = null;
    try {
        const poRes = await api.get('/purchase-orders', {
            params: {
                page,
                search: searchQuery.value || undefined,
                fulfillment_status: fulfillmentFilter.value || undefined,
            },
        });

        const poPayload = poRes.data;
        pos.value = Array.isArray(poPayload) ? poPayload : (poPayload.data || []);
        const meta = poPayload.meta || poPayload;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? pos.value.length,
        };

        if (canCreate.value) {
            try {
                const [reqRes, venRes] = await Promise.all([
                    api.get('/requisitions', { params: { status: 'Approved', per_page: 100 } }),
                    api.get('/vendors', { params: { all: 1 } }),
                ]);
                vendors.value = Array.isArray(venRes.data) ? venRes.data : (venRes.data.data || []);
                const reqList: Requisition[] = Array.isArray(reqRes.data) ? reqRes.data : (reqRes.data.data || []);
                approvedReqs.value = reqList.filter((r: Requisition) => r.status === 'Approved');
            } catch {
                // Non-blocking for PO listing; modal will show empty options if lookup fails
            }
        }
    } catch (error) {
        loadError.value = extractApiError(error, t('po.loadError'));
    } finally {
        loading.value = false;
    }
};

const generatePO = async () => {
    submitting.value = true;
    try {
        await api.post('/purchase-orders', form.value);
        toast.success('Purchase Order generated.');
        await fetchData(1);
        showModal.value = false;
        form.value = { requisition_id: '', vendor_id: '' };
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to generate PO.'));
    } finally {
        submitting.value = false;
    }
};

const openPdf = async (po: PurchaseOrder) => {
    try {
        const poId = getSafeId(po);
        const response = await api.get(`/purchase-orders/${poId}/pdf`, { responseType: 'blob' });
        openBlobInNewTab(new Blob([response.data], { type: 'application/pdf' }));
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to download PO PDF.'));
    }
};

const statusBadgeClass = (status: string) => getPoStatusBadge(status);

watch([searchQuery, fulfillmentFilter], () => {
    if (searchTimeout) clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => fetchData(1), 300);
});

onMounted(() => {
    fetchData(1);
});
</script>

<script lang="ts">
export default {
    name: 'PurchaseOrders'
}
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('po.title') }}</h3>
                <p class="text-muted mb-0">{{ t('po.subtitle') }}</p>
            </div>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <div class="input-group" style="width: 260px; max-width: 100%;">
                    <span class="input-group-text bg-white border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                    <input v-model="searchQuery" type="text" class="form-control border-start-0 ps-0" :placeholder="t('po.searchPlaceholder')">
                </div>
                <select v-model="fulfillmentFilter" class="form-select" style="width: 190px;" :aria-label="t('po.fulfillment')">
                    <option value="">{{ t('po.allFulfillment') }}</option>
                    <option v-for="status in FULFILLMENT_STATUSES" :key="status" :value="status">
                        {{ translateFulfillment(status) }}
                    </option>
                </select>
                <button v-if="canCreate" @click="showModal = true" class="btn btn-primary shadow-sm px-4 fw-bold text-nowrap">
                    <i class="fa-solid fa-file-invoice me-2"></i>{{ t('po.createPo') }}
                </button>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3">
            <AsyncState
                :loading="loading"
                :error="loadError"
                :empty="!loading && !loadError && pos.length === 0"
                :empty-message="t('po.empty')"
                empty-icon="fa-solid fa-file-invoice"
                @retry="fetchData(pagination.current_page)"
            >
                <div class="card-body p-0 table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 text-uppercase small fw-bold text-secondary py-3">{{ t('po.poNumber') }}</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3">{{ t('po.vendor') }}</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3">{{ t('po.dateGenerated') }}</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3">{{ t('po.amount') }}</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3">{{ t('po.status') }}</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3">{{ t('po.fulfillment') }}</th>
                                <th class="text-uppercase small fw-bold text-secondary py-3 pe-4 text-end">{{ t('po.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="po in pos" :key="getSafeId(po)">
                                <td class="ps-4 font-monospace fw-bold text-dark">
                                    <router-link :to="`/purchase-orders/${getSafeId(po)}`" class="text-decoration-none text-primary">
                                        {{ po.po_number }}
                                    </router-link>
                                    <span v-if="po.version && po.version > 1" class="badge bg-light text-dark border ms-1">v{{ po.version }}</span>
                                </td>
                                <td class="fw-medium">{{ po.vendor_name || '—' }}</td>
                                <td class="text-muted small">{{ new Date(po.created_at).toLocaleDateString() }}</td>
                                <td class="fw-bold text-dark">{{ formatMoney(po.total_amount, po.currency || 'USD') }}</td>
                                <td><span class="badge" :class="statusBadgeClass(po.status)">{{ translateStatus(po.status) }}</span></td>
                                <td>
                                    <span class="badge" :class="getFulfillmentStatusBadge(po.fulfillment_status || 'Pending')">
                                        <i class="fa-solid me-1" :class="getFulfillmentStatusIcon(po.fulfillment_status || 'Pending')"></i>
                                        {{ translateFulfillment(po.fulfillment_status || 'Pending') }}
                                    </span>
                                    <div v-if="po.tracking_number" class="small text-muted font-monospace mt-1">
                                        {{ po.shipping_carrier ? `${po.shipping_carrier}: ` : '' }}{{ po.tracking_number }}
                                    </div>
                                </td>
                                <td class="pe-4 text-end text-nowrap">
                                    <router-link :to="`/purchase-orders/${getSafeId(po)}`" class="btn btn-sm btn-outline-primary me-1 fw-bold">
                                        {{ t('po.manage') }}
                                    </router-link>
                                    <button @click="openPdf(po)" class="btn btn-sm btn-outline-dark px-3 fw-bold">
                                        <i class="fa-solid fa-download me-1"></i> PDF
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <PaginationBar
                    :current-page="pagination.current_page"
                    :last-page="pagination.last_page"
                    :total="pagination.total"
                    @change="fetchData"
                />
            </AsyncState>
        </div>

        <div v-if="showModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showModal" class="modal d-block" tabindex="-1" @click.self="showModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header border-bottom-0 pb-0 pt-4 px-4">
                        <h5 class="modal-title fw-bold">{{ t('po.createPo') }}</h5>
                        <button type="button" class="btn-close shadow-none" :aria-label="t('common.close')" @click="showModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <form @submit.prevent="generatePO">
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary">Select Approved Requisition</label>
                                <select v-model="form.requisition_id" class="form-select" required>
                                    <option value="" disabled>-- Select Requisition --</option>
                                    <option v-for="req in approvedReqs" :key="getSafeId(req)" :value="getSafeId(req)">
                                        #{{ formatShortId(getSafeId(req)) }} - {{ req.department }} ({{ formatMoney(req.total_price, req.currency || 'USD') }})
                                    </option>
                                </select>
                                <div v-if="approvedReqs.length === 0" class="form-text text-danger mt-1">
                                    No approved requisitions available to process.
                                </div>
                            </div>
                            <div class="mb-4">
                                <label class="form-label fw-bold small text-secondary">Assign Vendor</label>
                                <select v-model="form.vendor_id" class="form-select" required :disabled="vendors.length === 0">
                                    <option value="" disabled>-- Select Vendor --</option>
                                    <option v-for="ven in vendors" :key="getSafeId(ven)" :value="getSafeId(ven)">
                                        {{ ven.name }}
                                    </option>
                                </select>
                                <div v-if="vendors.length === 0" class="form-text text-warning mt-1">
                                    <i class="fa-solid fa-circle-exclamation me-1"></i>You must add a vendor first in the Directory.
                                </div>
                            </div>
                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary py-2 fw-bold" :disabled="submitting || approvedReqs.length === 0 || vendors.length === 0">
                                    <span v-if="submitting" class="spinner-border spinner-border-sm me-2"></span>
                                    <i v-else class="fa-solid fa-file-pdf me-2"></i>
                                    {{ submitting ? t('common.loading') : t('po.createPo') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>