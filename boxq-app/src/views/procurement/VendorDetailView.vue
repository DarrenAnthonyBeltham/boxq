<script setup lang="ts">
import { ref, onMounted, computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import { promptDialog } from '../../composables/useDialog';

interface KycDoc {
    id: string;
    type: string;
    document_number?: string;
    issued_at?: string;
    expires_at?: string;
    status: string;
    verified_by?: string;
    notes?: string;
}

interface Dispute {
    id?: string;
    _id?: string;
    type: string;
    severity: string;
    status: string;
    description: string;
    resolution?: string;
    opened_by_name?: string;
    opened_at?: string;
}

interface Scorecard {
    overall_score: number;
    grade: string;
    otif_pct: number;
    quality_pct: number;
    avg_price_variance_pct: number;
    avg_response_hours: number;
    dispute_count: number;
    evaluated_pos_count: number;
}

interface VendorDetail {
    id: string;
    name: string;
    tax_id: string;
    email: string;
    address: string;
    payment_terms: string;
    status: string;
    compliance_status: string;
    block_reason?: string;
    kyc_documents: KycDoc[];
    scorecard_summary?: Scorecard | null;
    compliance_report?: { missing_required: string[]; expired_documents: unknown[]; expiring_soon_documents: unknown[] };
    disputes?: Dispute[];
}

const route = useRoute();
const router = useRouter();
const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();
const canManage = computed(() => ['admin', 'finance'].includes(authStore.userRole));

const vendor = ref<VendorDetail | null>(null);
const loading = ref(true);
const loadError = ref<string | null>(null);
const processing = ref(false);

const kycForm = ref({
    type: 'npwp',
    document_number: '',
    issued_at: '',
    expires_at: '',
    notes: '',
});
const kycFile = ref<File | null>(null);

const disputeForm = ref({
    type: 'quality',
    severity: 'medium',
    description: '',
});

const fetchVendor = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get(`/vendors/${route.params.id}`);
        vendor.value = res.data;
    } catch (error) {
        loadError.value = extractApiError(error, t('vendorDetail.loadError'));
    } finally {
        loading.value = false;
    }
};

const refreshScorecard = async () => {
    if (!vendor.value) return;
    processing.value = true;
    try {
        const res = await api.get(`/vendors/${vendor.value.id}/scorecard`);
        vendor.value.scorecard_summary = res.data;
        toast.success('Scorecard recalculated from live PO, GRN, Invoice & Dispute history.');
    } catch {
        toast.error('Failed to recalculate scorecard.');
    } finally {
        processing.value = false;
    }
};

const changeStatus = async (status: string) => {
    if (!vendor.value) return;
    let reason: string | undefined;
    if (status === 'blocked') {
        const promptVal = await promptDialog({
            title: 'Block Vendor',
            message: 'Enter the reason for blocking this vendor from receiving future purchase orders:',
            placeholder: 'e.g. Expired tax registration / quality breach',
            confirmLabel: 'Block Vendor',
            required: true,
        });
        if (!promptVal?.trim()) return;
        reason = promptVal.trim();
    }
    processing.value = true;
    try {
        await api.patch(`/vendors/${vendor.value.id}/status`, { status, reason });
        toast.success(`Vendor status updated to ${status}.`);
        await fetchVendor();
    } catch (e: unknown) {
        toast.error(extractApiError(e, 'Status update failed.'));
    } finally {
        processing.value = false;
    }
};

const onFileChange = (e: Event) => {
    const input = e.target as HTMLInputElement;
    kycFile.value = input.files?.[0] || null;
};

