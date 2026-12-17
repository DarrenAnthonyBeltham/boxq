<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useI18n } from '../i18n';
import api from '../services/api';

interface VendorNotification {
    _id: string;
    title: string;
    message: string;
    is_read: boolean;
    created_at: string;
}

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
const showNotifMenu = ref(false);
const notifications = ref<VendorNotification[]>([]);
let notifTimer: ReturnType<typeof setInterval> | null = null;

const unreadCount = computed(() => notifications.value.filter(n => !n.is_read).length);

const fetchNotifications = async () => {
    try {
        const res = await api.get('/notifications');
        notifications.value = Array.isArray(res.data) ? res.data : [];
    } catch {
        // Non-fatal
    }
};

const markAllAsRead = async () => {
    try {
        await api.post('/notifications/read');
        notifications.value = notifications.value.map(n => ({ ...n, is_read: true }));
        showNotifMenu.value = false;
    } catch {
        // Non-fatal
    }
};

const closeMenus = (e: MouseEvent) => {
    const target = e.target as HTMLElement;
    if (!target.closest('.vendor-notif-container')) {
        showNotifMenu.value = false;
    }
};

onMounted(() => {
    document.addEventListener('click', closeMenus);
    if (authStore.isAuthenticated) {
        fetchNotifications();
        notifTimer = setInterval(fetchNotifications, 30000);
    }
});

onUnmounted(() => {
    document.removeEventListener('click', closeMenus);
    if (notifTimer) clearInterval(notifTimer);
});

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
                    <span>BoxQ <span class="fw-light text-white-50">| {{ t('vendor.portalLabel') }}</span></span>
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
                                <i class="fa-solid fa-file-invoice me-2" aria-hidden="true"></i>{{ t('vendor.myOrders') }}
                            </router-link>
                        </li>
                        <li class="nav-item">
                            <router-link
                                to="/vendor/account"
                                class="nav-link px-3 rounded"
                                :class="{ 'active bg-white bg-opacity-10': route.path === '/vendor/account' }"
                                @click="isNavOpen = false"
                            >
                                <i class="fa-regular fa-user me-2" aria-hidden="true"></i>{{ t('header.myProfile', 'My Profile') }}
                            </router-link>
                        </li>
                    </ul>
                    <div class="vendor-user-bar d-flex flex-column flex-lg-row align-items-stretch align-items-lg-center gap-3 mt-3 mt-lg-0 pt-3 pt-lg-0">
                        <div class="text-white text-start text-lg-end">
                            <div class="fw-bold small lh-1">{{ currentUser.name }}</div>
                            <div class="text-white-50" style="font-size: 0.75rem;">{{ currentUser.email }}</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <div class="vendor-notif-container position-relative">
                                <button
                                    type="button"
                                    class="btn btn-outline-light btn-sm position-relative"
                                    aria-label="Notifications"
                                    @click.stop="showNotifMenu = !showNotifMenu"
                                >
                                    <i class="fa-regular fa-bell" aria-hidden="true"></i>
                                    <span v-if="unreadCount > 0" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.6rem;">
                                        {{ unreadCount }}
                                    </span>
                                </button>
                                <div v-show="showNotifMenu" class="dropdown-menu dropdown-menu-end shadow border-0 mt-2 p-0 show" style="position: absolute; right: 0; top: 100%; width: min(320px, 85vw);">
                                    <div class="p-2 px-3 bg-light border-bottom d-flex justify-content-between align-items-center">
                                        <span class="fw-bold small text-dark">{{ t('header.notifications', 'Notifications') }}</span>
                                        <button v-if="unreadCount > 0" type="button" class="btn btn-link btn-sm p-0 text-decoration-none" @click="markAllAsRead">
                                            {{ t('header.markAllRead', 'Mark all as read') }}
                                        </button>
                                    </div>
                                    <div style="max-height: 260px; overflow-y: auto;">
                                        <div v-if="notifications.length === 0" class="p-3 text-center text-muted small">
                                            {{ t('header.noNotifications', 'You have no notifications.') }}
                                        </div>
                                        <div v-for="n in notifications" :key="n._id" class="p-2 px-3 border-bottom small" :class="n.is_read ? 'bg-white' : 'bg-light'">
                                            <div class="fw-bold text-dark">{{ n.title }}</div>
                                            <div class="text-muted">{{ n.message }}</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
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
