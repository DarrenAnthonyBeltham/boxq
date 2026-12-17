<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted, watch, nextTick } from 'vue';
import { useRouter } from 'vue-router';
import api from '../services/api';
import { NAV_ITEMS, canAccessRoles } from '../config/navigation';
import { useAuthStore } from '../stores/auth';
import { useI18n } from '../i18n';

interface SearchResult {
    type: string;
    id: string;
    title: string;
    subtitle: string;
    route: string;
}

const router = useRouter();
const authStore = useAuthStore();
const { t } = useI18n();

const isOpen = ref(false);
const query = ref('');
const loading = ref(false);
const results = ref<SearchResult[]>([]);
const activeIndex = ref(0);
const searchInput = ref<HTMLInputElement | null>(null);
let debounceTimer: ReturnType<typeof setTimeout> | null = null;

const quickNavItems = computed(() => {
    const role = authStore.userRole;
    const q = query.value.trim().toLowerCase();
    return NAV_ITEMS.filter(item => canAccessRoles(role, item.roles))
        .map(item => ({
            type: t('common.navigate', 'Navigate'),
            id: item.to,
            title: t('nav.' + item.label, item.label),
            subtitle: item.to,
            route: item.to,
        }))
        .filter(item => !q || item.title.toLowerCase().includes(q) || item.subtitle.toLowerCase().includes(q));
});

const combinedItems = computed(() => [...results.value, ...quickNavItems.value].slice(0, 12));

const open = async () => {
    isOpen.value = true;
    query.value = '';
    results.value = [];
    activeIndex.value = 0;
    await nextTick();
    searchInput.value?.focus();
};

const close = () => {
    isOpen.value = false;
};

const selectItem = (item: SearchResult) => {
    close();
    router.push(item.route);
};

const onKeyDown = (e: KeyboardEvent) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        if (isOpen.value) close();
        else open();
        return;
    }

    if (!isOpen.value) return;

    if (e.key === 'Escape') {
        close();
    } else if (e.key === 'ArrowDown') {
        e.preventDefault();
        activeIndex.value = Math.min(combinedItems.value.length - 1, activeIndex.value + 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        activeIndex.value = Math.max(0, activeIndex.value - 1);
    } else if (e.key === 'Enter' && combinedItems.value[activeIndex.value]) {
        e.preventDefault();
        selectItem(combinedItems.value[activeIndex.value]!);
    }
};

watch(query, (val) => {
    activeIndex.value = 0;
    if (debounceTimer) clearTimeout(debounceTimer);

    if (val.trim().length < 2) {
        results.value = [];
        return;
    }

    debounceTimer = setTimeout(async () => {
        loading.value = true;
        try {
            const res = await api.get('/search', { params: { q: val.trim() } });
            results.value = res.data.results || [];
        } catch {
            results.value = [];
        } finally {
            loading.value = false;
        }
    }, 220);
});

onMounted(() => window.addEventListener('keydown', onKeyDown));
onUnmounted(() => window.removeEventListener('keydown', onKeyDown));

defineExpose({ open });
</script>

<template>
    <div v-if="isOpen" class="modal-backdrop fade show" style="opacity: 0.45; z-index: 1080;" @click="close"></div>
    <div v-if="isOpen" class="modal d-block" style="z-index: 1090;" tabindex="-1" @click.self="close">
        <div class="modal-dialog modal-lg mt-5">
            <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="p-3 border-bottom d-flex align-items-center gap-2 bg-white">
                    <i class="fa-solid fa-magnifying-glass text-primary ms-2"></i>
                    <input
                        ref="searchInput"
                        v-model="query"
                        type="text"
                        class="form-control border-0 shadow-none fs-6"
                        :placeholder="t('header.searchPlaceholder', 'Search requisitions, POs, vendors, products, invoices, or jump to a page...')"
                    >
                    <span v-if="loading" class="spinner-border spinner-border-sm text-primary me-2"></span>
                    <button type="button" class="btn-close d-none" aria-label="Close" @click="close"></button>
                    <kbd class="bg-light text-muted border small">ESC</kbd>
                </div>

                <div class="list-group list-group-flush boxq-scroll" style="max-height: 400px; overflow-y: auto;">
                    <button
                        v-for="(item, idx) in combinedItems"
                        :key="item.type + '_' + item.id"
                        type="button"
                        class="list-group-item list-group-item-action px-4 py-2 d-flex justify-content-between align-items-center"
                        :class="{ 'bg-primary bg-opacity-10': idx === activeIndex }"
                        @mouseenter="activeIndex = idx"
                        @click="selectItem(item)"
                    >
                        <div>
                            <div class="fw-bold small text-dark">{{ item.title }}</div>
                            <div class="text-muted" style="font-size: 0.78rem;">{{ item.subtitle }}</div>
                        </div>
                        <span class="badge bg-light text-dark border">{{ item.type }}</span>
                    </button>
                    <div v-if="combinedItems.length === 0" class="p-4 text-center text-muted small">
                        {{ t('state.emptyTitle') }} — "{{ query }}"
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
