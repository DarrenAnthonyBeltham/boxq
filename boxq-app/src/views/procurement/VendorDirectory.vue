<script setup lang="ts">
import { ref, onMounted, watch, computed } from 'vue';
import { useToast } from 'vue-toastification';
import axios from 'axios';
import api from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import CsvImportModal from '../../components/CsvImportModal.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { confirmDialog } from '../../composables/useDialog';

interface Vendor {
    _id?: string | { $oid: string };
    id?: string;
    name: string;
    tax_id: string;
    payment_terms: string;
    email: string;
    address: string;
    is_active?: boolean;
    status?: string;
    compliance_status?: string;
    scorecard_summary?: { overall_score: number; grade: string } | null;
}

const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const canManage = computed(() => ['admin', 'finance'].includes(authStore.userRole));
const isAdmin = computed(() => authStore.userRole === 'admin');
const vendors = ref<Vendor[]>([]);
const loading = ref(true);
const showModal = ref(false);
const showCsvModal = ref(false);
const submitting = ref(false);
const searchQuery = ref('');
const editingVendorId = ref<string | null>(null);
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });
let searchTimeout: ReturnType<typeof setTimeout> | null = null;

const emptyForm = () => ({
    name: '',
    tax_id: '',
    payment_terms: 'Net 30',
    email: '',
    address: ''
});

const form = ref(emptyForm());

const getSafeId = (v: Vendor): string => {
    if (v.id) return String(v.id);
    if (v._id) return typeof v._id === 'object' ? String(v._id.$oid) : String(v._id);
    return '';
};

const fetchVendors = async (page = 1) => {
    loading.value = true;
    try {
        const response = await api.get('/vendors', {
            params: {
                page,
                search: searchQuery.value || undefined,
            },
        });
        const payload = response.data;
        vendors.value = Array.isArray(payload) ? payload : (payload.data || []);
        const meta = payload.meta || payload;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? vendors.value.length,
        };
    } catch (error) {
        toast.error('Failed to load vendors.');
    } finally {
        loading.value = false;
    }
};

const openCreateModal = () => {
    editingVendorId.value = null;
    form.value = emptyForm();
    showModal.value = true;
};

const openEditModal = (vendor: Vendor) => {
    editingVendorId.value = getSafeId(vendor);
    form.value = {
        name: vendor.name,
        tax_id: vendor.tax_id,
        payment_terms: vendor.payment_terms || 'Net 30',
        email: vendor.email,
        address: vendor.address
    };
    showModal.value = true;
};

const submitVendor = async () => {
    submitting.value = true;
    try {
        if (editingVendorId.value) {
            await api.put(`/vendors/${editingVendorId.value}`, form.value);
            toast.success('Vendor updated successfully.');
        } else {
            await api.post('/vendors', form.value);
            toast.success('Vendor registered successfully.');
        }
        await fetchVendors(pagination.value.current_page);
        showModal.value = false;
        form.value = emptyForm();
        editingVendorId.value = null;
    } catch (error: unknown) {
        if (axios.isAxiosError(error)) {
            const firstErr = error.response?.data?.errors
                ? Object.values(error.response.data.errors).flat()[0]
                : null;
            toast.error(typeof firstErr === 'string' ? firstErr : (error.response?.data?.message || 'Failed to save vendor.'));
        } else {
            toast.error('Failed to save vendor. Please check all fields.');
        }
    } finally {
        submitting.value = false;
    }
};

const deactivateVendor = async (vendor: Vendor) => {
    const id = getSafeId(vendor);
    if (!id) return;
    const confirmed = await confirmDialog({
        title: 'Deactivate Vendor',
        message: `Deactivate vendor "${vendor.name}"? They will no longer be selectable for new POs.`,
        confirmText: 'Deactivate',
        danger: true,
    });
    if (!confirmed) return;

    try {
        await api.delete(`/vendors/${id}`);
        toast.success('Vendor deactivated.');
        await fetchVendors();
    } catch {
        toast.error('Failed to deactivate vendor.');
    }
};

watch(searchQuery, () => {
    if (searchTimeout) clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => fetchVendors(1), 350);
});

onMounted(() => {
    fetchVendors(1);
});
</script>

