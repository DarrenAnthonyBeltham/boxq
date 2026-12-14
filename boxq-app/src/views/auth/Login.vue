<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import axios from 'axios';
import api from '../../services/api';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import AuthLayout from '../../layouts/AuthLayout.vue';

interface SsoProvider {
    id: string;
    name: string;
    configured: boolean;
    redirect_endpoint?: string;
}

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const { locale, setLocale, t } = useI18n();

const form = reactive({
    email: '',
    password: '',
});

const loading = ref(false);
const errorMessage = ref('');
const ssoProviders = ref<SsoProvider[]>([]);

// 2FA challenge state
const requiresTwoFactor = ref(false);
const challengeToken = ref('');
const useRecovery = ref(false);
const totpCode = ref('');
const recoveryCode = ref('');

onMounted(async () => {
    // Handle SSO redirect callback (?sso_token=... or ?sso_error=...)
    const ssoToken = route.query.sso_token as string | undefined;
    const ssoError = route.query.sso_error as string | undefined;

    if (ssoError) {
        errorMessage.value = ssoError;
    } else if (ssoToken) {
        loading.value = true;
        try {
            localStorage.setItem('token', ssoToken);
            const meRes = await api.get('/user', {
                headers: { Authorization: `Bearer ${ssoToken}` },
            });
            authStore.setAuth(meRes.data.data || meRes.data, ssoToken);
            router.replace('/');
            return;
        } catch {
            localStorage.removeItem('token');
            errorMessage.value = 'SSO session verification failed. Please sign in again.';
        } finally {
            loading.value = false;
        }
    }

    try {
        const res = await api.get('/auth/sso/providers');
        ssoProviders.value = (res.data.providers || []).filter((p: SsoProvider) => p.configured);
    } catch {
        ssoProviders.value = [];
    }
});

const handleLogin = async () => {
    loading.value = true;
    errorMessage.value = '';
    try {
        const response = await api.post('/login', form);

        if (response.data?.requires_two_factor && response.data?.challenge_token) {
            requiresTwoFactor.value = true;
            challengeToken.value = response.data.challenge_token;
            totpCode.value = '';
            recoveryCode.value = '';
            return;
        }

        authStore.setAuth(response.data.user, response.data.token);
        router.push('/');
    } catch (error) {
        if (axios.isAxiosError(error) && error.response) {
            const status = error.response.status;
            if (status === 404) {
                errorMessage.value = 'No account found for this email address.';
            } else if (status === 401) {
                errorMessage.value = 'Incorrect password.';
            } else if (status === 500) {
                errorMessage.value = '500 Internal Server Error. Check backend logs.';
            } else {
                errorMessage.value = error.response.data?.message || 'Login failed. Please try again.';
            }
        } else {
            errorMessage.value = 'Network error. Please check your connection.';
        }
    } finally {
        loading.value = false;
    }
};

const handleTwoFactorVerify = async () => {
    loading.value = true;
    errorMessage.value = '';
    try {
        const payload = useRecovery.value
            ? { challenge_token: challengeToken.value, recovery_code: recoveryCode.value.trim() }
            : { challenge_token: challengeToken.value, totp_code: totpCode.value.trim() };

        const response = await api.post('/login/2fa', payload);
        authStore.setAuth(response.data.user, response.data.token);
        router.push('/');
    } catch (error) {
        if (axios.isAxiosError(error) && error.response) {
            errorMessage.value = error.response.data?.message || 'Invalid verification code.';
        } else {
            errorMessage.value = 'Network error. Please try again.';
        }
    } finally {
        loading.value = false;
    }
};

const startSsoLogin = async (provider: SsoProvider) => {
    loading.value = true;
    errorMessage.value = '';
    try {
        const res = await api.get(`/auth/sso/${provider.id}/redirect`);
        if (res.data?.url) {
            window.location.href = res.data.url;
        }
    } catch (error) {
        errorMessage.value = axios.isAxiosError(error)
            ? (error.response?.data?.message || `Unable to start ${provider.name} SSO.`)
            : `Unable to start ${provider.name} SSO.`;
        loading.value = false;
    }
};

const resetTwoFactor = () => {
    requiresTwoFactor.value = false;
    challengeToken.value = '';
    totpCode.value = '';
    recoveryCode.value = '';
    errorMessage.value = '';
};
</script>

<script lang="ts">
export default {
    name: 'LoginView',
};
</script>

