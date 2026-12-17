<script setup lang="ts">
import { ref, reactive, computed, onMounted, watch } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import { useI18n } from '../../i18n';
import { promptDialog } from '../../composables/useDialog';
import { formatMoney } from '../../utils/formatting';

interface Product {
    _id?: string;
    id?: string;
    name: string;
    sku: string;
    price: number;
}

interface DraftItem {
    name: string;
    price: number;
    qty: number;
}

interface CostCenter {
    department: string;
    percentage: number;
}

const router = useRouter();
const route = useRoute();
const toast = useToast();
const { t } = useI18n();
const draftId = computed(() => route.query.id as string | undefined);
const cloneId = computed(() => route.query.clone_id as string | undefined);
const prefillProductId = computed(() => route.query.product_id as string | undefined);

interface PurchaseTemplate {
    id?: string;
    _id?: string;
    name: string;
    category?: string;
    currency: string;
    has_tax: boolean;
    justification?: string;
    items: DraftItem[];
    cost_centers?: CostCenter[];
}

interface VendorRecommendation {
    vendor_id: string;
    name: string;
    email: string;
    status: string;
    compliance_status: string;
    recommendation_score: number;
    reasons: string[];
}

const templates = ref<PurchaseTemplate[]>([]);
const selectedTemplateId = ref('');
const vendorRecs = ref<VendorRecommendation[]>([]);
const loadingVendorRecs = ref(false);
const showVendorRecs = ref(false);
const contractPriceCheck = ref<{
    has_violations: boolean;
    total_potential_savings: number;
    lines: { name: string; has_contract: boolean; violation: boolean; agreed_unit_price?: number; requested_unit_price?: number; vendor_name?: string; contract_number?: string }[];
} | null>(null);
const showRecurringModal = ref(false);
const isSavingRecurring = ref(false);
const defaultIdrRate = ref(15500);
const recurringForm = ref({
    name: '',
    frequency: 'monthly',
    next_run_at: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10),
    auto_submit: false,
});

const currentUser = ref({
    name: 'Loading...',
    department: 'Loading...'
});

const products = ref<Product[]>([]);
const attachmentFile = ref<File | null>(null);

const availableDepartments = ['Engineering', 'HR', 'Finance', 'IT', 'Marketing', 'Sales', 'Operations'];
const availableCategories = ['General', 'Hardware', 'Software', 'Office Supplies', 'Cloud & SaaS', 'Travel', 'Professional Services'];

const form = reactive({
    category: 'General',
    justification: '',
    currency: 'USD',
    exchange_rate: 15500,
    has_tax: true,
    items: [
        { productId: '', name: '', price: 0, qty: 1, isCustom: false }
    ],
    cost_centers: [] as CostCenter[]
});

const budget = ref({
    limit: 0,
    committed: 0,
    spent: 0,
    used: 0,
    remaining: 0,
    utilization_pct: 0,
    soft_threshold_pct: 80,
    hard_threshold_pct: 100,
    enforcement_mode: 'hard_block',
});

const refreshBudget = async () => {
    try {
        const res = await api.get('/budget/current', {
            params: { category: form.category || undefined },
        });
        budget.value = {
            limit: res.data.limit ?? 0,
            committed: res.data.committed ?? 0,
            spent: res.data.spent ?? 0,
            used: res.data.used ?? ((res.data.committed ?? 0) + (res.data.spent ?? 0)),
            remaining: res.data.remaining ?? 0,
            utilization_pct: res.data.utilization_pct ?? 0,
            soft_threshold_pct: res.data.soft_threshold_pct ?? 80,
            hard_threshold_pct: res.data.hard_threshold_pct ?? 100,
            enforcement_mode: res.data.enforcement_mode ?? 'hard_block',
        };
    } catch {
        // Keep defaults if unavailable.
    }
};

watch(() => form.category, () => {
    refreshBudget();
});

