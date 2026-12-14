<script setup lang="ts">
import { onMounted, onUnmounted } from 'vue';
import { RouterView } from 'vue-router';
import ConfirmDialog from './components/ConfirmDialog.vue';
import { dialogState, closeDialog } from './composables/useDialog';

let observer: MutationObserver | null = null;

const syncBodyScrollLock = () => {
    const hasOpenModal = document.querySelector('.modal.d-block') !== null;
    document.body.style.overflow = hasOpenModal ? 'hidden' : '';
};

const handleGlobalEscape = (e: KeyboardEvent) => {
    if (e.key !== 'Escape') return;
    if (dialogState.open) {
        closeDialog(false);
        return;
    }
    const openModals = document.querySelectorAll('.modal.d-block');
    const topModal = openModals[openModals.length - 1];
    if (!topModal) return;
    const closeBtn = topModal.querySelector<HTMLButtonElement>('.btn-close');
    if (closeBtn) {
        closeBtn.click();
    }
};

onMounted(() => {
    window.addEventListener('keydown', handleGlobalEscape);
    observer = new MutationObserver(syncBodyScrollLock);
    observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleGlobalEscape);
    observer?.disconnect();
    document.body.style.overflow = '';
});
</script>

<template>
    <RouterView />
    <ConfirmDialog />
</template>
