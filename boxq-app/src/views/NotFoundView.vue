<script setup lang="ts">
import { useRouter } from 'vue-router';
import { useI18n } from '../i18n';

const router = useRouter();
const { t } = useI18n();
</script>

<template>
    <div class="d-flex align-items-center justify-content-center bg-light p-4" style="min-height: 100dvh;">
        <div class="card border-0 shadow-sm rounded-4 text-center p-5" style="max-width: 440px; width: 100%;">
            <i class="fa-solid fa-compass fa-3x text-secondary mb-3" aria-hidden="true"></i>
            <h3 class="fw-bold text-dark mb-2">{{ t('notFound.title') }}</h3>
            <p class="text-muted small mb-4">{{ t('notFound.message') }}</p>
            <div class="d-flex justify-content-center gap-2">
                <button type="button" class="btn btn-outline-secondary" @click="router.back()">{{ t('notFound.goBack') }}</button>
                <router-link to="/" class="btn btn-dark fw-bold">{{ t('notFound.returnHome') }}</router-link>
            </div>
        </div>
    </div>
</template>
