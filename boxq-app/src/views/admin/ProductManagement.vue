<script setup lang="ts">
import { ref, reactive, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import axios from 'axios';
import api from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import CsvImportModal from '../../components/CsvImportModal.vue';
import { confirmDialog } from '../../composables/useDialog';
import { useI18n } from '../../i18n';

interface Product {
    _id?: string;
    id?: string;
    name: string;
    sku: string;
    description: string;
    category: string;
    price: number;
    is_active: boolean;
}

const router = useRouter();
const toast = useToast();
const { t } = useI18n();
const products = ref<Product[]>([]);
const loading = ref(true);
const isSubmitting = ref(false);
const showForm = ref(false);
const showCsvModal = ref(false);
const isEditing = ref(false);
const currentEditId = ref<string | null>(null);

const form = reactive({
    name: '',
    sku: '',
    description: '',
    category: '',
    price: 0,
    is_active: true
});

onMounted(async () => {
    const userData = localStorage.getItem('user');
    if (userData) {
        const user = JSON.parse(userData);
        if (user.role !== 'admin') {
            router.push('/');
            return;
        }
    } else {
        router.push('/login');
        return;
    }
    await fetchProducts();
});

const fetchProducts = async () => {
    loading.value = true;
    try {
        const response = await api.get('/products', { params: { include_inactive: 1 } });
        products.value = Array.isArray(response.data) ? response.data : (response.data?.data || []);
    } catch {
        toast.error('Failed to load products.');
    } finally {
        loading.value = false;
    }
};

const openAddForm = () => {
    resetForm();
    isEditing.value = false;
    showForm.value = true;
};

const openEditForm = (product: Product) => {
    currentEditId.value = product._id || product.id || null;
    form.name = product.name;
    form.sku = product.sku;
    form.description = product.description;
    form.category = product.category;
    form.price = product.price;
    form.is_active = product.is_active;
    isEditing.value = true;
    showForm.value = true;
};

const resetForm = () => {
    currentEditId.value = null;
    form.name = '';
    form.sku = '';
    form.description = '';
    form.category = '';
    form.price = 0;
    form.is_active = true;
    showForm.value = false;
};

const submitForm = async () => {
    isSubmitting.value = true;
    try {
        if (isEditing.value && currentEditId.value) {
            await api.put(`/products/${currentEditId.value}`, form);
            toast.success('Product updated.');
        } else {
            await api.post('/products', form);
            toast.success('Product added to catalog.');
        }
        await fetchProducts();
        resetForm();
    } catch (error: unknown) {
        const msg = axios.isAxiosError(error)
            ? (error.response?.data?.message || 'Failed to save product. Please ensure the SKU is unique.')
            : 'Failed to save product. Please ensure the SKU is unique.';
        toast.error(msg);
    } finally {
        isSubmitting.value = false;
    }
};

const deleteProduct = async (id: string | undefined) => {
    if (!id) return;
    const confirmed = await confirmDialog({
        title: 'Delete Product',
        message: 'Are you sure you want to permanently delete this product from the catalog?',
        confirmText: 'Delete',
        danger: true,
    });
    if (!confirmed) return;

    try {
        await api.delete(`/products/${id}`);
        toast.success('Product deleted.');
        await fetchProducts();
    } catch {
        toast.error('Failed to delete product.');
    }
};
</script>

<script lang="ts">
export default {
    name: 'ProductManagementView'
}
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('nav.manageCatalog') }}</h3>
                <p class="text-muted mb-0">Admin controls for the purchasing catalog.</p>
            </div>
            <div v-if="!showForm" class="d-flex flex-wrap gap-2">
                <button @click="showCsvModal = true" class="btn btn-outline-dark">
                    <i class="fa-solid fa-file-import me-2"></i>Import CSV
                </button>
                <button @click="openAddForm" class="btn btn-dark shadow-sm">
                    <i class="fa-solid fa-plus me-2"></i>Add Product
                </button>
            </div>
        </div>

        <div v-if="showForm" class="card border-0 shadow-sm p-4 mb-4">
            <h5 class="fw-bold mb-4">{{ isEditing ? 'Edit Product' : 'Add New Product' }}</h5>
            <form @submit.prevent="submitForm">
                <div class="row mb-3">
                    <div class="col-md-6 mb-3 mb-md-0">
                        <label class="form-label small fw-bold text-secondary">Product Name</label>
                        <input v-model="form.name" type="text" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold text-secondary">SKU Code</label>
                        <input v-model="form.sku" type="text" class="form-control" required>
                    </div>
                </div>
                <div class="row mb-3">
                    <div class="col-md-6 mb-3 mb-md-0">
                        <label class="form-label small fw-bold text-secondary">Category</label>
                        <input v-model="form.category" type="text" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold text-secondary">Price ($)</label>
                        <input v-model.number="form.price" type="number" step="0.01" min="0" class="form-control" required>
                    </div>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-bold text-secondary">Description</label>
                    <textarea v-model="form.description" class="form-control" rows="2"></textarea>
                </div>
                <div class="mb-4 form-check form-switch">
                    <input v-model="form.is_active" class="form-check-input" type="checkbox" id="activeSwitch">
                    <label class="form-check-label small fw-bold text-secondary" for="activeSwitch">Item is Active and Purchasable</label>
                </div>
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary px-4" :disabled="isSubmitting">
                        <span v-if="isSubmitting" class="spinner-border spinner-border-sm me-2"></span>Save Product
                    </button>
                    <button type="button" @click="resetForm" class="btn btn-outline-secondary px-4" :disabled="isSubmitting">{{ t('common.cancel') }}</button>
                </div>
            </form>
        </div>

        <div v-if="loading" class="text-center py-5">
            <div class="spinner-border text-secondary" role="status">
                <span class="visually-hidden">{{ t('common.loading') }}</span>
            </div>
        </div>

        <div v-else-if="!showForm" class="card border-0 shadow-sm">
            <div class="card-body p-0 table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-4 text-uppercase small fw-bold text-secondary">SKU</th>
                            <th class="text-uppercase small fw-bold text-secondary">Name</th>
                            <th class="text-uppercase small fw-bold text-secondary">Category</th>
                            <th class="text-uppercase small fw-bold text-secondary">Price</th>
                            <th class="text-uppercase small fw-bold text-secondary">Status</th>
                            <th class="text-uppercase small fw-bold text-secondary text-end pe-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="products.length === 0">
                            <td colspan="6" class="text-center py-5 text-muted">No catalog products yet. Click "Add Product" or "Import CSV" to populate the catalog.</td>
                        </tr>
                        <tr v-for="product in products" :key="product._id || product.id">
                            <td class="ps-4 font-monospace small text-muted">{{ product.sku }}</td>
                            <td class="fw-bold text-dark">{{ product.name }}</td>
                            <td><span class="badge bg-light text-dark border">{{ product.category }}</span></td>
                            <td class="fw-bold">${{ Number(product.price).toFixed(2) }}</td>
                            <td>
                                <span v-if="product.is_active" class="badge bg-success bg-opacity-75">Active</span>
                                <span v-else class="badge bg-danger bg-opacity-75">Inactive</span>
                            </td>
                            <td class="text-end pe-4 text-nowrap">
                                <button @click="openEditForm(product)" class="btn btn-sm btn-outline-primary me-2" :aria-label="`Edit ${product.name}`">
                                    <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                </button>
                                <button @click="deleteProduct(product._id || product.id)" class="btn btn-sm btn-outline-danger" :aria-label="`Delete ${product.name}`">
                                    <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <CsvImportModal resource="products" :show="showCsvModal" @close="showCsvModal = false" @imported="fetchProducts" />
    </MainLayout>
</template>