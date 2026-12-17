<script setup lang="ts">
import { ref, onMounted, computed, onUnmounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import { useAuthStore } from '../stores/auth';
import { NAV_ITEMS, canAccessRoles } from '../config/navigation';
import { useI18n } from '../i18n';
import CommandPalette from '../components/CommandPalette.vue';
import api, { API_ORIGIN } from '../services/api';

interface User {
    name: string;
    role: string;
    department: string;
    avatar?: string;
}

interface Notification {
    _id: string;
    title: string;
    message: string;
    type: string;
    link: string;
    is_read: boolean;
    created_at: string;
}

const route = useRoute();
const router = useRouter();
const toast = useToast();
const authStore = useAuthStore();
const { locale, setLocale, t } = useI18n();
const paletteRef = ref<InstanceType<typeof CommandPalette> | null>(null);
const mobileSidebarOpen = ref(false);

const currentUser = computed<User>(() => ({
    name: authStore.currentUser?.name || '',
    role: authStore.currentUser?.role || '',
    department: authStore.currentUser?.department || '',
    avatar: authStore.currentUser?.avatar || '',
}));

const avatarSrc = computed(() => {
    if (!currentUser.value.avatar) return '';
    return currentUser.value.avatar.startsWith('http')
        ? currentUser.value.avatar
        : `${API_ORIGIN}${currentUser.value.avatar}`;
});

const mainNavItems = computed(() =>
    NAV_ITEMS.filter(item => item.section === 'main' && canAccessRoles(currentUser.value.role, item.roles))
);

const adminNavItems = computed(() =>
    NAV_ITEMS.filter(item => item.section === 'admin' && canAccessRoles(currentUser.value.role, item.roles))
);

const notifications = ref<Notification[]>([]);
let notificationInterval: ReturnType<typeof setInterval> | null = null;

const showUserMenu = ref(false);
const showNotifMenu = ref(false);

const toggleUserMenu = () => {
    showNotifMenu.value = false;
    showUserMenu.value = !showUserMenu.value;
};

const toggleNotifMenu = () => {
    showUserMenu.value = false;
    showNotifMenu.value = !showNotifMenu.value;
};

const closeMenus = (e: MouseEvent) => {
    const target = e.target as HTMLElement;
    if (!target.closest('.user-menu-container')) {
        showUserMenu.value = false;
    }
    if (!target.closest('.notif-menu-container')) {
        showNotifMenu.value = false;
    }
};

const handleLayoutEscape = (e: KeyboardEvent) => {
    if (e.key === 'Escape') {
        showUserMenu.value = false;
        showNotifMenu.value = false;
        mobileSidebarOpen.value = false;
    }
};

const pageTitle = computed(() => {
    const matchedNav = NAV_ITEMS.find(item => item.to === route.path || (item.prefixMatch && route.path.startsWith(item.to) && item.to !== '/'));
    if (matchedNav) {
        return t(`nav.${matchedNav.label}`, matchedNav.label);
    }
    return route.name?.toString().replace(/-/g, ' ').replace(/\b\w/g, l => l.toUpperCase()) || '';
});

const fetchNotifications = async () => {
    try {
        const response = await api.get('/notifications');
        notifications.value = response.data;
    } catch (error) {
    }
};

const markAllAsRead = async () => {
    try {
        await api.post('/notifications/read');
        notifications.value = notifications.value.map(n => ({ ...n, is_read: true }));
        showNotifMenu.value = false;
    } catch {
        toast.error('Failed to mark notifications as read.');
    }
};

onMounted(async () => {
    document.addEventListener('click', closeMenus);
    window.addEventListener('keydown', handleLayoutEscape);
    if (authStore.isAuthenticated) {
        fetchNotifications();
        const userId = authStore.currentUser?.id || authStore.currentUser?._id;
        const hasPusherKey = Boolean(import.meta.env.VITE_PUSHER_APP_KEY);

        if (hasPusherKey && userId) {
            try {
                const { getEcho } = await import('../services/echo');
                const echo = getEcho(authStore.token);
                if (echo) {
                    echo.private(`App.Models.User.${userId}`).listen('.notification.created', (payload: Notification) => {
                        notifications.value = [payload, ...notifications.value].slice(0, 50);
                        toast.info(`${payload.title}: ${payload.message}`);
                    });
                    notificationInterval = setInterval(fetchNotifications, 60000);
                    return;
                }
            } catch {
                // Fall back to polling if WebSocket client fails to initialize
            }
        }

        notificationInterval = setInterval(fetchNotifications, 20000);
    }
});

watch(() => route.fullPath, () => {
    mobileSidebarOpen.value = false;
});

onUnmounted(() => {
    document.removeEventListener('click', closeMenus);
    window.removeEventListener('keydown', handleLayoutEscape);
    if (notificationInterval) {
        clearInterval(notificationInterval);
    }
});

const unreadCount = computed(() => {
    return notifications.value.filter(n => !n.is_read).length;
});

const getIconForType = (type: string) => {
    const map: Record<string, string> = {
        'info': 'fa-file-invoice text-primary',
        'warning': 'fa-triangle-exclamation text-warning',
        'success': 'fa-check text-success',
        'danger': 'fa-xmark text-danger'
    };
    return map[type] || 'fa-bell text-secondary';
};

const getBgForType = (type: string) => {
    const map: Record<string, string> = {
        'info': 'bg-primary bg-opacity-10',
        'warning': 'bg-warning bg-opacity-10',
        'success': 'bg-success bg-opacity-10',
        'danger': 'bg-danger bg-opacity-10'
    };
    return map[type] || 'bg-secondary bg-opacity-10';
};

const formatTime = (dateString: string) => {
    const date = new Date(dateString);
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) + ' - ' + date.toLocaleDateString();
};

