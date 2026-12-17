<script setup lang="ts">
import { ref, computed, onMounted } from 'vue';
import api, { extractApiError } from '../../services/api';
import MainLayout from '../../layouts/MainLayout.vue';
import AsyncState from '../../components/AsyncState.vue';
import { useI18n } from '../../i18n';
import { formatMoney } from '../../utils/formatting';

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

const { t } = useI18n();
const products = ref<Product[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const searchQuery = ref('');

const fetchProducts = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const response = await api.get('/products');
        products.value = Array.isArray(response.data) ? response.data : (response.data?.data || []);
    } catch (e: unknown) {
        loadError.value = extractApiError(e, 'Failed to load catalog products.');
    } finally {
        loading.value = false;
    }
};

const filteredProducts = computed(() => {
    if (!searchQuery.value) return products.value;
    
    const query = searchQuery.value.toLowerCase();
    return products.value.filter(product => 
        product.name.toLowerCase().includes(query) ||
        product.sku.toLowerCase().includes(query) ||
        product.category.toLowerCase().includes(query)
    );
});

onMounted(() => {
    fetchProducts();
});
</script>

<script lang="ts">
export default {
    name: 'ProductListView'
}
</script>

<template>
    <MainLayout>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
            <div>
                <h3 class="fw-bold text-dark mb-1">{{ t('nav.catalog') }}</h3>
                <p class="text-muted mb-0">Browse approved items for requisition.</p>
            </div>
            <div style="width: 280px; max-width: 100%;">
                <input v-model="searchQuery" type="text" class="form-control shadow-sm" placeholder="Search by name, SKU, or category...">
            </div>
        </div>

        <AsyncState
            :loading="loading"
            :error="loadError"
            :empty="filteredProducts.length === 0"
            empty-title="No products found"
            empty-message="Try adjusting your search query."
            empty-icon="fa-box-open"
            @retry="fetchProducts"
        >
        <div class="row row-cols-1 row-cols-md-3 g-4">
            <div v-for="product in filteredProducts" :key="product._id || product.id" class="col">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <span class="badge bg-light text-secondary border">{{ product.category }}</span>
                            <span class="small font-monospace text-muted">{{ product.sku }}</span>
                        </div>
                        <h5 class="card-title fw-bold text-dark mb-2">{{ product.name }}</h5>
                        <p class="card-text text-muted small mb-4">{{ product.description }}</p>
                        <div class="mt-auto d-flex justify-content-between align-items-center pt-3 border-top">
                            <h5 class="fw-bold text-primary mb-0">{{ formatMoney(product.price, 'USD') }}</h5>
                            <router-link :to="`/create?product_id=${product._id || product.id}`" class="btn btn-sm btn-outline-primary fw-bold">Request Item</router-link>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        </AsyncState>
    </MainLayout>
</template>