const resetFormToDefaults = () => {
    form.category = 'General';
    form.justification = '';
    form.currency = 'USD';
    form.exchange_rate = defaultIdrRate.value;
    form.has_tax = true;
    form.items = [{ productId: '', name: '', price: 0, qty: 1, isCustom: false }];
    form.cost_centers = [{ department: currentUser.value.department !== 'Loading...' ? currentUser.value.department : 'Engineering', percentage: 100 }];
    attachmentFile.value = null;
    contractPriceCheck.value = null;
    errorMessage.value = '';
};

const loadRouteTarget = async () => {
    resetFormToDefaults();
    const targetId = draftId.value || cloneId.value;
    if (targetId) {
        try {
            const targetResponse = await api.get(`/requisitions/${targetId}`);
            const targetData = targetResponse.data;

            form.category = targetData.category || 'General';
            form.justification = targetData.justification || '';
            form.currency = targetData.currency || 'USD';
            form.exchange_rate = Number(targetData.exchange_rate) > 0 ? Number(targetData.exchange_rate) : defaultIdrRate.value;
            form.has_tax = targetData.has_tax !== undefined ? targetData.has_tax : true;

            if (targetData.items && targetData.items.length > 0) {
                form.items = targetData.items.map((item: DraftItem) => {
                    const matchedProduct = products.value.find(p => p.name === item.name);
                    return {
                        productId: matchedProduct ? (matchedProduct._id || matchedProduct.id || 'custom') : 'custom',
                        name: item.name || '',
                        price: item.price || 0,
                        qty: item.qty || 1,
                        isCustom: !matchedProduct
                    };
                });
            }

            if (targetData.cost_centers && targetData.cost_centers.length > 0) {
                form.cost_centers = targetData.cost_centers.map((cc: CostCenter) => ({
                    department: cc.department || 'Engineering',
                    percentage: Number(cc.percentage) || 0
                }));
            }
        } catch (error) {
            toast.error(extractApiError(error, 'Failed to load requisition data.'));
        }
        return;
    }

    if (prefillProductId.value && products.value.length > 0) {
        const matched = products.value.find(p => (p._id || p.id) === prefillProductId.value);
        if (matched) {
            form.items = [{
                productId: matched._id || matched.id || '',
                name: matched.name,
                price: matched.price,
                qty: 1,
                isCustom: false,
            }];
        }
    }
};

watch([draftId, cloneId, prefillProductId], () => {
    loadRouteTarget();
});

watch(() => form.currency, (nextCurr, prevCurr) => {
    if (!prevCurr || nextCurr === prevCurr) return;
    const rate = Math.max(1, Number(defaultIdrRate.value) || 15500);
    form.items.forEach((item) => {
        if (!item.isCustom && item.productId && item.productId !== 'custom') {
            const product = products.value.find(p => p._id === item.productId || p.id === item.productId);
            if (product) {
                item.price = nextCurr === 'IDR'
                    ? Math.round(product.price * rate)
                    : product.price;
            }
        }
    });
});

let priceCheckTimer: ReturnType<typeof setTimeout> | null = null;
watch(() => form.items.map(i => `${i.name}:${i.price}:${i.qty}`).join('|'), () => {
    if (priceCheckTimer) clearTimeout(priceCheckTimer);
    const validItems = form.items
        .filter(i => i.name.trim() && Number(i.price) > 0 && Number(i.qty) > 0)
        .map(i => {
            const product = products.value.find(p => p._id === i.productId || p.id === i.productId);
            return { name: i.name.trim(), sku: product?.sku, qty: Number(i.qty), price: Number(i.price) };
        });
    if (validItems.length === 0) {
        contractPriceCheck.value = null;
        return;
    }
    priceCheckTimer = setTimeout(async () => {
        try {
            const res = await api.post('/contracts/check-prices', { items: validItems });
            contractPriceCheck.value = res.data;
        } catch {
            // Optional advisory banner; ignore errors silently.
        }
    }, 500);
});

