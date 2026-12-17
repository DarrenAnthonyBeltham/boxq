<script setup lang="ts">
import { useI18n } from '../i18n';

interface Props {
    currentPage: number;
    lastPage: number;
    total?: number;
}

defineProps<Props>();

const emit = defineEmits<{
    (e: 'change', page: number): void;
}>();

const { t } = useI18n();
</script>

<template>
    <div
        v-if="lastPage > 1"
        class="card-footer bg-white border-top px-4 py-3 d-flex justify-content-between align-items-center"
    >
        <span class="text-muted small">
            {{ t('pagination.summary', { current: currentPage, last: lastPage }) }}
            <span v-if="total !== undefined"> {{ t('pagination.total', { total }) }}</span>
        </span>
        <div class="btn-group shadow-sm">
            <button
                type="button"
                class="btn btn-light border btn-sm"
                :aria-label="t('pagination.previous')"
                :disabled="currentPage <= 1"
                @click="emit('change', currentPage - 1)"
            >
                <i class="fa-solid fa-chevron-left" aria-hidden="true"></i>
            </button>
            <button
                type="button"
                class="btn btn-light border btn-sm"
                :aria-label="t('pagination.next')"
                :disabled="currentPage >= lastPage"
                @click="emit('change', currentPage + 1)"
            >
                <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
    </div>
</template>
