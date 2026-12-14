<script setup lang="ts">
import { ref, computed } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useI18n } from '../i18n';

const router = useRouter();
const route = useRoute();
const authStore = useAuthStore();
const { locale, setLocale, t } = useI18n();

const currentUser = computed(() => ({
    name: authStore.currentUser?.name || '',
    email: authStore.currentUser?.email || '',
    role: authStore.currentUser?.role || '',
}));
const isNavOpen = ref(false);

const handleLogout = async () => {
    await authStore.logout();
    router.push('/login');
};

const toggleNav = () => {
    isNavOpen.value = !isNavOpen.value;
};
</script>

<script lang="ts">
export default { name: 'VendorLayout' };
</script>

<template>
    <div class="bg-light d-flex flex-column smooth-layout" style="min-height: 100dvh;">
        <nav class="navbar navbar-expand-lg navbar-dark sticky-top shadow-sm" style="background-color: #1e1e2d;">
            <div class="container">
                <router-link to="/vendor/dashboard" class="navbar-brand d-flex align-items-center gap-2 fw-bold">
                    <div class="bg-primary rounded p-2 d-flex align-items-center justify-content-center">
                        <i class="fa-solid fa-handshake text-white fs-5" aria-hidden="true"></i>
                    </div>
                    <span>BoxQ <span class="fw-light text-white-50">| Supplier Portal</span></span>
                </router-link>

                <button
                    class="navbar-toggler border-0 shadow-none"
                    type="button"
                    aria-label="Toggle supplier navigation"
                    :aria-expanded="isNavOpen"
                    @click="toggleNav"
                >
                    <span class="navbar-toggler-icon"></span>
                </button>

                <div class="collapse navbar-collapse" :class="{ show: isNavOpen }">
                    <ul class="navbar-nav me-auto mb-2 mb-lg-0 mt-3 mt-lg-0">
                        <li class="nav-item">
                            <router-link
                                to="/vendor/dashboard"
                                class="nav-link px-3 rounded"
                                :class="{ 'active bg-white bg-opacity-10': route.path === '/vendor/dashboard' }"
                                @click="isNavOpen = false"
                            >
                                <i class="fa-solid fa-file-invoice me-2" aria-hidden="true"></i>My Orders
                            </router-link>
                        </li>
                    </ul>
                    <div class="vendor-user-bar d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center gap-3 mt-3 mt-lg-0 pt-3 pt-lg-0">
                        <div class="text-white text-start text-lg-end">
                            <div class="fw-bold small lh-1">{{ currentUser.name }}</div>
                            <div class="text-white-50" style="font-size: 0.75rem;">{{ currentUser.email }}</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <div class="btn-group btn-group-sm" role="group" aria-label="Language switcher">
                                <button type="button" class="btn" :class="locale === 'en' ? 'btn-primary' : 'btn-outline-light'" @click="setLocale('en')">EN</button>
                                <button type="button" class="btn" :class="locale === 'id' ? 'btn-primary' : 'btn-outline-light'" @click="setLocale('id')">ID</button>
                            </div>
                            <button @click="handleLogout" class="btn btn-outline-light btn-sm fw-bold flex-grow-1 flex-lg-grow-0">
                                <i class="fa-solid fa-right-from-bracket me-2" aria-hidden="true"></i>{{ t('header.signOut', 'Sign Out') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </nav>

        <main class="flex-grow-1 py-4 py-md-5 container">
            <slot></slot>
        </main>

        <footer class="bg-white border-top py-4 mt-auto">
            <div class="container text-center text-muted small">
                &copy; 2026 BoxQ Procurement Systems. All rights reserved.
            </div>
        </footer>
    </div>
</template>

<style scoped>
.smooth-layout {
    transition: all 0.3s ease-in-out;
}
.nav-link {
    transition: all 0.2s ease;
}
.nav-link:hover {
    background-color: rgba(255, 255, 255, 0.05);
}
@media (max-width: 991.98px) {
    .vendor-user-bar {
        border-top: 1px solid rgba(255, 255, 255, 0.15);
    }
}
</style>