onMounted(async () => {
    const userData = localStorage.getItem('user');
    if (userData) {
        try {
            const user = JSON.parse(userData);
            currentUser.value.name = user.name || 'Unknown';
            currentUser.value.department = user.department || 'Unknown';
            form.cost_centers = [{
                department: user.department || 'Engineering',
                percentage: 100
            }];
        } catch {
            form.cost_centers = [{ department: 'Engineering', percentage: 100 }];
        }
    }

    try {
        const [productResponse, tplResponse, metaResponse] = await Promise.all([
            api.get('/products'),
            api.get('/requisition-templates').catch(() => ({ data: [] })),
            api.get('/meta').catch(() => ({ data: {} })),
            refreshBudget(),
        ]);

        const metaRate = Number(metaResponse.data?.default_idr_rate);
        if (Number.isFinite(metaRate) && metaRate > 0) {
            defaultIdrRate.value = metaRate;
            form.exchange_rate = metaRate;
        }

        products.value = Array.isArray(productResponse.data) ? productResponse.data : (productResponse.data.data || []);
        templates.value = tplResponse.data || [];

        await loadRouteTarget();
    } catch (error) {
        console.error("Error loading initial data", error);
    }
});

const handleProductSelect = (index: number) => {
    const item = form.items[index];
    if (!item) return;

    if (item.productId === 'custom') {
        item.isCustom = true;
        item.name = '';
        item.price = 0;
        return;
    }

    item.isCustom = false;
    const product = products.value.find(p => p._id === item.productId || p.id === item.productId);
    
    if (product) {
        item.name = product.name;
        const rate = Math.max(1, Number(defaultIdrRate.value) || 15500);
        item.price = form.currency === 'IDR' ? Math.round(product.price * rate) : product.price;
    }
};

const handleFileUpload = (event: Event) => {
    const target = event.target as HTMLInputElement;
    if (target.files && target.files.length > 0) {
        attachmentFile.value = target.files[0] || null;
    } else {
        attachmentFile.value = null;
    }
};

const applyTemplate = () => {
    const tpl = templates.value.find(t => (t.id || t._id) === selectedTemplateId.value);
    if (!tpl) return;
    form.category = tpl.category || 'General';
    form.currency = tpl.currency || 'USD';
    form.has_tax = tpl.has_tax !== undefined ? tpl.has_tax : true;
    form.justification = tpl.justification || '';
    if (tpl.items?.length) {
        form.items = tpl.items.map(i => ({
            productId: 'custom',
            name: i.name,
            price: i.price,
            qty: i.qty,
            isCustom: true,
        }));
    }
    if (tpl.cost_centers?.length) {
        form.cost_centers = tpl.cost_centers.map(cc => ({ ...cc }));
    }
    toast.info(`Loaded template "${tpl.name}".`);
};

const saveAsTemplate = async () => {
    const name = await promptDialog({
        title: 'Save Purchase Template',
        message: 'Give this reusable purchase template a clear name for your department.',
        placeholder: 'e.g. Standard Developer Laptop Kit',
        confirmText: 'Save Template',
    });
    if (!name?.trim()) return;
    try {
        await api.post('/requisition-templates', {
            name: name.trim(),
            scope: 'department',
            category: form.category,
            currency: form.currency,
            has_tax: form.has_tax,
            justification: form.justification,
            items: form.items.map(i => ({ name: i.name, price: i.price, qty: i.qty })),
            cost_centers: form.cost_centers,
        });
        toast.success('Template saved for your department.');
        const res = await api.get('/requisition-templates');
        templates.value = res.data || [];
    } catch {
        toast.error('Failed to save template.');
    }
};

const saveRecurringSchedule = async () => {
    if (!recurringForm.value.name.trim() || isSavingRecurring.value) return;
    isSavingRecurring.value = true;
    try {
        await api.post('/recurring-requisitions', {
            ...recurringForm.value,
            category: form.category,
            payload: {
                justification: form.justification,
                currency: form.currency,
                has_tax: form.has_tax,
                items: form.items.map(i => ({ name: i.name, price: i.price, qty: i.qty })),
                cost_centers: form.cost_centers,
            },
        });
        toast.success(`Recurring ${recurringForm.value.frequency} request scheduled.`);
        showRecurringModal.value = false;
    } catch {
        toast.error('Failed to schedule recurring request.');
    } finally {
        isSavingRecurring.value = false;
    }
};

