<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { useToast } from 'vue-toastification';
import axios from 'axios';
import api from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import PaginationBar from '../../components/PaginationBar.vue';
import { useAuthStore } from '../../stores/auth';

interface AgreedPrice {
    sku: string;
    product_name: string;
    agreed_unit_price: number;
    baseline_unit_price: number;
    min_qty: number;
}

interface ContractRecord {
    id?: string;
    _id?: string;
    contract_number: string;
    vendor_name: string;
    title: string;
    type: string;
    status: string;
    starts_at?: string;
    ends_at?: string;
    currency: string;
    committed_spend_cap: number;
    utilized_spend: number;
    enforce_prices: boolean;
    agreed_prices: AgreedPrice[];
}

interface SavingsSummary {
    total_baseline_usd: number;
    total_negotiated_usd: number;
    total_actual_paid_usd: number;
    total_negotiated_savings_usd: number;
    savings_rate_pct: number;
    records: {
        id?: string;
        _id?: string;
        vendor_name?: string;
        department: string;
        source_type: string;
        baseline_amount_usd: number;
        negotiated_amount_usd: number;
        negotiated_savings_usd: number;
        recorded_at?: string;
    }[];
}

interface VendorOption {
    id?: string;
    _id?: string;
    name: string;
}

const toast = useToast();
const authStore = useAuthStore();
const canManage = computed(() => ['admin', 'finance'].includes(authStore.userRole));

const contracts = ref<ContractRecord[]>([]);
const vendors = ref<VendorOption[]>([]);
const savings = ref<SavingsSummary | null>(null);
const loading = ref(true);
const showModal = ref(false);
const saving = ref(false);
const pagination = ref({ current_page: 1, last_page: 1, total: 0 });

const defaultForm = () => ({
    vendor_id: '',
    title: '',
    type: 'rate_card',
    starts_at: new Date().toISOString().slice(0, 10),
    ends_at: new Date(Date.now() + 365 * 86400000).toISOString().slice(0, 10),
    currency: 'USD',
    committed_spend_cap: 50000,
    enforce_prices: true,
    agreed_prices: [{ sku: '', product_name: '', agreed_unit_price: 0, baseline_unit_price: 0, min_qty: 1 }],
});
const form = ref(defaultForm());

const openModal = () => {
    form.value = defaultForm();
    showModal.value = true;
};

const fetchAll = async (page = 1) => {
    loading.value = true;
    try {
        const [cRes, sRes, vRes] = await Promise.all([
            api.get('/contracts', { params: { page } }),
            api.get('/savings'),
            api.get('/vendors', { params: { all: 1 } }),
        ]);
        const payload = cRes.data;
        contracts.value = Array.isArray(payload) ? payload : (payload.data || []);
        const meta = payload.meta || payload;
        pagination.value = {
            current_page: meta.current_page ?? 1,
            last_page: meta.last_page ?? 1,
            total: meta.total ?? contracts.value.length,
        };
        savings.value = sRes.data;
        vendors.value = Array.isArray(vRes.data) ? vRes.data : (vRes.data.data || []);
    } catch {
        toast.error('Failed to load contracts and savings.');
    } finally {
        loading.value = false;
    }
};

const saveContract = async () => {
    if (form.value.ends_at && form.value.starts_at && form.value.ends_at < form.value.starts_at) {
        toast.warning('End date must be on or after the start date.');
        return;
    }
    saving.value = true;
    try {
        await api.post('/contracts', form.value);
        toast.success('Contract and negotiated rate card created.');
        showModal.value = false;
        form.value = defaultForm();
        await fetchAll(1);
    } catch (e: unknown) {
        toast.error(axios.isAxiosError(e) ? (e.response?.data?.message || 'Failed to create contract.') : 'Failed to create contract.');
    } finally {
        saving.value = false;
    }
};

onMounted(() => fetchAll());
</script>