const handleNotificationClick = async (notif: Notification) => {
    showNotifMenu.value = false;

    if (!notif.is_read) {
        try {
            await api.post('/notifications/read', { id: notif._id });
            notifications.value = notifications.value.map(n =>
                n._id === notif._id ? { ...n, is_read: true } : n
            );
        } catch {}
    }

    if (notif.link) {
        const correctLink = notif.link.replace('/requisitions/', '/requisition/');
        router.push(correctLink);
    }
};

const handleLogout = async () => {
    showUserMenu.value = false;
    if (import.meta.env.VITE_PUSHER_APP_KEY) {
        import('../services/echo').then(({ disconnectEcho }) => disconnectEcho()).catch(() => undefined);
    }
    await authStore.logout();
    router.push('/login');
};

const isActive = (path: string) => route.path === path;
const isPrefixActive = (path: string) => route.path.startsWith(path) && path !== '/';
</script>

<script lang="ts">
export default { name: 'MainLayout' }
</script>

<template>
    <div class="d-flex boxq-app-shell">
        <CommandPalette ref="paletteRef" />

        <div
            v-if="mobileSidebarOpen"
            class="position-fixed top-0 start-0 w-100 h-100 bg-dark bg-opacity-50 d-lg-none"
            style="z-index: 1035;"
            aria-hidden="true"
            @click="mobileSidebarOpen = false"
        ></div>

        <aside
            class="sidebar boxq-sidebar position-fixed top-0 bottom-0 d-flex flex-column"
            :class="{ 'sidebar-open': mobileSidebarOpen }"
            aria-label="Primary Navigation"
        >
            <div class="p-3 p-lg-4 d-flex align-items-center justify-content-between mt-1">
                <div class="d-flex align-items-center">
                    <i class="fa-solid fa-box-open text-primary fs-2 me-3" aria-hidden="true"></i>
                    <h3 class="fw-bold mb-0 text-white tracking-wide">BoxQ</h3>
                </div>
                <button
                    type="button"
                    class="btn btn-sm btn-outline-secondary border-0 text-white d-lg-none"
                    aria-label="Close navigation menu"
                    @click="mobileSidebarOpen = false"
                >
                    <i class="fa-solid fa-xmark fs-5" aria-hidden="true"></i>
                </button>
            </div>

            <div class="px-4 mb-4">
                <hr class="border-secondary opacity-25 m-0">
            </div>

            <div class="px-3 flex-grow-1 boxq-dark-scroll" style="overflow-y: auto; overflow-x: hidden;">
                <ul class="nav flex-column gap-2">
                    <li v-for="item in mainNavItems" :key="item.to" class="nav-item">
                        <router-link
                            :to="item.to"
                            class="nav-link rounded-3 px-3 py-2 d-flex align-items-center transition-all"
                            :class="(item.prefixMatch ? isPrefixActive(item.to) : isActive(item.to)) ? 'bg-primary text-white shadow-sm' : 'text-secondary text-opacity-75 hover-text-white'"
                        >
                            <i :class="item.icon" class="fs-5 me-3" style="width: 24px; text-align: center;"></i>
                            <span class="fw-medium fs-6">{{ t('nav.' + item.label, item.label) }}</span>
                        </router-link>
                    </li>

                    <li v-if="adminNavItems.length > 0" class="nav-item mt-4">
                        <div class="px-3 mb-2 text-uppercase text-secondary small fw-bold" style="font-size: 0.7rem; letter-spacing: 1px;">{{ t('header.adminSection', 'Administration') }}</div>
                    </li>
                    <li v-for="item in adminNavItems" :key="item.to" class="nav-item">
                        <router-link
                            :to="item.to"
                            class="nav-link rounded-3 px-3 py-2 d-flex align-items-center transition-all"
                            :class="(item.prefixMatch ? isPrefixActive(item.to) : isActive(item.to)) ? 'bg-primary text-white shadow-sm' : 'text-secondary text-opacity-75 hover-text-white'"
                        >
                            <i :class="item.icon" class="fs-5 me-3" style="width: 24px; text-align: center;"></i>
                            <span class="fw-medium fs-6">{{ t('nav.' + item.label, item.label) }}</span>
                        </router-link>
                    </li>
                </ul>
            </div>

            <div class="p-3 mt-auto border-top border-secondary border-opacity-25">
                <div class="user-menu-container position-relative w-100">
                    <button @click.stop="toggleUserMenu" class="btn btn-dark w-100 border-0 d-flex align-items-center justify-content-between p-3 rounded-3 shadow-sm" type="button" style="background-color: #2b2b40;">
                        <div class="d-flex align-items-center overflow-hidden">
                            <img
                                v-if="avatarSrc"
                                :src="avatarSrc"
                                alt="User avatar"
                                width="38"
                                height="38"
                                class="rounded-circle object-fit-cover me-3 flex-shrink-0"
                                style="width: 38px; height: 38px;"
                            >
                            <div v-else class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold me-3 flex-shrink-0" style="width: 38px; height: 38px;">
                                {{ currentUser.name.charAt(0).toUpperCase() }}
                            </div>
                            <div class="text-start text-truncate">
                                <div class="fw-bold text-white text-truncate fs-6" style="line-height: 1.2;">{{ currentUser.name }}</div>
                                <div class="text-secondary small text-truncate text-capitalize" style="font-size: 0.75rem;">{{ currentUser.role }}</div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-up text-secondary ms-2 small" aria-hidden="true"></i>
                    </button>
                    <ul v-show="showUserMenu" class="dropdown-menu dropdown-menu-dark shadow border-0 w-100 mb-2 show" style="position: absolute; bottom: 100%; left: 0;">
                        <li>
                            <button @click="router.push('/profile'); showUserMenu = false" class="dropdown-item py-2 d-flex align-items-center text-white w-100 text-start bg-transparent border-0 hover-bg-dark">
                                <i class="fa-regular fa-user me-3 w-15px"></i> {{ t('header.myProfile', 'My Profile') }}
                            </button>
                        </li>
                        <li>
                            <button @click="router.push('/settings'); showUserMenu = false" class="dropdown-item py-2 d-flex align-items-center text-white w-100 text-start bg-transparent border-0 hover-bg-dark">
                                <i class="fa-solid fa-gear me-3 w-15px"></i> {{ t('header.settings', 'Settings') }}
                            </button>
                        </li>
                        <li><hr class="dropdown-divider border-secondary opacity-25"></li>
                        <li>
                            <button @click="handleLogout" class="dropdown-item py-2 text-danger d-flex align-items-center fw-bold w-100 text-start border-0 bg-transparent hover-bg-dark">
                                <i class="fa-solid fa-right-from-bracket me-3 w-15px"></i> {{ t('header.signOut', 'Sign Out') }}
                            </button>
                        </li>
                    </ul>
                </div>
            </div>
        </aside>

        <main class="flex-grow-1 position-relative boxq-main">
            <header class="boxq-topbar bg-white border-bottom px-3 px-md-4 py-2 py-md-3 d-flex justify-content-between align-items-center sticky-top z-3 gap-2">
                <div class="d-flex align-items-center gap-2 gap-md-3 min-w-0">
                    <button
                        @click="mobileSidebarOpen = !mobileSidebarOpen"
                        class="btn btn-light d-lg-none flex-shrink-0"
                        type="button"
                        aria-label="Toggle Menu"
                        :aria-expanded="mobileSidebarOpen"
                    >
                        <i class="fa-solid fa-bars" aria-hidden="true"></i>
                    </button>
                    <h5 class="fw-bold text-dark mb-0 d-none d-md-block text-truncate">{{ pageTitle }}</h5>
                </div>
                <div class="d-flex align-items-center gap-2 gap-md-3 flex-shrink-0">
                    <button
                        type="button"
                        @click="paletteRef?.open()"
                        aria-label="Open global search"
                        class="btn btn-light border rounded-pill px-2 px-sm-3 py-1 d-flex align-items-center gap-2 text-muted small"
                    >
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <span class="d-none d-sm-inline">{{ t('header.search', 'Search...') }}</span>
                        <kbd class="bg-white text-secondary border small d-none d-md-inline">Ctrl+K</kbd>
                    </button>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Language switcher">
                        <button type="button" class="btn" :class="locale === 'en' ? 'btn-dark' : 'btn-outline-secondary'" @click="setLocale('en')">EN</button>
                        <button type="button" class="btn" :class="locale === 'id' ? 'btn-dark' : 'btn-outline-secondary'" @click="setLocale('id')">ID</button>
                    </div>
                    <div class="notif-menu-container position-relative">
                        <button
                            @click.stop="toggleNotifMenu"
                            class="btn btn-light position-relative rounded-circle p-2"
                            type="button"
                            aria-label="Notifications"
                            :aria-expanded="showNotifMenu"
                            style="width: 40px; height: 40px;"
                        >
                            <i class="fa-regular fa-bell" aria-hidden="true"></i>
                            <span v-if="unreadCount > 0" class="position-absolute top-0 start-100 translate-middle p-1 bg-danger border border-light rounded-circle">
                                <span class="visually-hidden">New alerts</span>
                            </span>
                        </button>
                        <ul v-show="showNotifMenu" class="dropdown-menu dropdown-menu-end shadow border-0 mt-2 p-0 overflow-hidden show boxq-notif-dropdown">
                            <li class="p-3 border-bottom bg-light d-flex justify-content-between align-items-center">
                                <h6 class="mb-0 fw-bold text-dark">{{ t('header.notifications', 'Notifications') }} <span v-if="unreadCount > 0" class="badge bg-danger ms-1">{{ unreadCount }}</span></h6>
                            </li>
                            <li>
                                <ul class="list-unstyled mb-0 boxq-scroll" style="max-height: 350px; overflow-y: auto;">
                                    <li v-if="notifications.length === 0" class="p-4 text-center text-muted small">
                                        {{ t('header.noNotifications', 'You have no notifications.') }}
                                    </li>
                                    <li v-for="notif in notifications" :key="notif._id" class="border-bottom">
                                        <button @click="handleNotificationClick(notif)" class="dropdown-item py-3 px-3 text-wrap w-100 text-start border-0 hover-bg-light" :class="notif.is_read ? 'bg-white' : 'bg-light'">
                                            <div class="d-flex align-items-start">
                                                <div class="rounded-circle p-2 me-3 mt-1" :class="getBgForType(notif.type)">
                                                    <i class="fa-solid" :class="getIconForType(notif.type)" style="width: 16px; text-align: center;"></i>
                                                </div>
                                                <div>
                                                    <p class="mb-1 small text-dark" :class="notif.is_read ? '' : 'fw-bold'">{{ notif.title }}</p>
                                                    <p class="mb-1 text-muted" style="font-size: 0.8rem;">{{ notif.message }}</p>
                                                    <p class="mb-0 text-secondary" style="font-size: 0.7rem;">{{ formatTime(notif.created_at) }}</p>
                                                </div>
                                            </div>
                                        </button>
                                    </li>
                                </ul>
                            </li>
                            <li v-if="unreadCount > 0" class="p-2 border-top bg-light">
                                <button @click="markAllAsRead" class="btn btn-link text-decoration-none w-100 text-center small fw-bold text-primary py-1 border-0 bg-transparent">{{ t('header.markAllRead', 'Mark all as read') }}</button>
                            </li>
                        </ul>
                    </div>
                </div>
            </header>

            <div class="boxq-page-content p-3 p-sm-4 p-xl-5">
                <slot></slot>
            </div>
        </main>
    </div>