const addItem = () => form.items.push({ productId: '', name: '', price: 0, qty: 1, isCustom: false });
const removeItem = (index: number) => { if (form.items.length > 1) form.items.splice(index, 1); };

const fetchVendorRecommendations = async () => {
    loadingVendorRecs.value = true;
    showVendorRecs.value = true;
    try {
        const items = form.items.map(i => i.name.trim()).filter(Boolean);
        const res = await api.post('/ai/vendor-recommendations', {
            items,
            category: form.category || undefined,
        });
        vendorRecs.value = res.data.recommendations || [];
    } catch {
        toast.error('Failed to fetch AI vendor recommendations.');
    } finally {
        loadingVendorRecs.value = false;
    }
};

const addCostCenter = () => form.cost_centers.push({ department: 'Engineering', percentage: 0 });
const removeCostCenter = (index: number) => { if (form.cost_centers.length > 1) form.cost_centers.splice(index, 1); };

const totalPercentage = computed(() => {
    return form.cost_centers.reduce((sum, cc) => sum + (Number(cc.percentage) || 0), 0);
});

const subtotal = computed(() => {
    return form.items.reduce((total, item) => total + (Number(item.price) * Number(item.qty)), 0);
});

const taxAmount = computed(() => {
    return form.has_tax ? (subtotal.value * 0.11) : 0;
});

const grandTotal = computed(() => {
    return subtotal.value + taxAmount.value;
});

const grandTotalUSD = computed(() => {
    const rate = Math.max(1, Number(form.exchange_rate) || defaultIdrRate.value);
    return form.currency === 'IDR' ? (grandTotal.value / rate) : grandTotal.value;
});

const projectedUtilizationPct = computed(() => {
    if (budget.value.limit <= 0) return 0;
    return Math.round(((budget.value.used + grandTotalUSD.value) / budget.value.limit) * 10000) / 100;
});

const isHardBlock = computed(() => {
    if (budget.value.limit <= 0) return false;
    if (budget.value.enforcement_mode !== 'hard_block') return false;
    const hardCap = budget.value.limit * ((budget.value.hard_threshold_pct || 100) / 100);
    const remainingBeforeHardCap = Math.max(0, hardCap - budget.value.used);
    return grandTotalUSD.value > remainingBeforeHardCap + 0.001;
});

const isSoftWarning = computed(() => {
    if (budget.value.limit <= 0 || isHardBlock.value) return false;
    return projectedUtilizationPct.value >= (budget.value.soft_threshold_pct || 80);
});

const isSubmitting = ref(false);
const errorMessage = ref('');