<script lang="ts">
export default { name: 'ContractsSavingsView' };
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h3 class="fw-bold text-dark mb-1">Contracts, Rate Cards &amp; Savings Tracker</h3>
                <p class="text-muted mb-0">Enforce negotiated vendor prices and track baseline vs. negotiated vs. actual savings.</p>
            </div>
            <button v-if="canManage" @click="openModal" class="btn btn-dark shadow-sm px-4 fw-bold">
                <i class="fa-solid fa-plus me-2"></i>New Contract
            </button>
        </div>

        <!-- Savings KPI Row -->
        <div class="row g-3 mb-4" v-if="savings">
            <div class="col-md-3">
                <div class="card border-0 shadow-sm p-3">
                    <div class="small text-muted text-uppercase fw-bold">Baseline Spend (USD)</div>
                    <div class="fs-4 fw-bold">${{ savings.total_baseline_usd.toLocaleString() }}</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm p-3">
                    <div class="small text-muted text-uppercase fw-bold">Negotiated Spend (USD)</div>
                    <div class="fs-4 fw-bold text-primary">${{ savings.total_negotiated_usd.toLocaleString() }}</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm p-3 bg-success bg-opacity-10">
                    <div class="small text-success text-uppercase fw-bold">Total Negotiated Savings</div>
                    <div class="fs-4 fw-bold text-success">${{ savings.total_negotiated_savings_usd.toLocaleString() }}</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm p-3">
                    <div class="small text-muted text-uppercase fw-bold">Average Savings Rate</div>
                    <div class="fs-4 fw-bold text-success">{{ savings.savings_rate_pct }}%</div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 px-4 fw-bold">Active Contracts &amp; Price Agreements</div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light small text-uppercase text-muted">
                        <tr>
                            <th class="ps-4">Contract #</th>
                            <th>Title &amp; Vendor</th>
                            <th>Type</th>
                            <th>Validity</th>
                            <th>Rate Lines</th>
                            <th>Price Enforcement</th>
                            <th class="pe-4">Status</th>
                        </tr>
                    </thead>
                    <tbody v-if="loading"><tr><td colspan="7" class="text-center py-4"><div class="spinner-border text-primary"></div></td></tr></tbody>
                    <tbody v-else-if="contracts.length === 0"><tr><td colspan="7" class="text-center py-4 text-muted">No contracts registered yet.</td></tr></tbody>
                    <tbody v-else>
                        <tr v-for="c in contracts" :key="c.id || c._id">
                            <td class="ps-4 font-monospace fw-bold">{{ c.contract_number }}</td>
                            <td>
                                <div class="fw-bold">{{ c.title }}</div>
                                <div class="small text-muted">{{ c.vendor_name }}</div>
                            </td>
                            <td class="text-uppercase small">{{ c.type.replace('_', ' ') }}</td>
                            <td class="small text-muted">{{ c.starts_at?.slice(0, 10) }} → {{ c.ends_at?.slice(0, 10) }}</td>
                            <td><span class="badge bg-light text-dark border">{{ c.agreed_prices?.length || 0 }} SKU rates</span></td>
                            <td><span class="badge" :class="c.enforce_prices ? 'bg-primary' : 'bg-secondary'">{{ c.enforce_prices ? 'Enforced' : 'Advisory' }}</span></td>
                            <td class="pe-4"><span class="badge text-uppercase" :class="c.status === 'active' ? 'bg-success' : 'bg-secondary'">{{ c.status }}</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <PaginationBar :current-page="pagination.current_page" :last-page="pagination.last_page" :total="pagination.total" @change="fetchAll" />
        </div>

        <div class="card border-0 shadow-sm" v-if="savings">
            <div class="card-header bg-white py-3 px-4 fw-bold">Recent Savings Ledger</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small">
                    <thead class="bg-light text-uppercase text-muted">
                        <tr><th class="ps-4">Vendor</th><th>Department</th><th>Source</th><th class="text-end">Baseline</th><th class="text-end">Negotiated</th><th class="pe-4 text-end">Savings (USD)</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in savings.records" :key="r.id || r._id">
                            <td class="ps-4 fw-bold">{{ r.vendor_name || '—' }}</td>
                            <td>{{ r.department }}</td>
                            <td><span class="badge bg-light text-dark border">{{ r.source_type }}</span></td>
                            <td class="text-end">${{ Number(r.baseline_amount_usd).toLocaleString() }}</td>
                            <td class="text-end">${{ Number(r.negotiated_amount_usd).toLocaleString() }}</td>
                            <td class="pe-4 text-end fw-bold text-success">${{ Number(r.negotiated_savings_usd).toLocaleString() }}</td>
                        </tr>
                        <tr v-if="savings.records.length === 0"><td colspan="6" class="text-center py-4 text-muted">No savings recorded yet. Awarding an RFQ automatically logs negotiated savings.</td></tr>
                    </tbody>
                </table>
            </div>
            <PaginationBar :current-page="pagination.current_page" :last-page="pagination.last_page" :total="pagination.total" @change="fetchAll" />
        </div>

        <!-- New Contract Modal -->
        <div v-if="showModal" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
        <div v-if="showModal" class="modal d-block" tabindex="-1" @click.self="showModal = false">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg rounded-4">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold">Register Vendor Contract / Rate Card</h5>
                        <button type="button" class="btn-close btn-close-white" @click="showModal = false"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-secondary">Vendor</label>
                                <select v-model="form.vendor_id" class="form-select form-select-sm">
                                    <option value="" disabled>Select vendor...</option>
                                    <option v-for="v in vendors" :key="v.id || v._id" :value="v.id || v._id">{{ v.name }}</option>
                                </select>
                            </div>
                            <div class="col-md-6"><label class="form-label small fw-bold text-secondary">Title</label><input v-model="form.title" class="form-control form-control-sm" placeholder="e.g. 2026 Enterprise Hardware MSA"></div>
                            <div class="col-md-3"><label class="form-label small fw-bold text-secondary">Type</label><select v-model="form.type" class="form-select form-select-sm"><option value="rate_card">Rate Card</option><option value="msa">MSA</option><option value="blanket_po">Blanket PO</option></select></div>
                            <div class="col-md-3"><label class="form-label small fw-bold text-secondary">Currency</label><select v-model="form.currency" class="form-select form-select-sm"><option value="USD">USD</option><option value="IDR">IDR</option></select></div>
                            <div class="col-md-3"><label class="form-label small fw-bold text-secondary">Start Date</label><input v-model="form.starts_at" type="date" class="form-control form-control-sm"></div>
                            <div class="col-md-3"><label class="form-label small fw-bold text-secondary">End Date</label><input v-model="form.ends_at" type="date" class="form-control form-control-sm"></div>
                        </div>

                        <div class="form-check mb-3">
                            <input id="enforcePrices" v-model="form.enforce_prices" class="form-check-input" type="checkbox">
                            <label class="form-check-label small fw-bold" for="enforcePrices">Enforce agreed prices on requisitions and POs</label>
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label small fw-bold text-secondary mb-0">Agreed Unit Prices</label>
                            <button type="button" @click="form.agreed_prices.push({ sku: '', product_name: '', agreed_unit_price: 0, baseline_unit_price: 0, min_qty: 1 })" class="btn btn-sm btn-outline-primary">+ Add Rate</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="bg-light"><tr><th>SKU</th><th>Product Name</th><th>Agreed Price</th><th>Baseline Price</th><th style="width:44px;"></th></tr></thead>
                                <tbody>
                                    <tr v-for="(line, idx) in form.agreed_prices" :key="idx">
                                        <td><input v-model="line.sku" class="form-control form-control-sm" placeholder="Optional SKU"></td>
                                        <td><input v-model="line.product_name" class="form-control form-control-sm" placeholder="Product name"></td>
                                        <td><input v-model.number="line.agreed_unit_price" type="number" min="0" step="0.01" class="form-control form-control-sm"></td>
                                        <td><input v-model.number="line.baseline_unit_price" type="number" min="0" step="0.01" class="form-control form-control-sm"></td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-link text-danger p-0" :disabled="form.agreed_prices.length === 1" aria-label="Remove rate line" @click="form.agreed_prices.splice(idx, 1)">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" @click="showModal = false">Cancel</button>
                        <button type="button" class="btn btn-dark fw-bold" @click="saveContract" :disabled="saving || !form.vendor_id || !form.title">Save Contract</button>
                    </div>
                </div>
            </div>
        </div>
    </MainLayout>
</template>