<script lang="ts">
export default {
    name: 'VendorDirectory'
}
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('vendors.title') }}</h3>
                <p class="text-muted mb-0">{{ t('vendors.subtitle') }}</p>
            </div>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <div class="input-group" style="width: 260px; max-width: 100%;">
                    <span class="input-group-text bg-white border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                    <input v-model="searchQuery" type="text" class="form-control border-start-0 ps-0" placeholder="Search name, email, tax ID...">
                </div>
                <button v-if="canManage" @click="showCsvModal = true" class="btn btn-outline-dark text-nowrap">
                    <i class="fa-solid fa-file-import me-1"></i>Import CSV
                </button>
                <button v-if="canManage" @click="openCreateModal" class="btn btn-dark shadow-sm px-4 text-nowrap">
                    <i class="fa-solid fa-plus me-2"></i>Add Vendor
                </button>
            </div>
        </div>

        <div v-if="loading" class="text-center py-5">
            <div class="spinner-border text-secondary" role="status">
                <span class="visually-hidden">{{ t('common.loading') }}</span>
            </div>
        </div>

        <div v-else class="card border-0 shadow-sm rounded-3 overflow-hidden">
            <div class="card-body p-0">
                <div class="table-responsive" tabindex="0" role="region" aria-label="Vendor directory">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-4 text-uppercase small fw-bold text-secondary py-3">Vendor Name</th>
                            <th class="text-uppercase small fw-bold text-secondary py-3">Tax ID</th>
                            <th class="text-uppercase small fw-bold text-secondary py-3">Contact Email</th>
                            <th class="text-uppercase small fw-bold text-secondary py-3">Terms</th>
                            <th class="text-uppercase small fw-bold text-secondary py-3">Address</th>
                            <th class="text-uppercase small fw-bold text-secondary py-3 pe-4 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="vendor in vendors" :key="getSafeId(vendor)">
                            <td class="ps-4">
                                <router-link :to="`/vendors/${getSafeId(vendor)}`" class="fw-bold text-primary text-decoration-none">
                                    {{ vendor.name }}
                                </router-link>
                                <div class="d-flex gap-1 mt-1">
                                    <span v-if="vendor.status === 'preferred'" class="badge bg-warning text-dark">Preferred</span>
                                    <span v-else-if="vendor.status === 'blocked'" class="badge bg-danger">Blocked</span>
                                    <span
                                        v-if="vendor.compliance_status"
                                        class="badge"
                                        :class="vendor.compliance_status === 'compliant' ? 'bg-success bg-opacity-10 text-success' : (vendor.compliance_status === 'non_compliant' ? 'bg-danger bg-opacity-10 text-danger' : 'bg-light text-muted border')"
                                    >
                                        KYC: {{ vendor.compliance_status.replace('_', ' ') }}
                                    </span>
                                    <span v-if="vendor.scorecard_summary" class="badge bg-dark">
                                        Score {{ vendor.scorecard_summary.overall_score }} ({{ vendor.scorecard_summary.grade }})
                                    </span>
                                </div>
                            </td>
                            <td class="font-monospace text-muted small">{{ vendor.tax_id }}</td>
                            <td><a :href="'mailto:' + vendor.email" class="text-decoration-none">{{ vendor.email }}</a></td>
                            <td><span class="badge bg-light text-dark border">{{ vendor.payment_terms }}</span></td>
                            <td class="text-muted small text-truncate" style="max-width: 200px;">{{ vendor.address }}</td>
                            <td class="pe-4 text-end text-nowrap">
                                <router-link :to="`/vendors/${getSafeId(vendor)}`" class="btn btn-sm btn-outline-primary me-1" title="KYC & Scorecard">
                                    Profile
                                </router-link>
                                <button v-if="canManage" @click="openEditModal(vendor)" class="btn btn-sm btn-outline-secondary me-1" title="Edit Vendor" :aria-label="`Edit ${vendor.name}`">
                                    <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                </button>
                                <button v-if="isAdmin" @click="deactivateVendor(vendor)" class="btn btn-sm btn-outline-danger" title="Deactivate Vendor" :aria-label="`Deactivate ${vendor.name}`">
                                    <i class="fa-solid fa-ban" aria-hidden="true"></i>
                                </button>
                            </td>
                        </tr>
                        <tr v-if="vendors.length === 0">
                            <td colspan="6" class="text-center py-5 text-muted">No vendors found. Click "Add Vendor" to begin.</td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>
            <PaginationBar
                :current-page="pagination.current_page"
                :last-page="pagination.last_page"
                :total="pagination.total"
                @change="fetchVendors"
            />
        </div>

        <div v-if="showModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showModal" class="modal d-block" tabindex="-1" @click.self="showModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header border-bottom-0 pb-0 pt-4 px-4">
                        <h5 class="modal-title fw-bold">{{ editingVendorId ? 'Edit Vendor' : 'Register New Vendor' }}</h5>
                        <button type="button" class="btn-close shadow-none" @click="showModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <form @submit.prevent="submitVendor">
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary">Company Name</label>
                                <input v-model="form.name" type="text" class="form-control" required placeholder="e.g. Dell Technologies">
                            </div>
                            <div class="row g-3 mb-3">
                                <div class="col-12 col-sm-6">
                                    <label class="form-label fw-bold small text-secondary">Tax ID / EIN</label>
                                    <input v-model="form.tax_id" type="text" class="form-control" required placeholder="XX-XXXXXXX">
                                </div>
                                <div class="col-12 col-sm-6">
                                    <label class="form-label fw-bold small text-secondary">Payment Terms</label>
                                    <select v-model="form.payment_terms" class="form-select" required>
                                        <option value="Due on Receipt">Due on Receipt</option>
                                        <option value="Net 15">Net 15</option>
                                        <option value="Net 30">Net 30</option>
                                        <option value="Net 60">Net 60</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-secondary">Billing Email</label>
                                <input v-model="form.email" type="email" class="form-control" required placeholder="billing@company.com">
                            </div>
                            <div class="mb-4">
                                <label class="form-label fw-bold small text-secondary">Registered Address</label>
                                <textarea v-model="form.address" class="form-control" rows="2" required placeholder="123 Corporate Blvd..."></textarea>
                            </div>
                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary py-2 fw-bold" :disabled="submitting">
                                    <span v-if="submitting" class="spinner-border spinner-border-sm me-2"></span>
                                    {{ submitting ? 'Saving...' : (editingVendorId ? 'Update Vendor' : 'Save Vendor') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <CsvImportModal resource="vendors" :show="showCsvModal" @close="showCsvModal = false" @imported="fetchVendors(1)" />
    </MainLayout>
</template>