</template>

<style scoped>
.boxq-app-shell {
    min-height: 100dvh;
    background-color: #f4f6f9;
}
.boxq-sidebar {
    width: var(--boxq-sidebar-width, 260px);
    background-color: #1e1e2d;
    z-index: 1040;
    padding-top: env(safe-area-inset-top, 0px);
    padding-bottom: env(safe-area-inset-bottom, 0px);
    padding-left: env(safe-area-inset-left, 0px);
    contain: layout style;
}
.boxq-topbar {
    padding-top: max(0.6rem, env(safe-area-inset-top, 0px)) !important;
    min-height: 60px;
}
.boxq-notif-dropdown {
    position: absolute;
    top: 100%;
    right: 0;
    width: min(340px, calc(100vw - 1.5rem));
}
.boxq-page-content {
    max-width: 1600px;
    margin-inline: auto;
    padding-bottom: max(2rem, env(safe-area-inset-bottom, 0px)) !important;
}
.hover-text-white:hover {
    color: #ffffff !important;
    background-color: rgba(255, 255, 255, 0.05);
}
.hover-bg-dark:hover {
    background-color: rgba(255, 255, 255, 0.1) !important;
}
.hover-bg-light:hover {
    background-color: #f8fafc !important;
}
.w-15px {
    width: 15px;
    text-align: center;
}
.transition-all {
    transition: all 0.2s ease-in-out;
}
.boxq-main {
    margin-left: var(--boxq-sidebar-width, 260px);
    min-width: 0;
    width: 100%;
}
@media (max-width: 1199.98px) and (min-width: 992px) {
    .boxq-app-shell {
        --boxq-sidebar-width: 228px;
    }
}
@media (max-width: 991.98px) {
    .boxq-sidebar {
        width: min(280px, 84vw);
        transform: translateX(-100%);
        transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .boxq-sidebar.sidebar-open {
        transform: translateX(0);
    }
    .boxq-main {
        margin-left: 0;
    }
}
@media (prefers-reduced-motion: reduce) {
    .boxq-sidebar {
        transition: none;
    }
}
</style>