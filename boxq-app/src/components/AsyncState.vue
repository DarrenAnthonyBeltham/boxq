<script setup lang="ts">
import { useI18n } from '../i18n';

interface Props {
    loading?: boolean;
    error?: string | null;
    empty?: boolean;
    loadingText?: string;
    emptyTitle?: string;
    emptyMessage?: string;
    emptyIcon?: string;
    retryable?: boolean;
    compact?: boolean;
}

withDefaults(defineProps<Props>(), {
    loading: false,
    error: null,
    empty: false,
    loadingText: '',
    emptyTitle: '',
    emptyMessage: '',
    emptyIcon: 'fa-inbox',
    retryable: true,
    compact: false,
});

const emit = defineEmits<{
    (e: 'retry'): void;
}>();

const { t } = useI18n();
</script>

<template>
    <div
        v-if="loading"
        data-testid="async-loading"
        role="status"
        aria-live="polite"
        class="text-center text-muted"
        :class="compact ? 'py-4' : 'py-5'"
    >
        <div class="spinner-border text-primary mb-2" role="presentation"></div>
        <div class="small fw-medium">{{ loadingText || t('state.loading') }}</div>
    </div>

    <div
        v-else-if="error"
        data-testid="async-error"
        role="alert"
        class="alert alert-danger border-0 shadow-sm rounded-3 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3 mb-0"
        :class="compact ? 'p-3' : 'p-4'"
    >
        <div class="d-flex align-items-start gap-3">
            <i class="fa-solid fa-circle-exclamation fs-4 text-danger mt-1" aria-hidden="true"></i>
            <div>
                <div class="fw-bold text-danger">{{ t('state.errorTitle') }}</div>
                <div class="small text-dark">{{ error }}</div>
            </div>
        </div>
        <div class="d-flex gap-2 flex-shrink-0">
            <slot name="error-actions"></slot>
            <button
                v-if="retryable"
                type="button"
                data-testid="async-retry"
                class="btn btn-sm btn-danger fw-bold px-3"
                @click="emit('retry')"
            >
                <i class="fa-solid fa-rotate-right me-1" aria-hidden="true"></i>{{ t('state.retry') }}
            </button>
        </div>
    </div>

    <div
        v-else-if="empty"
        data-testid="async-empty"
        class="text-center text-muted"
        :class="compact ? 'py-4' : 'py-5'"
    >
        <i class="fa-solid fs-2 opacity-50 mb-2 d-block" :class="emptyIcon" aria-hidden="true"></i>
        <div class="fw-semibold text-dark mb-1">{{ emptyTitle || t('state.emptyTitle') }}</div>
        <div v-if="emptyMessage" class="small text-muted mb-3">{{ emptyMessage }}</div>
        <slot name="empty-actions"></slot>
    </div>

    <slot v-else></slot>
</template>