const submitRequest = async (targetStatus: 'Pending' | 'Draft') => {
    errorMessage.value = '';

    if (targetStatus === 'Pending') {
        if (!form.justification || form.justification.length < 10) {
            errorMessage.value = "Validation Error: Justification must be at least 10 characters.";
            return;
        }
        
        const hasInvalidItems = form.items.some(i => !i.name || i.price <= 0 || i.qty < 1);
        if (hasInvalidItems) {
            errorMessage.value = "Validation Error: All line items must have a valid name, price, and quantity.";
            return;
        }

        if (totalPercentage.value !== 100) {
            errorMessage.value = "Validation Error: Cost center allocations must equal exactly 100%.";
            return;
        }

        if (isHardBlock.value) {
            errorMessage.value = "Hard Block: This request exceeds your remaining department budget.";
            return;
        }
    }

    isSubmitting.value = true;
    
    try {
        const formData = new FormData();
        formData.append('category', form.category);
        formData.append('justification', form.justification);
        formData.append('status', targetStatus);
        formData.append('currency', form.currency);
        formData.append('exchange_rate', form.exchange_rate.toString());
        formData.append('has_tax', form.has_tax ? '1' : '0');
        
        form.items.forEach((item, index) => {
            formData.append(`items[${index}][name]`, item.name || '');
            formData.append(`items[${index}][price]`, item.price.toString());
            formData.append(`items[${index}][qty]`, item.qty.toString());
        });

        form.cost_centers.forEach((cc, index) => {
            formData.append(`cost_centers[${index}][department]`, cc.department);
            formData.append(`cost_centers[${index}][percentage]`, cc.percentage.toString());
        });

        if (attachmentFile.value) {
            formData.append('attachment', attachmentFile.value);
        }

        if (draftId.value) {
            formData.append('_method', 'PUT');
            await api.post(`/requisitions/${draftId.value}`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' }
            });
        } else {
            await api.post('/requisitions', formData, {
                headers: { 'Content-Type': 'multipart/form-data' }
            });
        }
        
        router.push('/');
    } catch (error: unknown) {
        errorMessage.value = extractApiError(error, 'Server error occurred. Could not save.');
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<script lang="ts">
export default {
    name: 'RequisitionCreateView'
}
</script>

<template>
    <MainLayout>
        <div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div class="d-flex align-items-center gap-3">
                <button @click="router.push('/')" class="btn btn-outline-secondary" aria-label="Back to dashboard">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                </button>
                <div>
                    <h3 class="fw-bold text-dark mb-0">{{ draftId ? t('req.editDraft') : (cloneId ? t('req.cloneRequest') : t('req.createTitle')) }}</h3>
                    <p class="text-muted mb-0 small">{{ draftId ? 'Finish your saved draft.' : 'Submit a new purchase requisition, load a template, or schedule recurring orders.' }}</p>
                </div>
            </div>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <select v-if="templates.length > 0" v-model="selectedTemplateId" @change="applyTemplate" class="form-select form-select-sm" style="width: 210px;">
                    <option value="">{{ t('req.loadTemplate') }}</option>
                    <option v-for="t in templates" :key="t.id || t._id" :value="t.id || t._id">{{ t.name }}</option>
                </select>
                <button type="button" @click="saveAsTemplate" class="btn btn-outline-secondary btn-sm fw-bold">
                    <i class="fa-regular fa-bookmark me-1"></i>{{ t('req.saveTemplate') }}
                </button>
                <button type="button" @click="showRecurringModal = true" class="btn btn-outline-primary btn-sm fw-bold">
                    <i class="fa-solid fa-repeat me-1"></i>{{ t('req.makeRecurring') }}
                </button>
            </div>
        </div>

        <div v-if="budget.limit > 0" class="card border-0 shadow-sm mb-4 p-4 rounded-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold text-secondary mb-0 text-uppercase small">Department Budget Status (USD)</h6>
                <span class="badge bg-light text-dark border">
                    Remaining: ${{ budget.remaining.toLocaleString() }} ({{ projectedUtilizationPct }}% projected)
                </span>
            </div>
            <div class="d-flex justify-content-between flex-wrap gap-2 mb-2 small fw-bold">
                <span class="text-primary">Actual Spent: ${{ budget.spent.toLocaleString() }}</span>
                <span class="text-warning">Committed: ${{ budget.committed.toLocaleString() }}</span>
                <span>Effective Limit: ${{ budget.limit.toLocaleString() }}</span>
            </div>
            <div class="progress" style="height: 10px;">
                <div class="progress-bar bg-primary" role="progressbar" :style="`width: ${Math.min(100, (budget.spent / budget.limit) * 100)}%`"></div>
                <div class="progress-bar bg-warning" role="progressbar" :style="`width: ${Math.min(100, (budget.committed / budget.limit) * 100)}%`"></div>
            </div>
        </div>

        <div v-if="errorMessage" class="alert alert-danger shadow-sm py-2 mb-4">
            <i class="fa-solid fa-circle-exclamation me-2"></i> {{ errorMessage }}
        </div>

        <div v-if="isHardBlock" class="alert alert-danger fw-bold border-0 shadow-sm mb-4">
            <i class="fa-solid fa-ban me-2"></i> Hard Block: This request ({{ formatMoney(grandTotalUSD, 'USD') }}) exceeds your remaining available budget ({{ formatMoney(budget.remaining, 'USD') }}).
        </div>

        <div v-else-if="isSoftWarning" class="alert alert-warning fw-bold border-0 shadow-sm mb-4 text-dark">
            <i class="fa-solid fa-circle-info me-2"></i> Soft Warning: This purchase brings budget utilization to {{ projectedUtilizationPct }}% (threshold: {{ budget.soft_threshold_pct }}%).
        </div>

        <div v-if="contractPriceCheck?.has_violations" class="alert alert-warning border-0 shadow-sm mb-4 small">
            <div class="fw-bold text-dark mb-1">
                <i class="fa-solid fa-file-contract text-warning me-2"></i>Contract Rate Card Deviation Detected
            </div>
            <ul class="mb-0 ps-3">
                <li v-for="(line, lIdx) in contractPriceCheck.lines.filter(l => l.violation)" :key="lIdx">
                    <strong>{{ line.name }}</strong>: Requested {{ formatMoney(line.requested_unit_price, form.currency) }} exceeds contracted rate {{ formatMoney(line.agreed_unit_price, form.currency) }}
                    <span v-if="line.vendor_name">({{ line.vendor_name }} · {{ line.contract_number }})</span>.
                </li>
            </ul>
        </div>

        <div class="card border-0 shadow-sm p-4">
            <form>
                <h6 class="text-uppercase text-muted small fw-bold mb-3">{{ t('req.generalInfo') }}</h6>
                <div class="row mb-4">
                    <div class="col-md-4 mb-3 mb-md-0">
                        <label class="form-label small fw-bold text-secondary">{{ t('req.requesterName') }}</label>
                        <input :value="currentUser.name" type="text" class="form-control bg-light text-muted" disabled>
                    </div>
                    <div class="col-md-4 mb-3 mb-md-0">
                        <label class="form-label small fw-bold text-secondary">{{ t('req.department') }}</label>
                        <input :value="currentUser.department" type="text" class="form-control bg-light text-muted" disabled>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-secondary">{{ t('req.category') }}</label>
                        <select v-model="form.category" class="form-select">
                            <option v-for="cat in availableCategories" :key="cat" :value="cat">{{ cat }}</option>
                        </select>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="form-label small fw-bold text-secondary">{{ t('req.justification') }}</label>
                    <textarea v-model="form.justification" class="form-control" rows="3" placeholder="Explain why this purchase is necessary..."></textarea>
                </div>

                <div class="mb-5">
                    <label class="form-label small fw-bold text-secondary">Supporting Documentation</label>
                    <input type="file" @change="handleFileUpload" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
                </div>

                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h6 class="text-uppercase text-muted small fw-bold mb-0">{{ t('req.lineItems') }}</h6>
                    <div class="d-flex gap-2">
                        <button type="button" @click="fetchVendorRecommendations" class="btn btn-sm btn-outline-dark fw-bold" :disabled="loadingVendorRecs">
                            <span v-if="loadingVendorRecs" class="spinner-border spinner-border-sm me-1"></span>
                            <i v-else class="fa-solid fa-wand-magic-sparkles me-1"></i>{{ t('req.suggestVendors') }}
                        </button>
                        <button type="button" @click="addItem" class="btn btn-sm btn-outline-primary">
                            <i class="fa-solid fa-plus me-1"></i>{{ t('req.addItem') }}
                        </button>
                    </div>
                </div>

                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="small text-secondary">Catalog Item</th>
                                <th class="small text-secondary" style="width: 150px;">Price</th>
                                <th class="small text-secondary" style="width: 120px;">Qty</th>
                                <th class="small text-secondary text-end" style="width: 120px;">Total</th>
                                <th style="width: 50px;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(item, index) in form.items" :key="index">
                                <td class="p-0">
                                    <div class="d-flex flex-column">
                                        <select v-model="item.productId" @change="handleProductSelect(index)" class="form-select border-0 rounded-0 px-3 py-2">
                                            <option value="" disabled>Select an item...</option>
                                            <option class="fw-bold text-primary" value="custom">+ Request Custom Item (Not in Catalog)</option>
                                            <option v-for="product in products" :key="product._id || product.id" :value="product._id || product.id">
                                                {{ product.name }} ({{ product.sku }})
                                            </option>
                                        </select>
                                        <input v-if="item.isCustom" v-model="item.name" type="text" class="form-control border-top border-0 rounded-0 px-3 py-2 bg-light text-primary" placeholder="Type custom item name...">
                                    </div>
                                </td>
                                <td class="p-0" :class="{ 'bg-light': !item.isCustom }">
                                    <input v-model.number="item.price" type="number" step="0.01" min="0" class="form-control border-0 rounded-0 px-3 py-2" :class="{ 'bg-transparent text-muted': !item.isCustom }" :readonly="!item.isCustom">
                                </td>
                                <td class="p-0">
                                    <input v-model.number="item.qty" type="number" min="1" class="form-control border-0 rounded-0 px-3 py-2">
                                </td>
                                <td class="text-end fw-bold px-3">
                                    {{ formatMoney(item.price * item.qty, form.currency) }}
                                </td>
                                <td class="text-center p-0">
                                    <button type="button" @click="removeItem(index)" class="btn btn-sm btn-link text-danger" :disabled="form.items.length === 1">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="showVendorRecs" class="card border border-primary border-opacity-25 bg-primary bg-opacity-10 mb-4 p-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="small fw-bold text-dark mb-0"><i class="fa-solid fa-wand-magic-sparkles text-primary me-2"></i>AI Recommended Vendors</h6>
                        <button type="button" class="btn-close btn-sm" @click="showVendorRecs = false"></button>
                    </div>
                    <div v-if="loadingVendorRecs" class="small text-muted py-2">Scoring vendors by contracted rates, KYC compliance, and OTIF/quality scorecard...</div>
                    <div v-else-if="vendorRecs.length === 0" class="small text-muted py-2">No eligible active vendors found in directory.</div>
                    <div v-else class="row g-2">
                        <div v-for="rec in vendorRecs" :key="rec.vendor_id" class="col-md-6">
                            <div class="bg-white rounded p-2 px-3 border h-100">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-bold small text-dark">{{ rec.name }}</span>
                                    <span class="badge bg-primary">{{ rec.recommendation_score }}/100</span>
                                </div>
                                <div class="text-muted mb-1" style="font-size: 0.75rem;">{{ rec.email }}</div>
                                <div class="d-flex flex-wrap gap-1">
                                    <span v-for="(reason, rIdx) in rec.reasons" :key="rIdx" class="badge bg-light text-dark border" style="font-size: 0.7rem;">{{ reason }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row g-4 mb-4">
                    <div class="col-md-7">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="text-uppercase text-muted small fw-bold mb-0">Cost Center Allocation</h6>
                            <button type="button" @click="addCostCenter" class="btn btn-sm btn-outline-secondary">
                                <i class="fa-solid fa-plus me-1"></i>Add Split
                            </button>
                        </div>
                        <div v-for="(cc, index) in form.cost_centers" :key="index" class="d-flex gap-2 mb-2 align-items-center">
                            <select v-model="cc.department" class="form-select w-50">
                                <option v-for="dept in availableDepartments" :key="dept" :value="dept">{{ dept }}</option>
                            </select>
                            <div class="input-group w-50">
                                <input v-model.number="cc.percentage" type="number" min="1" max="100" class="form-control text-end">
                                <span class="input-group-text">%</span>
                            </div>
                            <button type="button" @click="removeCostCenter(index)" class="btn btn-link text-danger p-0 ms-1" :disabled="form.cost_centers.length === 1">
                                <i class="fa-solid fa-circle-minus"></i>
                            </button>
                        </div>
                        <div class="small mt-2" :class="totalPercentage === 100 ? 'text-success' : 'text-danger fw-bold'">
                            Total Allocated: {{ totalPercentage }}% (Must equal 100%)
                        </div>
                    </div>

                    <div class="col-md-5">
                        <div class="bg-light p-4 rounded border h-100 d-flex flex-column justify-content-center">
                            <div class="d-flex justify-content-between align-items-center mb-3 pb-3 border-bottom">
                                <span class="text-muted small fw-bold text-uppercase">Currency</span>
                                <div class="d-flex gap-2 align-items-center">
                                    <select v-model="form.currency" class="form-select form-select-sm w-auto fw-bold">
                                        <option value="USD">USD</option>
                                        <option value="IDR">IDR</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div v-if="form.currency === 'USD'" class="mb-3 d-flex justify-content-between align-items-center">
                                <span class="text-muted small">IDR Exchange Rate (System)</span>
                                <input :value="form.exchange_rate" type="number" class="form-control form-control-sm w-50 text-end bg-white text-muted" readonly disabled>
                            </div>

                            <div class="mb-2 d-flex justify-content-between align-items-center">
                                <span class="text-muted small fw-bold">Subtotal:</span>
                                <span class="fw-bold text-dark">{{ formatMoney(subtotal, form.currency) }}</span>
                            </div>

                            <div class="mb-3 d-flex justify-content-between align-items-center border-bottom pb-3">
                                <div class="form-check form-switch m-0 d-flex align-items-center gap-2">
                                    <input class="form-check-input mt-0" type="checkbox" v-model="form.has_tax" id="taxToggle" style="cursor: pointer;">
                                    <label class="form-check-label text-muted small fw-bold m-0" for="taxToggle" style="cursor: pointer;">Apply VAT / PPN (11%)</label>
                                </div>
                                <span class="fw-bold text-dark">{{ formatMoney(taxAmount, form.currency) }}</span>
                            </div>

                            <div class="text-end mt-auto">
                                <span class="text-muted small d-block text-uppercase fw-bold mb-1">Grand Total</span>
                                <h3 class="fw-bold text-dark mb-0">
                                    {{ formatMoney(grandTotal, form.currency) }}
                                </h3>
                                <div v-if="form.currency === 'USD'" class="text-muted small mt-1">
                                    ≈ {{ formatMoney(grandTotal * form.exchange_rate, 'IDR') }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                    <button type="button" @click="submitRequest('Draft')" class="btn btn-outline-secondary px-4 py-2 fw-bold" :disabled="isSubmitting">
                        <i class="fa-solid fa-floppy-disk me-2"></i> {{ t('req.saveDraft') }}
                    </button>
                    <button type="button" @click="submitRequest('Pending')" class="btn btn-primary px-4 py-2 fw-bold" :disabled="isSubmitting || isHardBlock || form.items.length === 0">
                        <span v-if="isSubmitting" class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>
                        <i v-else class="fa-solid fa-paper-plane me-2"></i>
                        {{ isSubmitting ? t('common.loading') : t('req.submitRequest') }}
                    </button>
                </div>
            </form>
        </div>
        <!-- Recurring Schedule Modal -->
        <div v-if="showRecurringModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showRecurringModal" class="modal d-block" tabindex="-1" @click.self="showRecurringModal = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Schedule Recurring Purchase Request</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showRecurringModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Schedule Name</label>
                            <input v-model="recurringForm.name" class="form-control" placeholder="e.g. Monthly Cloud Hosting">
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label small fw-bold text-secondary">Frequency</label>
                                <select v-model="recurringForm.frequency" class="form-select">
                                    <option value="weekly">Weekly</option>
                                    <option value="monthly">Monthly</option>
                                    <option value="quarterly">Quarterly</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-bold text-secondary">First Run Date</label>
                                <input v-model="recurringForm.next_run_at" type="date" class="form-control">
                            </div>
                        </div>
                        <div class="form-check">
                            <input id="recAutoSub" v-model="recurringForm.auto_submit" type="checkbox" class="form-check-input">
                            <label for="recAutoSub" class="form-check-label small">Automatically submit for approval (unchecked = create Draft)</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showRecurringModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="saveRecurringSchedule" :disabled="isSavingRecurring || !recurringForm.name.trim()">
                            <span v-if="isSavingRecurring" class="spinner-border spinner-border-sm me-2"></span>Save Schedule
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>

<style scoped>
.table .form-control:focus, .table .form-select:focus {
    box-shadow: none;
    background-color: #f8f9fa;
}
</style>