<template>
    <AuthLayout>
        <div class="card shadow-sm border-0 rounded-4" style="width: 420px; max-width: 94vw;">
            <div class="card-body p-4 p-sm-5">
                <div class="d-flex justify-content-end mb-2">
                    <div class="btn-group btn-group-sm" role="group" aria-label="Language">
                        <button type="button" class="btn" :class="locale === 'en' ? 'btn-dark' : 'btn-outline-secondary'" @click="setLocale('en')">EN</button>
                        <button type="button" class="btn" :class="locale === 'id' ? 'btn-dark' : 'btn-outline-secondary'" @click="setLocale('id')">ID</button>
                    </div>
                </div>

                <div class="text-center mb-4">
                    <i class="fa-solid fa-box-open fa-3x mb-3 text-dark"></i>
                    <h4 class="fw-bold">{{ requiresTwoFactor ? t('auth.twoFactorTitle') : t('auth.welcomeBack') }}</h4>
                    <p class="text-muted small">{{ requiresTwoFactor ? t('auth.twoFactorSubtitle') : t('auth.signInSubtitle') }}</p>
                </div>

                <div v-if="errorMessage" class="alert alert-danger py-2 small text-center fw-bold">
                    {{ errorMessage }}
                </div>

                <!-- Step 2: 2FA Verification -->
                <form v-if="requiresTwoFactor" @submit.prevent="handleTwoFactorVerify">
                    <div v-if="!useRecovery" class="mb-3">
                        <label class="form-label text-secondary small fw-bold text-uppercase">{{ t('auth.totpCode') }}</label>
                        <input
                            v-model="totpCode"
                            type="text"
                            inputmode="numeric"
                            maxlength="6"
                            class="form-control text-center font-monospace fs-5"
                            placeholder="000000"
                            required
                            autofocus
                        >
                    </div>
                    <div v-else class="mb-3">
                        <label class="form-label text-secondary small fw-bold text-uppercase">{{ t('auth.recoveryCode') }}</label>
                        <input
                            v-model="recoveryCode"
                            type="text"
                            class="form-control text-center font-monospace"
                            placeholder="XXXX-XXXX"
                            required
                            autofocus
                        >
                    </div>

                    <button type="submit" class="btn btn-dark w-100 py-2 mb-3 fw-medium" :disabled="loading">
                        <span v-if="loading" class="spinner-border spinner-border-sm me-2"></span>
                        {{ t('auth.verifyContinue') }}
                    </button>

                    <div class="d-flex justify-content-between small">
                        <button type="button" class="btn btn-link p-0 text-decoration-none small" @click="useRecovery = !useRecovery">
                            {{ useRecovery ? t('auth.useTotpCode') : t('auth.useRecoveryCode') }}
                        </button>
                        <button type="button" class="btn btn-link p-0 text-decoration-none text-muted small" @click="resetTwoFactor">
                            {{ t('auth.backToLogin') }}
                        </button>
                    </div>
                </form>

                <!-- Step 1: Email & Password + SSO -->
                <form v-else @submit.prevent="handleLogin">
                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold text-uppercase">{{ t('auth.email') }}</label>
                        <div class="input-group">
                            <span class="input-group-text bg-white border-end-0"><i class="fa-regular fa-envelope text-muted"></i></span>
                            <input v-model="form.email" type="email" class="form-control border-start-0 ps-0" placeholder="name@company.com" required>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label text-secondary small fw-bold text-uppercase">{{ t('auth.password') }}</label>
                        <div class="input-group">
                            <span class="input-group-text bg-white border-end-0"><i class="fa-solid fa-lock text-muted"></i></span>
                            <input v-model="form.password" type="password" class="form-control border-start-0 ps-0" placeholder="••••••••" required>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-dark w-100 py-2 mb-3 fw-medium" :disabled="loading">
                        <span v-if="loading" class="spinner-border spinner-border-sm me-2"></span>
                        {{ loading ? t('auth.signingIn') : t('auth.signIn') }}
                    </button>

                    <div v-if="ssoProviders.length > 0" class="mb-3">
                        <div class="text-center text-muted small my-2">{{ t('auth.orContinueWith') }}</div>
                        <div class="d-grid gap-2">
                            <button
                                v-for="provider in ssoProviders"
                                :key="provider.id"
                                type="button"
                                class="btn btn-outline-dark btn-sm fw-bold py-2"
                                :disabled="loading"
                                @click="startSsoLogin(provider)"
                            >
                                <i class="fa-solid fa-shield-halved me-2"></i>{{ provider.name }}
                            </button>
                        </div>
                    </div>

                    <div class="text-center">
                        <span class="text-muted small">{{ t('auth.newEmployee') }} </span>
                        <RouterLink to="/register" class="text-decoration-none fw-bold text-dark">{{ t('auth.createAccount') }}</RouterLink>
                    </div>
                </form>
            </div>
        </div>
    </AuthLayout>
</template>