const uploadKyc = async () => {
    if (!vendor.value) return;
    processing.value = true;
    try {
        const fd = new FormData();
        fd.append('type', kycForm.value.type);
        if (kycForm.value.document_number) fd.append('document_number', kycForm.value.document_number);
        if (kycForm.value.issued_at) fd.append('issued_at', kycForm.value.issued_at);
        if (kycForm.value.expires_at) fd.append('expires_at', kycForm.value.expires_at);
        if (kycForm.value.notes) fd.append('notes', kycForm.value.notes);
        if (kycFile.value) fd.append('file', kycFile.value);

        await api.post(`/vendors/${vendor.value.id}/kyc`, fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        toast.success('KYC document recorded.');
        kycForm.value = { type: 'npwp', document_number: '', issued_at: '', expires_at: '', notes: '' };
        kycFile.value = null;
        const kycInput = document.getElementById('kycFileInput') as HTMLInputElement | null;
        if (kycInput) kycInput.value = '';
        await fetchVendor();
    } catch {
        toast.error('Failed to upload KYC document.');
    } finally {
        processing.value = false;
    }
};

const reviewDoc = async (docId: string, decision: 'verified' | 'rejected') => {
    if (!vendor.value) return;
    processing.value = true;
    try {
        await api.patch(`/vendors/${vendor.value.id}/kyc/${docId}`, { decision });
        toast.success(`Document marked ${decision}.`);
        await fetchVendor();
    } catch {
        toast.error('Failed to review document.');
    } finally {
        processing.value = false;
    }
};

const logDispute = async () => {
    if (!vendor.value) return;
    processing.value = true;
    try {
        await api.post(`/vendors/${vendor.value.id}/disputes`, disputeForm.value);
        toast.success('Dispute logged and scorecard updated.');
        disputeForm.value = { type: 'quality', severity: 'medium', description: '' };
        await fetchVendor();
    } catch {
        toast.error('Failed to log dispute.');
    } finally {
        processing.value = false;
    }
};

const resolveDispute = async (d: Dispute) => {
    if (!vendor.value) return;
    const id = d.id || d._id;
    if (!id) return;
    const resolution = await promptDialog({
        title: 'Resolve Vendor Dispute',
        message: 'Provide resolution notes for this dispute (or cancel to keep it open):',
        placeholder: 'e.g. Replacement units delivered and inspected',
        confirmLabel: 'Mark Resolved',
    });
    if (resolution === null) return;
    processing.value = true;
    try {
        await api.patch(`/vendors/${vendor.value.id}/disputes/${id}`, {
            status: 'resolved',
            resolution: resolution.trim() || 'Resolved by procurement team',
        });
        toast.success('Dispute resolved.');
        await fetchVendor();
    } catch {
        toast.error('Failed to resolve dispute.');
    } finally {
        processing.value = false;
    }
};

watch(() => route.params.id, (nextId, prevId) => {
    if (nextId && nextId !== prevId) {
        fetchVendor();
    }
});

onMounted(() => fetchVendor());
</script>

<script lang="ts">
export default { name: 'VendorDetailView' };
</script>

<template>
    <MainLayout>
        <div v-if="loadError" class="mb-3">
            <button @click="router.push('/vendors')" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i> {{ t('vendorDetail.back') }}
            </button>
        </div>

        <AsyncState :loading="loading" :error="loadError" @retry="fetchVendor">
        <div v-if="vendor">
            <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                <div class="d-flex align-items-center gap-3">
                    <button @click="router.push('/vendors')" class="btn btn-outline-secondary" :aria-label="t('vendorDetail.back')">
                        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                    </button>
                    <div>
                        <h3 class="fw-bold text-dark mb-0">
                            {{ vendor.name }}
                            <span class="badge ms-2 fs-6 text-uppercase" :class="vendor.status === 'preferred' ? 'bg-warning text-dark' : (vendor.status === 'blocked' ? 'bg-danger' : 'bg-success')">
                                {{ vendor.status }}
                            </span>
                            <span class="badge ms-1 fs-6 text-uppercase" :class="vendor.compliance_status === 'compliant' ? 'bg-success bg-opacity-10 text-success' : 'bg-warning bg-opacity-25 text-dark'">
                                KYC: {{ vendor.compliance_status.replace('_', ' ') }}
                            </span>
                        </h3>
                        <p class="text-muted small mb-0">{{ vendor.email }} • Tax ID: {{ vendor.tax_id }} • {{ vendor.payment_terms }}</p>
                    </div>
                </div>

                <div class="d-flex gap-2 flex-wrap" v-if="canManage">
                    <button @click="refreshScorecard" class="btn btn-outline-dark btn-sm fw-bold" :disabled="processing">
                        <i class="fa-solid fa-chart-simple me-1"></i>{{ t('vendorDetail.refreshScorecard') }}
                    </button>
                    <button v-if="vendor.status !== 'preferred'" @click="changeStatus('preferred')" class="btn btn-warning text-dark btn-sm fw-bold" :disabled="processing">
                        <i class="fa-solid fa-star me-1"></i>Mark Preferred
                    </button>
                    <button v-if="vendor.status !== 'approved'" @click="changeStatus('approved')" class="btn btn-outline-success btn-sm fw-bold" :disabled="processing">
                        Approve
                    </button>
                    <button v-if="vendor.status !== 'blocked'" @click="changeStatus('blocked')" class="btn btn-outline-danger btn-sm fw-bold" :disabled="processing">
                        <i class="fa-solid fa-ban me-1"></i>Block Vendor
                    </button>
                </div>
            </div>

            <div v-if="vendor.status === 'blocked'" class="alert alert-danger border-0 shadow-sm mb-4">
                <strong>Vendor Blocked:</strong> {{ vendor.block_reason || 'Blocked from receiving new purchase orders.' }}
            </div>

            <!-- Scorecard KPIs -->
            <div class="row g-3 mb-4" v-if="vendor.scorecard_summary">
                <div class="col-md-2">
                    <div class="card border-0 shadow-sm p-3 text-center">
                        <div class="small text-muted text-uppercase fw-bold">Overall</div>
                        <div class="fs-3 fw-bold text-primary">{{ vendor.scorecard_summary.overall_score }} <span class="badge bg-dark fs-6">{{ vendor.scorecard_summary.grade }}</span></div>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="card border-0 shadow-sm p-3 text-center">
                        <div class="small text-muted text-uppercase fw-bold">OTIF</div>
                        <div class="fs-4 fw-bold">{{ vendor.scorecard_summary.otif_pct }}%</div>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="card border-0 shadow-sm p-3 text-center">
                        <div class="small text-muted text-uppercase fw-bold">Quality</div>
                        <div class="fs-4 fw-bold text-success">{{ vendor.scorecard_summary.quality_pct }}%</div>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="card border-0 shadow-sm p-3 text-center">
                        <div class="small text-muted text-uppercase fw-bold">Price Var.</div>
                        <div class="fs-4 fw-bold">{{ vendor.scorecard_summary.avg_price_variance_pct }}%</div>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="card border-0 shadow-sm p-3 text-center">
                        <div class="small text-muted text-uppercase fw-bold">Response</div>
                        <div class="fs-4 fw-bold">{{ vendor.scorecard_summary.avg_response_hours }}h</div>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="card border-0 shadow-sm p-3 text-center">
                        <div class="small text-muted text-uppercase fw-bold">Disputes</div>
                        <div class="fs-4 fw-bold" :class="vendor.scorecard_summary.dispute_count > 0 ? 'text-danger' : 'text-dark'">{{ vendor.scorecard_summary.dispute_count }}</div>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <!-- KYC & Compliance -->
                <div class="col-lg-7">
                    <div class="card border-0 shadow-sm mb-4">
                        <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center">
                            <h6 class="fw-bold mb-0">{{ t('vendorDetail.kycDocuments') }}</h6>
                            <span v-if="vendor.compliance_report?.missing_required?.length" class="badge bg-warning text-dark">
                                Missing: {{ vendor.compliance_report.missing_required.join(', ') }}
                            </span>
                        </div>
                        <div class="card-body p-4">
                            <div v-if="canManage" class="bg-light p-3 rounded mb-4">
                                <h6 class="small text-uppercase fw-bold text-muted mb-2">Upload / Register KYC Document</h6>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-4">
                                        <select v-model="kycForm.type" class="form-select form-select-sm">
                                            <option value="npwp">NPWP (Tax ID)</option>
                                            <option value="siup">SIUP (Business License)</option>
                                            <option value="nib">NIB (Business ID)</option>
                                            <option value="bank_letter">Bank Verification Letter</option>
                                            <option value="tax_clearance">Tax Clearance (SKT/PKP)</option>
                                            <option value="other">Other</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <input v-model="kycForm.document_number" type="text" class="form-control form-control-sm" placeholder="Document #">
                                    </div>
                                    <div class="col-md-4">
                                        <input v-model="kycForm.expires_at" type="date" class="form-control form-control-sm" title="Expiry Date">
                                    </div>
                                    <div class="col-md-8">
                                        <input id="kycFileInput" type="file" @change="onFileChange" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png">
                                    </div>
                                    <div class="col-md-4">
                                        <button @click="uploadKyc" class="btn btn-dark btn-sm w-100 fw-bold" :disabled="processing">Upload KYC</button>
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="bg-light small text-uppercase text-muted">
                                    <tr><th>Type</th><th>Number</th><th>Expires</th><th>Status</th><th v-if="canManage" class="text-end">Review</th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="doc in vendor.kyc_documents" :key="doc.id">
                                        <td class="fw-bold text-uppercase small">{{ doc.type.replace('_', ' ') }}</td>
                                        <td class="font-monospace small">{{ doc.document_number || '—' }}</td>
                                        <td class="small text-muted">{{ doc.expires_at || 'No expiry' }}</td>
                                        <td><span class="badge" :class="doc.status === 'verified' ? 'bg-success' : (doc.status === 'rejected' ? 'bg-danger' : 'bg-warning text-dark')">{{ doc.status }}</span></td>
                                        <td v-if="canManage" class="text-end">
                                            <button v-if="doc.status !== 'verified'" @click="reviewDoc(doc.id, 'verified')" class="btn btn-sm btn-outline-success me-1">Verify</button>
                                            <button v-if="doc.status !== 'rejected'" @click="reviewDoc(doc.id, 'rejected')" class="btn btn-sm btn-outline-danger">Reject</button>
                                        </td>
                                    </tr>
                                    <tr v-if="!vendor.kyc_documents?.length"><td colspan="5" class="text-center py-3 text-muted small">No KYC documents uploaded yet.</td></tr>
                                </tbody>
                            </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Disputes -->
                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white py-3 px-4 fw-bold">{{ t('vendorDetail.disputes') }}</div>
                        <div class="card-body p-4">
                            <div v-if="canManage" class="bg-light p-3 rounded mb-3">
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <select v-model="disputeForm.type" class="form-select form-select-sm">
                                            <option value="quality">Quality</option>
                                            <option value="delivery">Delivery</option>
                                            <option value="pricing">Pricing</option>
                                            <option value="billing">Billing</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <select v-model="disputeForm.severity" class="form-select form-select-sm">
                                            <option value="low">Low Severity</option>
                                            <option value="medium">Medium Severity</option>
                                            <option value="high">High Severity</option>
                                        </select>
                                    </div>
                                </div>
                                <textarea v-model="disputeForm.description" class="form-control form-control-sm mb-2" rows="2" placeholder="Describe the issue (min 10 chars)..."></textarea>
                                <button @click="logDispute" class="btn btn-danger btn-sm w-100 fw-bold" :disabled="processing || disputeForm.description.length < 10">Log Dispute</button>
                            </div>

                            <div class="d-flex flex-column gap-2">
                                <div v-for="d in (vendor.disputes || [])" :key="d.id || d._id" class="p-3 border rounded small">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-bold text-uppercase">{{ d.type }} ({{ d.severity }})</span>
                                        <span class="badge" :class="d.status === 'resolved' ? 'bg-success' : 'bg-danger'">{{ d.status }}</span>
                                    </div>
                                    <p class="mb-1 text-dark">{{ d.description }}</p>
                                    <div v-if="d.resolution" class="text-success small">Resolution: {{ d.resolution }}</div>
                                    <button v-if="canManage && d.status !== 'resolved'" @click="resolveDispute(d)" class="btn btn-sm btn-outline-success mt-2" :disabled="processing">Mark Resolved</button>
                                </div>
                                <div v-if="!vendor.disputes?.length" class="text-muted text-center small py-3">No disputes recorded.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        </AsyncState>
    </MainLayout>
</template>
