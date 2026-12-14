<script setup lang="ts">
import { useRouter } from 'vue-router';

const router = useRouter();
</script>

<template>
    <div class="d-flex align-items-center justify-content-center bg-light p-4" style="min-height: 100dvh;">
        <div class="card border-0 shadow-sm rounded-4 text-center p-5" style="max-width: 440px; width: 100%;">
            <i class="fa-solid fa-compass fa-3x text-secondary mb-3" aria-hidden="true"></i>
            <h3 class="fw-bold text-dark mb-2">Page Not Found</h3>
            <p class="text-muted small mb-4">The page you requested does not exist or you do not have access to it.</p>
            <div class="d-flex justify-content-center gap-2">
                <button type="button" class="btn btn-outline-secondary" @click="router.back()">Go Back</button>
                <router-link to="/" class="btn btn-dark fw-bold">Return to Dashboard</router-link>
            </div>
        </div>
    </div>
</template>
