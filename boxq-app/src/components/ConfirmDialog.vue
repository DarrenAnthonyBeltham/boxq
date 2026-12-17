<script setup lang="ts">
import { watch, nextTick, ref, computed } from 'vue';
import { dialogState, closeDialog } from '../composables/useDialog';
import { useI18n } from '../i18n';

const { t } = useI18n();
const inputRef = ref<HTMLInputElement | null>(null);

const cancelText = computed(() =>
    !dialogState.cancelLabel || dialogState.cancelLabel === 'Cancel' ? t('common.cancel') : dialogState.cancelLabel
);
const confirmText = computed(() =>
    !dialogState.confirmLabel || dialogState.confirmLabel === 'Confirm' ? t('common.confirm') : dialogState.confirmLabel
);

watch(() => dialogState.open, async (isOpen) => {
    if (isOpen && dialogState.mode === 'prompt') {
        await nextTick();
        inputRef.value?.focus();
    }
});

const handleSubmit = () => {
    if (dialogState.mode === 'prompt' && dialogState.required && !dialogState.inputValue.trim()) {
        return;
    }
    closeDialog(true);
};
</script>

<template>
    <div v-if="dialogState.open" class="modal-backdrop fade show" style="opacity: 0.55; z-index: 1095;"></div>
    <div
        v-if="dialogState.open"
        class="modal d-block"
        style="z-index: 1100;"
        tabindex="-1"
        role="dialog"
        aria-modal="true"
        @click.self="closeDialog(false)"
        @keydown.escape.stop="closeDialog(false)"
    >
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-header" :class="dialogState.danger ? 'bg-danger text-white' : 'bg-dark text-white'">
                    <h6 class="modal-title fw-bold mb-0">{{ dialogState.title }}</h6>
                    <button type="button" class="btn-close btn-close-white" :aria-label="t('common.close')" @click="closeDialog(false)"></button>
                </div>
                <form @submit.prevent="handleSubmit">
                    <div class="modal-body p-4">
                        <p class="mb-0 text-dark small">{{ dialogState.message }}</p>
                        <input
                            v-if="dialogState.mode === 'prompt'"
                            ref="inputRef"
                            v-model="dialogState.inputValue"
                            type="text"
                            class="form-control mt-3"
                            :placeholder="dialogState.placeholder"
                            :required="dialogState.required"
                        >
                    </div>
                    <div class="modal-footer border-top-0 pt-0">
                        <button type="button" class="btn btn-light btn-sm px-3" @click="closeDialog(false)">
                            {{ cancelText }}
                        </button>
                        <button
                            type="submit"
                            class="btn btn-sm fw-bold px-3"
                            :class="dialogState.danger ? 'btn-danger' : 'btn-dark'"
                            :disabled="dialogState.mode === 'prompt' && dialogState.required && !dialogState.inputValue.trim()"
                        >
                            {{ confirmText }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
