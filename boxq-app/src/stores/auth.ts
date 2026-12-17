import { defineStore } from 'pinia';
import api from '../services/api';

export interface AuthUser {
    id?: string;
    _id?: string;
    name: string;
    email: string;
    role: string;
    department: string;
    avatar?: string;
    two_factor_enabled?: boolean;
    permissions?: string[];
}

interface AuthState {
    user: AuthUser | null;
    token: string | null;
}

function readStoredUser(): AuthUser | null {
    const raw = localStorage.getItem('user');
    if (!raw) return null;
    try {
        const parsed = JSON.parse(raw);
        return parsed && typeof parsed === 'object' ? (parsed as AuthUser) : null;
    } catch {
        localStorage.removeItem('user');
        return null;
    }
}

export const useAuthStore = defineStore('auth', {
    state: (): AuthState => ({
        user: readStoredUser(),
        token: localStorage.getItem('token') || null,
    }),

    getters: {
        isAuthenticated: (state) => !!state.token,
        currentUser: (state) => state.user,
        userRole: (state) => state.user?.role || 'employee',
    },

    actions: {
        setAuth(user: AuthUser, token: string) {
            this.user = user;
            this.token = token;
            localStorage.setItem('user', JSON.stringify(user));
            localStorage.setItem('token', token);
        },

        updateUser(patch: Partial<AuthUser>) {
            const nextUser = this.user ? { ...this.user, ...patch } : (patch as AuthUser);
            this.user = nextUser;
            localStorage.setItem('user', JSON.stringify(nextUser));
        },

        async logout() {
            try {
                if (this.token) {
                    await api.post('/logout').catch(() => {});
                }
            } finally {
                this.clearAuth();
            }
        },

        clearAuth() {
            this.user = null;
            this.token = null;
            localStorage.removeItem('user');
            localStorage.removeItem('token');
        },

        async checkAuth() {
            if (!this.token) return false;
            try {
                const response = await api.get('/user');
                const user = response.data?.data || response.data;
                this.user = user;
                localStorage.setItem('user', JSON.stringify(user));
                return true;
            } catch {
                this.clearAuth();
                return false;
            }
        },
    },
});