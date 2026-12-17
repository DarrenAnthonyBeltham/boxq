<script setup lang="ts">
import { ref, onMounted, onUnmounted, computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import RequisitionComments from '../../components/RequisitionComments.vue';
import { useI18n } from '../../i18n';
import { confirmDialog } from '../../composables/useDialog';
import {
    downloadBlob,
    formatMoney,
    formatShortId,
    getFulfillmentStatusBadge,
    getFulfillmentStatusIcon,
    getRequisitionStatusBadge,
} from '../../utils/formatting';

interface RequisitionItem { name: string; price: number; qty: number; }
interface CostCenter { department: string; percentage: number; }
interface AuditLog { 
    id: string; 
    user_name: string; 
    action: string; 
    changes?: Record<string, Record<string, unknown>>; 
    created_at: string; 
    ip_address?: string;
}
interface Vendor { _id?: string; id?: string | number; name: string; email: string; status?: string; address?: string; tax_id?: string; terms?: string; payment_terms?: string; }
interface WorkflowDecision {
    user_id: string;
    user_name: string;
    decision: string;
    reason?: string;
    decided_at: string;
}
interface WorkflowStep {
    index: number;
    name: string;
    mode: string;
    quorum: string;
    quorum_count?: number;
    status: string;
    sla_due_at?: string | null;
    decisions?: WorkflowDecision[];
}
interface ApprovalWorkflow {
    rule_name: string;
    auto_approved: boolean;
    current_step_index: number | null;
    steps: WorkflowStep[];
}
interface AiApprovalSummary {
    requisition_id: string;
    risk_level: 'low' | 'medium' | 'high';
    pct_vs_median: number | null;
    headline: string;
    bullets: string[];
}
interface OcrExtractedLine {
    description: string;
    qty: number;
    unit_price: number;
    confidence: number;
    needs_review: boolean;
    matched_po_line_id?: string | null;
    matched_po_line_name?: string | null;
    match_score?: number;
}
interface FulfillmentHistoryEntry {
    status: string;
    actor?: string;
    carrier?: string | null;
    tracking_number?: string | null;
    expected_delivery_date?: string | null;
    notes?: string | null;
    timestamp?: string;
}
interface Requisition {
    id: number | string; _id?: string; user_id: string; requester: string; department: string; category?: string; justification: string;
    items: RequisitionItem[]; subtotal: number; has_tax: boolean; tax_amount: number; total_price: number;
    currency: string; exchange_rate: number; cost_centers: CostCenter[]; status: string; approval_stage?: string;
    po_number?: string | null;
    fulfillment_status?: string | null;
    shipping_carrier?: string | null;
    tracking_number?: string | null;
    expected_delivery_date?: string | null;
    shipped_at?: string | null;
    delivered_at?: string | null;
    fulfillment_notes?: string | null;
    fulfillment_history?: FulfillmentHistoryEntry[];
    approval_workflow?: ApprovalWorkflow | null;
    reason?: string; attachment?: string; is_over_budget?: boolean; budget_status?: string; invoice_attachment?: string;
    invoice_amount?: number; vendor_bank_code?: string; vendor_account_number?: string; vendor_account_name?: string;
    amount_paid?: number; remaining_idr?: number; paid_by?: string; paid_at?: string; reconciled_by?: string; reconciled_at?: string; created_at: string; vendor_email?: string;
    can?: { approve?: boolean; reject?: boolean; recall?: boolean; cancel?: boolean; pay?: boolean; update?: boolean; };
}

const route = useRoute();
const router = useRouter();
const toast = useToast();
const { t, translateStatus, translateFulfillment } = useI18n();
const requisition = ref<Requisition | null>(null);
const auditLogs = ref<AuditLog[]>([]);
const vendors = ref<Vendor[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const currentUser = ref({ id: '', _id: '', role: '', department: '' });

const isProcessing = ref(false);
const isRecalling = ref(false);
const isCancelling = ref(false);
const showFailedInvoiceEdit = ref(false);
const isSendingPo = ref(false);
const isDownloading = ref(false);
const isDownloadingFile = ref(false);
const previewUrl = ref<string | null>(null);
const previewMime = ref('');
const showRejectInput = ref(false);
const rejectReason = ref('');
const selectedVendorId = ref<string | number>('');
const invoiceFile = ref<File | null>(null);
const invoiceAmountInput = ref<number | null>(null);
const bankCodeInput = ref('');
const accountNumberInput = ref('');
const accountNameInput = ref('');
const isUploadingInvoice = ref(false);
const isAiScanning = ref(false);
const aiSummary = ref<AiApprovalSummary | null>(null);
const ocrExtractedLines = ref<OcrExtractedLine[]>([]);
const ocrLowConfidenceFields = ref<string[]>([]);
const ocrConfidences = ref<{ amount?: number; vendor_name?: number }>({});
const paymentNotes = ref('');
const partialPaymentAmount = ref<number | null>(null);
let pollingInterval: ReturnType<typeof setInterval> | null = null;

const auditLogPage = ref(1);
const auditLogsPerPage = 5;

const paginatedAuditLogs = computed(() => {
    const start = (auditLogPage.value - 1) * auditLogsPerPage;
    const end = start + auditLogsPerPage;
    return auditLogs.value.slice(start, end);
});

const totalAuditLogPages = computed(() => {
    return Math.ceil(auditLogs.value.length / auditLogsPerPage);
});

const prevLogPage = () => {
    if (auditLogPage.value > 1) auditLogPage.value--;
};

const nextLogPage = () => {
    if (auditLogPage.value < totalAuditLogPages.value) auditLogPage.value++;
};

const indonesianBanks = [
    { code: 'BCA', name: 'Bank Central Asia (BCA)' }, { code: 'MANDIRI', name: 'Bank Mandiri' },
    { code: 'BNI', name: 'Bank Negara Indonesia (BNI)' }, { code: 'BRI', name: 'Bank Rakyat Indonesia (BRI)' },
    { code: 'PERMATA', name: 'Bank Permata' }, { code: 'CIMB', name: 'CIMB Niaga' }
];

const loadAll = async () => {
    loading.value = true;
    loadError.value = null;
    await fetchRequisition();
    if (requisition.value) {
        await Promise.all([fetchAuditLogs(), fetchAiSummary()]);
        if (['finance', 'admin'].includes(currentUser.value.role)) {
            await fetchVendors();
        }
    }
};

const eligibleVendors = computed(() =>
    vendors.value.filter(v => !v.status || !['blocked', 'suspended'].includes(v.status))
);

watch(() => route.params.id, async (nextId, prevId) => {
    if (!nextId || nextId === prevId) return;
    if (pollingInterval) { clearInterval(pollingInterval); pollingInterval = null; }
    closeFilePreview();
    auditLogPage.value = 1;
    showRejectInput.value = false;
    showFailedInvoiceEdit.value = false;
    await loadAll();
});

onMounted(async () => {
    const userData = localStorage.getItem('user');
    if (userData) {
        try {
            currentUser.value = JSON.parse(userData);
        } catch {
            // ignore corrupted user payload
        }
    }
    await loadAll();
});

onUnmounted(() => {
    if (pollingInterval) clearInterval(pollingInterval);
    closeFilePreview();
});

const fetchVendors = async () => {
    try {
        const response = await api.get('/vendors', { params: { all: 1 } });
        vendors.value = Array.isArray(response.data) ? response.data : (response.data.data || []);
    } catch (error) {}
};

const fetchRequisition = async () => {
    try {
        const response = await api.get(`/requisitions/${route.params.id}`);
        requisition.value = response.data.data || response.data;
        loadError.value = null;
        const fallbackTarget = requisition.value?.currency === 'IDR'
            ? (requisition.value?.invoice_amount || requisition.value?.total_price || 0)
            : ((requisition.value?.invoice_amount || requisition.value?.total_price || 0) * (requisition.value?.exchange_rate || 1));
        const remainingIdr = typeof requisition.value?.remaining_idr === 'number'
            ? requisition.value.remaining_idr
            : Math.max(0, fallbackTarget - (requisition.value?.amount_paid || 0));
        partialPaymentAmount.value = Math.round(remainingIdr);

        if (requisition.value?.status === 'Processing Payment') {
            if (!pollingInterval) pollingInterval = setInterval(fetchRequisition, 3000);
        } else {
            if (pollingInterval) { clearInterval(pollingInterval); pollingInterval = null; }
        }
    } catch (error) {
        const message = extractApiError(error, t('req.loadError'));
        if (!pollingInterval) {
            loadError.value = message;
        }
    } finally {
        loading.value = false;
    }
};

const fetchAuditLogs = async () => {
    try {
        const response = await api.get(`/requisitions/${route.params.id}/audit-logs`);
        auditLogs.value = response.data;
    } catch (error) {
    }
};

const fetchAiSummary = async () => {
    try {
        const response = await api.get(`/ai/requisitions/${route.params.id}/summary`);
        aiSummary.value = response.data;
    } catch {
        aiSummary.value = null;
    }
};

const duplicateToDraft = async () => {
    if (!requisition.value) return;
    isProcessing.value = true;
    try {
        const res = await api.post(`/requisitions/${requisition.value._id || requisition.value.id}/duplicate`);
        toast.success('Duplicated into a new Draft requisition.');
        router.push(`/create?id=${res.data.id || res.data._id}`);
    } catch {
        toast.error('Failed to duplicate request.');
    } finally {
        isProcessing.value = false;
    }
};

const openFilePreview = async (type: 'request' | 'invoice') => {
    try {
        const res = await api.get(`/requisitions/${route.params.id}/file/${type}/preview`, { responseType: 'blob' });
        const mime = (res.headers['content-type'] as string) || 'application/pdf';
        previewMime.value = mime;
        previewUrl.value = window.URL.createObjectURL(new Blob([res.data], { type: mime }));
    } catch {
        toast.error('Failed to preview attachment.');
    }
};

const closeFilePreview = () => {
    if (previewUrl.value) {
        window.URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }
};

const assignVendorAndCreatePo = async () => {
    const vendor = vendors.value.find(v => (v._id || v.id) === selectedVendorId.value);
    if (!vendor) return;

    isProcessing.value = true;
    try {
        await api.post(`/requisitions/${route.params.id}/assign-vendor`, {
            vendor_id: String(vendor._id || vendor.id || ''),
            vendor_account_name: vendor.name,
            vendor_email: vendor.email,
            vendor_address: vendor.address,
            vendor_tax_id: vendor.tax_id,
            vendor_payment_terms: vendor.payment_terms || vendor.terms
        });
        toast.success("Vendor assigned and PO generated successfully!");
        await fetchRequisition();
        await fetchAuditLogs();
        auditLogPage.value = 1;
    } catch (error: unknown) {
        toast.error("Failed to assign vendor.");
    } finally {
        isProcessing.value = false;
    }
};

const downloadSecureFile = async (type: string) => {
    isDownloadingFile.value = true;
    try {
        toast.info("Securely fetching document...");
        const response = await api.get(`/requisitions/${route.params.id}/file/${type}`, { responseType: 'blob' });
        
        let filename = `${type}-${route.params.id}.pdf`;
        const disposition = response.headers['content-disposition'];
        if (disposition && disposition.indexOf('filename=') !== -1) {
            const matches = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(disposition);
            if (matches != null && matches[1]) { 
                filename = matches[1].replace(/['"]/g, '');
            }
        }

        downloadBlob(new Blob([response.data]), filename);
        toast.success("Document downloaded securely!");
    } catch (error) {
        toast.error("Failed to download document. You may not have permission.");
    } finally {
        isDownloadingFile.value = false;
    }
};

const downloadPo = async () => {
    isDownloading.value = true;
    try {
        toast.info("Generating PDF Document...");
        const reqId = String(route.params.id);
        const response = await api.get(`/requisitions/${reqId}/po`, { responseType: 'blob' });
        downloadBlob(new Blob([response.data], { type: 'application/pdf' }), `PO-${formatShortId(reqId)}.pdf`);
        toast.success("Purchase Order Downloaded!");
    } catch (error) {
        toast.error("Failed to generate PDF.");
    } finally {
        isDownloading.value = false;
    }
};

const emailPoToVendor = async () => {
    if (!requisition.value?.vendor_email) {
        toast.warning("Cannot email PO: Vendor email is missing.");
        return;
    }
    
    isSendingPo.value = true;
    try {
        await api.post(`/requisitions/${route.params.id}/send-po`);
        toast.success(`Purchase Order automatically emailed to ${requisition.value.vendor_email}`);
        await fetchAuditLogs();
        auditLogPage.value = 1;
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Failed to email vendor.'));
    } finally {
        isSendingPo.value = false;
    }
};

const hasVariance = computed(() => {
    if (!requisition.value || !requisition.value.invoice_amount) return false;
    return Math.abs(requisition.value.invoice_amount - requisition.value.total_price) > 0.01;
});

const canApprove = computed(() => {
    if (!requisition.value || requisition.value.status !== 'Pending') return false;
    if (typeof requisition.value.can?.approve === 'boolean') {
        return requisition.value.can.approve;
    }
    const role = currentUser.value.role;
    const stage = requisition.value.approval_stage;

    if (role === 'admin') return true;
    if (role === 'manager' && stage === 'Manager') return true;
    if (role === 'vp' && stage === 'VP') return true;
    if (role === 'finance' && stage === 'Finance Director') return true;

    return false;
});

const canEditDraft = computed(() => {
    if (!requisition.value || requisition.value.status !== 'Draft') return false;
    if (typeof requisition.value.can?.update === 'boolean') return requisition.value.can.update;
    const currentUserId = currentUser.value.id || currentUser.value._id;
    return requisition.value.user_id === currentUserId || currentUser.value.role === 'admin';
});

const canRecall = computed(() => {
    if (!requisition.value || requisition.value.status !== 'Pending') return false;
    if (typeof requisition.value.can?.recall === 'boolean') return requisition.value.can.recall;
    const currentUserId = currentUser.value.id || currentUser.value._id;
    return requisition.value.user_id === currentUserId;
});

const canCancel = computed(() => {
    if (!requisition.value) return false;
    return Boolean(requisition.value.can?.cancel);
});

const cancelRequisition = async () => {
    if (!requisition.value) return;
    const confirmed = await confirmDialog({
        title: 'Cancel Requisition',
        message: 'Are you sure you want to cancel this requisition? Committed budget will be released.',
        confirmText: 'Cancel Requisition',
        danger: true,
    });
    if (!confirmed) return;

    isCancelling.value = true;
    try {
        await api.post(`/requisitions/${route.params.id}/cancel`);
        toast.success('Requisition cancelled.');
        await fetchRequisition();
        await fetchAuditLogs();
        auditLogPage.value = 1;
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Failed to cancel requisition.'));
    } finally {
        isCancelling.value = false;
    }
};

const recallRequest = async () => {
    const confirmed = await confirmDialog({
        title: 'Recall to Draft',
        message: 'Are you sure you want to recall this request back to Draft mode so you can edit it?',
        confirmText: 'Recall to Draft',
    });
    if (!confirmed) return;

    isRecalling.value = true;
    try {
        await api.post(`/requisitions/${route.params.id}/recall`);
        toast.success("Request recalled to Draft.");
        router.push(`/create?id=${route.params.id}`);
    } catch {
        toast.error("Failed to recall request.");
        isRecalling.value = false;
    }
};

const updateStatus = async (newStatus: string) => {
    if (newStatus === 'Rejected' && !rejectReason.value) { 
        toast.warning("Please provide a reason for rejection."); 
        return; 
    }
    
    const payload: Record<string, string | number | null> = { 
        status: newStatus, 
        reason: newStatus === 'Rejected' ? rejectReason.value : null 
    };
    
    if (newStatus === 'Processing Payment') {
        if (!partialPaymentAmount.value || partialPaymentAmount.value <= 0) { 
            toast.warning("Invalid payment amount."); 
            return; 
        }
        if (hasVariance.value && !paymentNotes.value.trim()) {
            toast.warning("Please provide a justification note for the price variance before paying.");
            return;
        }
        payload.payment_amount = partialPaymentAmount.value;
        if (hasVariance.value) payload.reason = `Payment Note: ${paymentNotes.value}`;
    }
    
    isProcessing.value = true;
    try {
        await api.patch(`/requisitions/${route.params.id}/status`, payload);
        toast.success(`Requisition marked as ${newStatus}`);
        await fetchRequisition();
        await fetchAuditLogs();
        auditLogPage.value = 1;
        showRejectInput.value = false; rejectReason.value = ''; paymentNotes.value = '';
    } catch (error: unknown) {
        toast.error(extractApiError(error, 'Failed to update status.'));
    } finally {
        isProcessing.value = false;
    }
};

const handleInvoiceSelect = async (event: Event) => {
    const target = event.target as HTMLInputElement;
    invoiceFile.value = target.files?.[0] || null;

    if (!invoiceFile.value) return;

    isAiScanning.value = true;
    toast.info("AI is analyzing the document...");

    try {
        const formData = new FormData();
        formData.append('invoice', invoiceFile.value);

        const response = await api.post('/ocr/scan-invoice', formData, {
            headers: { 'Content-Type': 'multipart/form-data' }
        });

        let ocrData = response.data;

        if (ocrData?.status === 'processing' && ocrData?.job_id) {
            const maxAttempts = 15;
            for (let attempt = 0; attempt < maxAttempts; attempt++) {
                await new Promise(resolve => setTimeout(resolve, 1500));
                const pollResponse = await api.post('/ocr/poll-invoice', {
                    job_id: ocrData.job_id,
                    requisition_id: String(route.params.id),
                });
                if (pollResponse.data?.status === 'done') {
                    ocrData = pollResponse.data;
                    break;
                }
            }
        }

        if (ocrData?.amount) invoiceAmountInput.value = ocrData.amount;
        if (ocrData?.vendor_name) accountNameInput.value = ocrData.vendor_name;
        ocrExtractedLines.value = Array.isArray(ocrData?.line_items) ? ocrData.line_items : [];
        ocrLowConfidenceFields.value = Array.isArray(ocrData?.low_confidence_fields) ? ocrData.low_confidence_fields : [];
        ocrConfidences.value = ocrData?.confidences || {};

        if (ocrData?.amount || ocrData?.vendor_name || ocrExtractedLines.value.length > 0) {
            toast.success("AI extraction successful!");
        } else {
            toast.info("AI scan finished without clear fields. Please verify details manually.");
        }
    } catch (error) {
        toast.warning("AI couldn't read this document. Please enter details manually.");
    } finally {
        isAiScanning.value = false;
    }
};

const submitInvoice = async () => {
    if (!invoiceFile.value || !invoiceAmountInput.value || !bankCodeInput.value || !accountNumberInput.value || !accountNameInput.value) {
        toast.warning("Please complete all invoice and bank details."); 
        return;
    }
    isUploadingInvoice.value = true;
    try {
        const formData = new FormData();
        formData.append('invoice', invoiceFile.value);
        formData.append('invoice_amount', String(invoiceAmountInput.value));
        formData.append('vendor_bank_code', bankCodeInput.value);
        formData.append('vendor_account_number', accountNumberInput.value);
        formData.append('vendor_account_name', accountNameInput.value);
        await api.post(`/requisitions/${route.params.id}/invoice`, formData, { headers: { 'Content-Type': 'multipart/form-data' } });
        toast.success("Invoice and Vendor Bank details locked successfully!");
        await fetchRequisition();
        await fetchAuditLogs();
        auditLogPage.value = 1;
        invoiceFile.value = null; invoiceAmountInput.value = null; bankCodeInput.value = ''; accountNumberInput.value = ''; accountNameInput.value = '';
        const fileInput = document.getElementById('invoiceUpload') as HTMLInputElement; if (fileInput) fileInput.value = '';
    } catch (error) {
        toast.error("Failed to upload invoice.");
    } finally {
        isUploadingInvoice.value = false;
    }
};

const formatChanges = (changes?: Record<string, Record<string, unknown>> | null) => {
    if (!changes || typeof changes !== 'object') return [];
    
    const formatted: { field: string, old: string, new: string }[] = [];
    for (const key in changes) {
        const val = changes[key];
        if (key === 'items' || key === 'cost_centers') {
            formatted.push({ field: key, old: 'Previous Array', new: 'Updated Array' });
        } else {
            formatted.push({ 
                field: key, 
                old: String(val?.old ?? 'none'), 
                new: String(val?.new ?? 'none') 
            });
        }
    }
    return formatted;
};

const isApprovedMatch = computed(() => ['Approved', 'PO Created', 'Received', 'Processing Payment', 'Partially Paid', 'Paid', 'Reconciled'].includes(requisition.value?.status || ''));
const isPOMatch = computed(() => ['PO Created', 'Received', 'Processing Payment', 'Partially Paid', 'Paid', 'Reconciled'].includes(requisition.value?.status || ''));
const isGRNMatch = computed(() => ['Received', 'Processing Payment', 'Partially Paid', 'Paid', 'Reconciled'].includes(requisition.value?.status || ''));
const hasInvoice = computed(() => !!requisition.value?.invoice_attachment);
const canPay = computed(() => isApprovedMatch.value && isPOMatch.value && isGRNMatch.value && hasInvoice.value);
const canSubmitPayment = computed(() => canPay.value && !(hasVariance.value && paymentNotes.value.trim() === '') && (partialPaymentAmount.value && partialPaymentAmount.value > 0));

const getStatusBadge = (status: string) => getRequisitionStatusBadge(status);

const formatDate = (dateString: string) => new Date(dateString).toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' });
</script>

<script lang="ts"> export default { name: 'RequisitionDetail' } </script>

<template>
    <MainLayout>
        <div class="mb-4 d-flex justify-content-between align-items-start align-items-md-center flex-wrap gap-3">
            <div class="d-flex align-items-center gap-3">
                <button @click="router.push('/')" class="btn btn-outline-secondary" aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></button>
                <div><h3 class="fw-bold text-dark mb-0">{{ t('req.detailsTitle') }}</h3><p class="text-muted mb-0 small">{{ t('req.detailsSubtitle') }}</p></div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button v-if="isPOMatch && ['admin', 'finance'].includes(currentUser.role)" @click="emailPoToVendor" class="btn btn-dark shadow-sm" :disabled="isSendingPo"><span v-if="isSendingPo" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-envelope me-2"></i>{{ t('req.emailPoToVendor') }}</button>
                <button v-if="isPOMatch" @click="downloadPo" class="btn btn-outline-dark shadow-sm" :disabled="isDownloading"><span v-if="isDownloading" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-file-pdf me-2"></i>{{ t('req.downloadPo') }}</button>
                <button v-if="canApprove" @click="updateStatus('Approved')" class="btn btn-success fw-bold shadow-sm" :disabled="isProcessing"><span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-check me-1"></i> {{ t('req.approve') }}</button>
                <button v-if="canApprove" @click="showRejectInput = true" class="btn btn-danger fw-bold shadow-sm" :disabled="isProcessing"><i class="fa-solid fa-xmark me-1"></i> {{ t('req.reject') }}</button>
                <router-link v-if="canEditDraft && requisition" :to="`/create?id=${requisition._id || requisition.id}`" class="btn btn-primary fw-bold shadow-sm"><i class="fa-solid fa-pen-to-square me-2"></i>{{ t('req.editDraft') }}</router-link>
                <button v-if="canRecall" @click="recallRequest" class="btn btn-warning fw-bold shadow-sm" :disabled="isRecalling || isProcessing"><span v-if="isRecalling" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-rotate-left me-2"></i>{{ t('req.recallToDraft') }}</button>
                <button v-if="canCancel" @click="cancelRequisition" class="btn btn-outline-danger fw-bold shadow-sm" :disabled="isCancelling || isProcessing"><span v-if="isCancelling" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-ban me-2"></i>Cancel Request</button>
                <button v-if="requisition" @click="duplicateToDraft" class="btn btn-outline-secondary shadow-sm" :disabled="isProcessing"><i class="fa-regular fa-clone me-2"></i>{{ t('req.duplicateDraft') }}</button>
            </div>
        </div>

        <AsyncState :loading="loading" :error="loadError" @retry="loadAll">
        <div v-if="requisition" class="row">
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
                            <div>
                                <h5 class="fw-bold mb-1">Request by {{ requisition.requester }}</h5>
                                <span class="text-muted small">{{ requisition.department }} Department • {{ formatDate(requisition.created_at) }}</span>
                            </div>
                            <div class="text-end d-flex flex-column align-items-end gap-1">
                                <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                                    <span v-if="requisition.is_over_budget" class="badge bg-danger px-3 py-2 fs-6 shadow-sm border border-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i> OVER BUDGET</span>
                                    <span class="badge px-3 py-2 fs-6 shadow-sm border" :class="getStatusBadge(requisition.status)"><i v-if="requisition.status === 'Reconciled'" class="fa-solid fa-shield-halved me-1"></i>{{ translateStatus(requisition.status) }}</span>
                                </div>
                                <span v-if="requisition.status === 'Pending' && requisition.approval_stage" class="small text-muted fw-bold">Awaiting: {{ requisition.approval_stage }}</span>
                            </div>
                        </div>

                        <div class="mb-4"><h6 class="text-uppercase text-muted small fw-bold mb-2">Business Justification</h6><p class="mb-0 bg-light p-3 rounded text-dark">{{ requisition.justification }}</p></div>

                        <div v-if="requisition.attachment" class="mb-4">
                            <h6 class="text-uppercase text-muted small fw-bold mb-2">Attached Documentation</h6>
                            <div class="d-flex gap-2">
                                <button @click="openFilePreview('request')" class="btn btn-outline-dark btn-sm d-inline-flex align-items-center">
                                    <i class="fa-regular fa-eye me-2"></i> Preview
                                </button>
                                <button @click="downloadSecureFile('request')" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center" :disabled="isDownloadingFile">
                                    <span v-if="isDownloadingFile" class="spinner-border spinner-border-sm me-2"></span>
                                    <i v-else class="fa-solid fa-lock me-2"></i> Download Secure File
                                </button>
                            </div>
                        </div>

                        <h6 class="text-uppercase text-muted small fw-bold mb-3 mt-5">Line Items</h6>
                        <div class="table-responsive">
                            <table class="table table-bordered align-middle mb-0">
                                <thead class="bg-light"><tr><th class="small text-secondary">Item Name</th><th class="small text-secondary text-end" style="width: 120px;">Price</th><th class="small text-secondary text-center" style="width: 80px;">Qty</th><th class="small text-secondary text-end" style="width: 140px;">Total ({{ requisition.currency }})</th></tr></thead>
                                <tbody><tr v-for="(item, index) in requisition.items" :key="index"><td class="fw-medium">{{ item.name }}</td><td class="text-end text-muted">{{ formatMoney(item.price, requisition.currency) }}</td><td class="text-center">{{ item.qty }}</td><td class="text-end fw-bold">{{ formatMoney(item.price * item.qty, requisition.currency) }}</td></tr></tbody>
                                <tfoot>
                                    <tr class="bg-light"><td colspan="3" class="text-end fw-bold text-uppercase small text-secondary">Subtotal</td><td class="text-end fw-bold text-dark">{{ formatMoney(requisition.subtotal || 0, requisition.currency) }}</td></tr>
                                    <tr class="bg-light"><td colspan="3" class="text-end fw-bold text-uppercase small text-secondary border-top-0 pt-0">VAT / PPN (11%)</td><td class="text-end fw-bold text-dark border-top-0 pt-0">{{ formatMoney(requisition.tax_amount || 0, requisition.currency) }} <span v-if="requisition.has_tax === false" class="text-muted small ms-1">(Exempt)</span></td></tr>
                                    <tr class="bg-light"><td colspan="3" class="text-end fw-bold text-uppercase small text-secondary border-top-0 pt-0">Grand Total</td><td class="text-end fw-bold fs-5 text-primary border-top-0 pt-0">{{ formatMoney(requisition.total_price, requisition.currency) }}</td></tr>
                                    <tr v-if="requisition.currency === 'USD'" class="bg-light"><td colspan="4" class="text-end small text-muted border-top-0 pt-0">Converted: {{ formatMoney(requisition.total_price * requisition.exchange_rate, 'IDR') }} (Rate: {{ requisition.exchange_rate }})</td></tr>
                                </tfoot>
                            </table>
                        </div>
                        
                        <div v-if="requisition.cost_centers && requisition.cost_centers.length > 0" class="mt-4 border-top pt-4">
                            <h6 class="text-uppercase text-muted small fw-bold mb-3">Cost Center Allocation</h6>
                            <div class="d-flex flex-wrap gap-2"><span v-for="(cc, index) in requisition.cost_centers" :key="index" class="badge bg-light text-dark border p-2">{{ cc.department }} ({{ cc.percentage }}%)</span></div>
                        </div>

                        <div v-if="requisition.approval_workflow && requisition.approval_workflow.steps?.length" class="mt-4 border-top pt-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="text-uppercase text-muted small fw-bold mb-0">Approval Pipeline</h6>
                                <span class="badge bg-light text-dark border">{{ requisition.approval_workflow.rule_name }}</span>
                            </div>
                            <div class="d-flex flex-column gap-2">
                                <div
                                    v-for="step in requisition.approval_workflow.steps"
                                    :key="step.index"
                                    class="p-3 rounded border d-flex justify-content-between align-items-start"
                                    :class="step.status === 'approved' ? 'bg-success bg-opacity-10 border-success' : (step.status === 'rejected' ? 'bg-danger bg-opacity-10 border-danger' : (requisition.approval_workflow.current_step_index === step.index ? 'bg-primary bg-opacity-10 border-primary' : 'bg-light'))"
                                >
                                    <div>
                                        <div class="fw-bold small text-dark">
                                            {{ step.index + 1 }}. {{ step.name }}
                                            <span class="badge bg-white text-secondary border ms-1">{{ step.mode }}</span>
                                            <span v-if="step.mode === 'parallel'" class="badge bg-white text-secondary border ms-1">quorum: {{ step.quorum }}</span>
                                        </div>
                                        <div v-if="step.decisions && step.decisions.length > 0" class="small text-muted mt-1">
                                            <span v-for="(dec, dIdx) in step.decisions" :key="dIdx" class="me-2">
                                                <i class="fa-solid" :class="dec.decision === 'approved' ? 'fa-check text-success' : 'fa-xmark text-danger'"></i>
                                                {{ dec.user_name }}
                                            </span>
                                        </div>
                                        <div v-else-if="step.sla_due_at && step.status === 'pending'" class="small text-muted mt-1">
                                            SLA due: {{ formatDate(step.sla_due_at) }}
                                        </div>
                                    </div>
                                    <span
                                        class="badge text-uppercase"
                                        :class="step.status === 'approved' ? 'bg-success' : (step.status === 'rejected' ? 'bg-danger' : (step.status === 'skipped' ? 'bg-secondary' : 'bg-warning text-dark'))"
                                    >
                                        {{ step.status }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <RequisitionComments :requisition-id="String(requisition._id || requisition.id)" />

                <div class="card border-0 shadow-sm mb-4 boxq-cv-auto">
                    <div class="card-body p-4">
                        <h6 class="fw-bold text-dark mb-4"><i class="fa-solid fa-clock-rotate-left me-2"></i>{{ t('req.auditTrail') }}</h6>
                        <div v-if="auditLogs.length === 0" class="text-muted small">No activity recorded yet.</div>
                        <div v-else class="position-relative ms-2">
                            <div class="border-start border-2 position-absolute h-100" style="left: 6px; border-color: #e9ecef !important;"></div>
                            
                            <div v-for="log in paginatedAuditLogs" :key="log.id" class="position-relative mb-4 ps-4">
                                <div class="position-absolute bg-primary rounded-circle" style="width: 14px; height: 14px; left: 0; top: 4px; border: 3px solid white;"></div>
                                <div class="fw-bold text-dark small">{{ log.user_name }} <span class="badge bg-light text-secondary border ms-2">{{ log.action }}</span></div>
                                <div class="text-muted mb-2" style="font-size: 0.75rem;">{{ formatDate(log.created_at) }} <span v-if="log.ip_address"> • IP: {{ log.ip_address }}</span></div>
                                
                                <div v-if="log.changes" class="bg-light p-2 rounded border small">
                                    <div v-for="(change, idx) in formatChanges(log.changes)" :key="idx" class="d-flex align-items-center text-muted mb-1 last-mb-0" style="font-size: 0.7rem;">
                                        <span class="fw-bold text-secondary text-uppercase me-2" style="width: 80px;">{{ change.field }}</span>
                                        <span class="text-danger text-decoration-line-through me-2 text-truncate" style="max-width: 120px;">{{ change.old }}</span>
                                        <i class="fa-solid fa-arrow-right mx-2 text-secondary" style="font-size: 0.6rem;"></i>
                                        <span class="text-success fw-bold text-truncate" style="max-width: 120px;">{{ change.new }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="totalAuditLogPages > 1" class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
                            <span class="small text-muted">Page <strong>{{ auditLogPage }}</strong> of {{ totalAuditLogPages }}</span>
                            <div class="btn-group shadow-sm">
                                <button @click="prevLogPage" class="btn btn-light border btn-sm" :disabled="auditLogPage === 1"><i class="fa-solid fa-chevron-left"></i></button>
                                <button @click="nextLogPage" class="btn btn-light border btn-sm" :disabled="auditLogPage === totalAuditLogPages"><i class="fa-solid fa-chevron-right"></i></button>
                            </div>
                        </div>

                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                
                <!-- Fulfillment & Shipment Tracking Card -->
                <div v-if="isPOMatch" class="card border-0 shadow-sm mb-4 border-top border-primary border-3" data-testid="req-fulfillment-card">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3 gap-2 flex-wrap">
                            <h6 class="fw-bold text-dark mb-0">
                                <i class="fa-solid fa-truck-fast text-primary me-2"></i>{{ t('req.fulfillmentTitle') }}
                            </h6>
                            <span class="badge" :class="getFulfillmentStatusBadge(requisition.fulfillment_status || 'Pending')">
                                <i class="fa-solid me-1" :class="getFulfillmentStatusIcon(requisition.fulfillment_status || 'Pending')"></i>
                                {{ translateFulfillment(requisition.fulfillment_status || 'Pending') }}
                            </span>
                        </div>
                        <div v-if="requisition.po_number" class="small mb-2">
                            <span class="text-muted">{{ t('po.poNumber') }}: </span>
                            <span class="font-monospace fw-bold text-dark">{{ requisition.po_number }}</span>
                        </div>
                        <div class="small bg-light rounded p-3 mb-3">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">{{ t('fulfillment.carrier') }}</span>
                                <span class="fw-semibold text-dark">{{ requisition.shipping_carrier || '—' }}</span>
                            </div>
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted">{{ t('fulfillment.trackingNumber') }}</span>
                                <span class="font-monospace fw-semibold text-dark">{{ requisition.tracking_number || '—' }}</span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">{{ t('fulfillment.expectedDelivery') }}</span>
                                <span class="fw-semibold text-dark">{{ requisition.expected_delivery_date || '—' }}</span>
                            </div>
                            <div v-if="requisition.fulfillment_notes" class="mt-2 pt-2 border-top text-muted">
                                {{ requisition.fulfillment_notes }}
                            </div>
                        </div>
                        <div v-if="requisition.fulfillment_history && requisition.fulfillment_history.length > 0">
                            <div class="text-uppercase small fw-bold text-muted mb-2">{{ t('fulfillment.timeline') }}</div>
                            <div v-for="(ev, idx) in requisition.fulfillment_history" :key="idx" class="small border-start border-2 border-primary ps-2 mb-2">
                                <div class="fw-semibold text-dark">
                                    {{ translateFulfillment(ev.status) }}
                                    <span v-if="ev.actor" class="text-muted fw-normal">• {{ ev.actor }}</span>
                                </div>
                                <div v-if="ev.tracking_number" class="font-monospace text-muted" style="font-size: 0.72rem;">
                                    {{ ev.carrier ? `${ev.carrier}: ` : '' }}{{ ev.tracking_number }}
                                </div>
                                <div v-if="ev.timestamp" class="text-muted" style="font-size: 0.72rem;">{{ formatDate(ev.timestamp) }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="aiSummary"
                    class="card border-0 shadow-sm mb-4 border-top border-3"
                    :class="aiSummary.risk_level === 'high' ? 'border-danger' : (aiSummary.risk_level === 'medium' ? 'border-warning' : 'border-info')"
                >
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold text-dark mb-0"><i class="fa-solid fa-wand-magic-sparkles text-primary me-2"></i>{{ t('req.aiApprovalBrief') }}</h6>
                            <span
                                class="badge text-uppercase"
                                :class="aiSummary.risk_level === 'high' ? 'bg-danger' : (aiSummary.risk_level === 'medium' ? 'bg-warning text-dark' : 'bg-success')"
                            >
                                {{ aiSummary.risk_level }} risk
                            </span>
                        </div>
                        <p class="small fw-semibold text-dark mb-2">{{ aiSummary.headline }}</p>
                        <ul v-if="aiSummary.bullets.length > 1" class="small text-muted mb-0 ps-3">
                            <li v-for="(bullet, bIdx) in aiSummary.bullets.slice(1)" :key="bIdx" class="mb-1">{{ bullet }}</li>
                        </ul>
                    </div>
                </div>

                <div v-if="requisition.status === 'Approved' && ['finance', 'admin'].includes(currentUser.role)" class="card border-0 shadow-sm mb-4 border-top border-dark border-3 bg-light">
                    <div class="card-body p-4">
                        <h6 class="fw-bold text-dark mb-2"><i class="fa-solid fa-building-circle-check me-2"></i>Assign Vendor & Generate PO</h6>
                        <p class="small text-muted mb-3">Select an approved vendor from the directory to fulfill this request. This will officially create the Purchase Order.</p>
                        
                        <select v-model="selectedVendorId" class="form-select mb-3 shadow-sm border-0">
                            <option value="" disabled>Select an Approved Vendor...</option>
                            <option v-for="v in eligibleVendors" :key="v._id || v.id" :value="v._id || v.id">{{ v.name }} ({{ v.email }})</option>
                        </select>
                        
                        <button @click="assignVendorAndCreatePo" class="btn btn-dark w-100 fw-bold shadow-sm" :disabled="!selectedVendorId || isProcessing">
                            <span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span>
                            <span v-else><i class="fa-solid fa-file-contract me-2"></i> Lock Vendor & Create PO</span>
                        </button>
                    </div>
                </div>

                <div v-if="canApprove" class="card border-0 shadow-sm mb-4 border-top border-primary border-3">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3">{{ requisition.approval_stage }} Action Required</h6>
                        <p class="small text-muted mb-4">Review the justification and attached files before making a decision.</p>
                        <div v-if="!showRejectInput" class="d-flex gap-2">
                            <button @click="updateStatus('Approved')" class="btn btn-success flex-grow-1 fw-bold" :disabled="isProcessing"><span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-check me-1"></i> Approve</button>
                            <button @click="showRejectInput = true" class="btn btn-outline-danger flex-grow-1 fw-bold" :disabled="isProcessing"><i class="fa-solid fa-xmark me-1"></i> Reject</button>
                        </div>
                        <div v-else>
                            <label class="form-label small fw-bold text-danger">Reason for Rejection</label>
                            <textarea v-model="rejectReason" class="form-control mb-3" rows="3" placeholder="Explain why this was rejected..." required></textarea>
                            <div class="d-flex gap-2">
                                <button @click="updateStatus('Rejected')" class="btn btn-danger flex-grow-1" :disabled="isProcessing || !rejectReason"><span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span>Confirm Reject</button>
                                <button @click="showRejectInput = false" class="btn btn-light text-muted" :disabled="isProcessing">Cancel</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-if="['Approved', 'PO Created', 'Received', 'Processing Payment', 'Partially Paid', 'Paid', 'Payment Failed', 'Reconciled'].includes(requisition.status) && ['finance', 'admin'].includes(currentUser.role)" class="card border-0 shadow-sm mb-4 border-top border-dark border-3">
                    <div class="card-body p-4">
                        <div v-if="requisition.status === 'Reconciled'" class="alert alert-success border-0 mb-0 text-start shadow-sm bg-success bg-opacity-25">
                            <div class="d-flex align-items-center mb-3 border-bottom border-success border-opacity-50 pb-3"><div class="bg-success text-white rounded-circle d-flex justify-content-center align-items-center me-3 flex-shrink-0" style="width: 42px; height: 42px;"><i class="fa-solid fa-shield-halved fs-5"></i></div><div><h6 class="fw-bold text-success mb-0">Fully Reconciled</h6><span class="small text-dark">Verified against Bank Statements.</span></div></div>
                            <div class="small text-dark"><div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">Reconciled By:</span><span class="fw-bold">{{ requisition.reconciled_by }}</span></div><div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">Date:</span><span class="fw-bold">{{ requisition.reconciled_at ? formatDate(requisition.reconciled_at) : 'N/A' }}</span></div></div>
                        </div>

                        <div v-else-if="requisition.status === 'Paid'" class="alert alert-success border-0 mb-0 text-start shadow-sm bg-success bg-opacity-10">
                            <div class="d-flex align-items-center mb-3 border-bottom border-success border-opacity-25 pb-3"><div class="bg-success text-white rounded-circle d-flex justify-content-center align-items-center me-3" style="width: 42px; height: 42px;"><i class="fa-solid fa-check-double fs-5"></i></div><div><h6 class="fw-bold text-success mb-0">Payment Complete</h6><span class="small text-muted">Lifecycle closed successfully.</span></div></div>
                            <div class="small text-dark">
                                <div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">Processed By:</span><span class="fw-bold">{{ requisition.paid_by || 'Unknown' }}</span></div>
                                <div class="d-flex justify-content-between mb-2"><span class="text-muted fw-bold">Bank Reference:</span><span class="fw-bold">{{ requisition.vendor_bank_code }} - {{ requisition.vendor_account_number }}</span></div>
                                <div class="d-flex justify-content-between align-items-center mt-3 border-top pt-2 border-success border-opacity-25"><span class="text-muted fw-bold">Final Amount Paid:</span><span class="fw-bold fs-6 text-success">{{ formatMoney(requisition.amount_paid, 'IDR') }}</span></div>
                            </div>
                            <div v-if="['finance', 'admin'].includes(currentUser.role)" class="mt-4 pt-3 border-top"><button @click="updateStatus('Reconciled')" class="btn btn-dark w-100 fw-bold shadow-sm" :disabled="isProcessing"><span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-file-signature me-2"></i> Mark as Reconciled</button><p class="small text-muted text-center mt-2 mb-0">Click only after verifying the bank statement.</p></div>
                        </div>
                        
                        <div v-else-if="requisition.status === 'Processing Payment'" class="alert alert-warning border-0 mb-0 text-start shadow-sm bg-warning bg-opacity-10">
                            <div class="d-flex align-items-center mb-3 border-bottom border-warning border-opacity-50 pb-3"><div class="spinner-border text-warning me-3" role="status"></div><div><h6 class="fw-bold text-dark mb-0">Processing Transfer...</h6><span class="small text-muted">Awaiting confirmation from Xendit.</span></div></div>
                            <div class="small text-dark"><p class="mb-0">The bank transfer to <strong>{{ requisition.vendor_bank_code }}</strong> (Account: {{ requisition.vendor_account_number }}) has been initiated. This screen will update automatically.</p></div>
                        </div>

                        <div v-else-if="requisition.status === 'Payment Failed'" class="alert alert-danger border-0 mb-0 text-start shadow-sm bg-danger bg-opacity-10">
                            <div class="d-flex align-items-center mb-3 border-bottom border-danger border-opacity-25 pb-3"><div class="bg-danger text-white rounded-circle d-flex justify-content-center align-items-center me-3" style="width: 42px; height: 42px;"><i class="fa-solid fa-triangle-exclamation fs-5"></i></div><div><h6 class="fw-bold text-danger mb-0">Bank Transfer Failed</h6><span class="small text-muted">Verify vendor bank details and retry payment.</span></div></div>
                            <div class="small text-dark mb-2">
                                <strong>Current Bank:</strong> {{ requisition.vendor_bank_code || '—' }} · {{ requisition.vendor_account_number || '—' }} ({{ requisition.vendor_account_name || '—' }})
                            </div>
                            <button type="button" @click="showFailedInvoiceEdit = !showFailedInvoiceEdit" class="btn btn-outline-dark btn-sm w-100 mb-2 fw-bold">
                                <i class="fa-solid fa-pen me-1"></i>{{ showFailedInvoiceEdit ? 'Hide Bank / Invoice Update' : 'Update Vendor Bank & Re-upload Invoice' }}
                            </button>
                            <div v-if="showFailedInvoiceEdit" class="bg-white rounded p-2 border mb-3 d-flex flex-column gap-2">
                                <input type="number" v-model="invoiceAmountInput" class="form-control form-control-sm" placeholder="Invoice Total" step="0.01" min="0.01">
                                <select v-model="bankCodeInput" class="form-select form-select-sm"><option value="" disabled>Select Bank...</option><option v-for="bank in indonesianBanks" :key="bank.code" :value="bank.code">{{ bank.name }}</option></select>
                                <input type="text" v-model="accountNumberInput" class="form-control form-control-sm" placeholder="Account Number">
                                <input type="text" v-model="accountNameInput" class="form-control form-control-sm" placeholder="Account Name">
                                <input type="file" @change="handleInvoiceSelect" class="form-control form-control-sm" accept=".pdf,.jpg,.png">
                                <button type="button" @click="submitInvoice" class="btn btn-dark btn-sm fw-bold" :disabled="!invoiceFile || !invoiceAmountInput || !bankCodeInput || !accountNumberInput || !accountNameInput || isUploadingInvoice">
                                    Save Updated Bank &amp; Invoice
                                </button>
                            </div>
                            <div v-if="hasVariance" class="mb-2">
                                <textarea v-model="paymentNotes" class="form-control form-control-sm border-warning bg-white" rows="2" placeholder="Price variance note required before retry..."></textarea>
                            </div>
                            <button @click="updateStatus('Processing Payment')" class="btn btn-danger w-100 fw-bold py-2 shadow-sm mt-1" :disabled="isProcessing || (hasVariance && !paymentNotes.trim())"><span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-rotate-right me-2"></i> Retry Payment</button>
                        </div>
                        
                        <div v-else>
                            <h6 class="fw-bold mb-1">Financial Processing</h6><p class="small text-muted mb-4">Complete the 3-Way Match before remitting funds.</p>
                            <div class="bg-light rounded p-3 mb-4">
                                <h6 class="text-uppercase small fw-bold text-secondary mb-3">The 3-Way Match</h6>
                                <div class="d-flex align-items-center mb-2" :class="isApprovedMatch ? 'text-success' : 'text-muted'"><i class="fa-solid me-3 fs-5" :class="isApprovedMatch ? 'fa-circle-check' : 'fa-circle'"></i><div><div class="fw-bold small">Requisition Approved</div><div class="small opacity-75" style="font-size: 0.75rem;">Authorized by Management</div></div></div>
                                <div class="d-flex align-items-center mb-2" :class="isPOMatch ? 'text-success' : 'text-muted'"><i class="fa-solid me-3 fs-5" :class="isPOMatch ? 'fa-circle-check' : 'fa-circle'"></i><div><div class="fw-bold small">Purchase Order Created</div><div class="small opacity-75" style="font-size: 0.75rem;">Assigned to Vendor</div></div></div>
                                <div class="d-flex align-items-center" :class="isGRNMatch ? 'text-success' : 'text-muted'"><i class="fa-solid me-3 fs-5" :class="isGRNMatch ? 'fa-circle-check' : 'fa-circle'"></i><div><div class="fw-bold small">Goods Received Note (GRN)</div><div class="small opacity-75" style="font-size: 0.75rem;">Items confirmed on-site</div></div></div>
                            </div>

                            <div class="mb-4">
                                <h6 class="text-uppercase small fw-bold text-secondary mb-2">Vendor Invoice & Bank Details</h6>
                                <div v-if="hasInvoice" class="d-flex align-items-center justify-content-between p-2 border rounded bg-success bg-opacity-10 border-success mb-2">
                                    <div class="d-flex align-items-center text-success">
                                        <i class="fa-solid fa-file-invoice fs-4 me-2"></i>
                                        <div>
                                            <span class="small fw-bold d-block mb-1">Total: {{ formatMoney(requisition.invoice_amount, requisition.currency) }}</span>
                                            <span class="small opacity-75 d-block">{{ requisition.vendor_bank_code }} - {{ requisition.vendor_account_number }}</span>
                                        </div>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <button @click="openFilePreview('invoice')" class="btn btn-sm btn-outline-success">
                                            <i class="fa-regular fa-eye me-1"></i> Preview
                                        </button>
                                        <button @click="downloadSecureFile('invoice')" class="btn btn-sm btn-success" :disabled="isDownloadingFile">
                                            <span v-if="isDownloadingFile" class="spinner-border spinner-border-sm me-1"></span>
                                            <i v-else class="fa-solid fa-lock me-1"></i> Download
                                        </button>
                                    </div>
                                </div>
                                <div v-else class="d-flex flex-column gap-2 mt-2">
                                    <div>
                                        <label class="form-label small fw-bold text-muted mb-1">Invoice Total</label>
                                        <input type="number" v-model="invoiceAmountInput" class="form-control form-control-sm" placeholder="0.00" step="0.01" min="0.01">
                                    </div>
                                    <div>
                                        <label class="form-label small fw-bold text-muted mb-1">Bank Code</label>
                                        <select v-model="bankCodeInput" class="form-select form-select-sm"><option value="" disabled>Select Bank...</option><option v-for="bank in indonesianBanks" :key="bank.code" :value="bank.code">{{ bank.name }}</option></select>
                                    </div>
                                    <div>
                                        <label class="form-label small fw-bold text-muted mb-1">Account Number</label>
                                        <input type="text" v-model="accountNumberInput" class="form-control form-control-sm" placeholder="e.g. 1234567890">
                                    </div>
                                    <div>
                                        <label class="form-label small fw-bold text-muted mb-1">Account Name</label>
                                        <input type="text" v-model="accountNameInput" class="form-control form-control-sm" placeholder="Vendor Entity Name">
                                    </div>
                                    
                                    <div class="input-group input-group-sm mt-2 position-relative">
                                        <input type="file" id="invoiceUpload" @change="handleInvoiceSelect" class="form-control" accept=".pdf,.jpg,.png" :disabled="isAiScanning">
                                        
                                        <button @click="submitInvoice" class="btn btn-dark" type="button" :disabled="!invoiceFile || !invoiceAmountInput || !bankCodeInput || !accountNumberInput || !accountNameInput || isUploadingInvoice || isAiScanning">
                                            <span v-if="isUploadingInvoice" class="spinner-border spinner-border-sm" role="status"></span>
                                            <span v-else>Upload & Lock</span>
                                        </button>

                                        <div v-if="isAiScanning" class="position-absolute start-0 top-0 w-100 h-100 bg-white bg-opacity-75 d-flex align-items-center justify-content-center z-1" style="border-radius: 4px;">
                                            <span class="spinner-grow spinner-grow-sm text-primary me-2"></span>
                                            <span class="small fw-bold text-primary">AI Analyzing Document...</span>
                                        </div>
                                    </div>

                                    <div v-if="ocrLowConfidenceFields.length > 0" class="alert alert-warning py-2 px-2 mb-0 small mt-2">
                                        <i class="fa-solid fa-triangle-exclamation me-1"></i>
                                        Low OCR confidence on: <strong>{{ ocrLowConfidenceFields.join(', ') }}</strong> — please verify before locking.
                                    </div>

                                    <div v-if="ocrExtractedLines.length > 0" class="border rounded bg-light p-2 mt-2">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <span class="small fw-bold text-dark"><i class="fa-solid fa-robot text-primary me-1"></i>OCR Extracted Lines ({{ ocrExtractedLines.length }})</span>
                                            <span v-if="ocrConfidences.amount !== undefined" class="badge bg-white text-secondary border">Total conf: {{ Math.round(ocrConfidences.amount * 100) }}%</span>
                                        </div>
                                        <div
                                            v-for="(line, lIdx) in ocrExtractedLines"
                                            :key="lIdx"
                                            class="p-2 rounded mb-1 small border"
                                            :class="line.needs_review ? 'bg-warning bg-opacity-25 border-warning' : 'bg-white'"
                                        >
                                            <div class="d-flex justify-content-between align-items-center">
                                                <span class="fw-bold text-truncate" style="max-width: 170px;">{{ line.description }}</span>
                                                <span class="badge" :class="line.needs_review ? 'bg-warning text-dark' : 'bg-success'">
                                                    {{ Math.round(line.confidence * 100) }}%
                                                </span>
                                            </div>
                                            <div class="text-muted" style="font-size: 0.72rem;">
                                                Qty {{ line.qty }} × {{ line.unit_price.toLocaleString() }}
                                                <span v-if="line.matched_po_line_name" class="text-primary fw-semibold d-block">
                                                    ↔ PO Match: {{ line.matched_po_line_name }} ({{ Math.round((line.match_score || 0) * 100) }}%)
                                                </span>
                                            </div>
                                        </div>
                                    </div>

                                </div>
                            </div>

                            <div v-if="canPay" class="mt-3">
                                <div class="d-flex justify-content-between mb-2 small fw-bold"><span class="text-muted">Total Paid to Date:</span><span class="text-primary">{{ formatMoney(requisition.amount_paid || 0, 'IDR') }}</span></div>
                                <div class="input-group mb-3 shadow-sm"><span class="input-group-text bg-white text-dark fw-bold">Pay Now (Rp)</span><input type="number" v-model="partialPaymentAmount" class="form-control fw-bold text-end" step="1" min="1"></div>
                                <div v-if="hasVariance" class="alert alert-warning border-warning border-2 bg-warning bg-opacity-10 p-3 mb-3"><h6 class="fw-bold text-dark mb-1"><i class="fa-solid fa-triangle-exclamation text-warning me-2"></i>Price Variance Detected</h6><p class="small text-muted mb-2">The uploaded invoice amount differs from the requested total. Please provide a justification.</p><textarea v-model="paymentNotes" class="form-control border-warning shadow-sm bg-white" rows="2" placeholder="Explain the price difference..." required></textarea></div>
                                <button @click="updateStatus('Processing Payment')" class="btn btn-primary w-100 fw-bold py-3 text-white transition-all shadow-sm" :disabled="isProcessing || !canSubmitPayment"><span v-if="isProcessing" class="spinner-border spinner-border-sm me-2"></span><i v-else class="fa-solid fa-money-bill-transfer me-2"></i> Initiate Transfer to {{ requisition.vendor_bank_code }}</button>
                            </div>
                            <button v-else class="btn btn-secondary w-100 fw-bold py-3 text-white transition-all disabled"><i class="fa-solid fa-lock me-2"></i> Complete Match to Pay</button>
                        </div>
                    </div>
                </div>

                <div v-if="requisition.reason" class="card border-0 shadow-sm" :class="requisition.status === 'Rejected' ? 'bg-danger bg-opacity-10' : 'bg-success bg-opacity-10'">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-2" :class="requisition.status === 'Rejected' ? 'text-danger' : 'text-success'"><i class="fa-solid me-2" :class="requisition.status === 'Rejected' ? 'fa-circle-exclamation' : 'fa-comment-dots'"></i>{{ requisition.status === 'Rejected' ? 'Rejection Notes' : 'Approval & Payment Notes' }}</h6>
                        <p class="small mb-0 text-dark">{{ requisition.reason }}</p>
                    </div>
                </div>
            </div>
        </div>
        </AsyncState>
        <!-- Inline Attachment Preview Modal -->
        <div v-if="previewUrl" class="modal-backdrop fade show" style="opacity: 0.6;"></div>
        <div v-if="previewUrl" class="modal d-block" tabindex="-1" @click.self="closeFilePreview">
            <div class="modal-dialog modal-xl modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Document Preview</h5>
                        <button type="button" class="btn-close btn-close-white" @click="closeFilePreview"></button>
                    </div>
                    <div class="modal-body p-0 bg-light text-center" style="height: 75vh;">
                        <iframe v-if="previewMime.includes('pdf')" :src="previewUrl" class="w-100 h-100 border-0"></iframe>
                        <img v-else :src="previewUrl" alt="Attachment preview" class="img-fluid h-100" style="object-fit: contain;" />
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
<style scoped>
.last-mb-0:last-child {
    margin-bottom: 0 !important;
}
</style>