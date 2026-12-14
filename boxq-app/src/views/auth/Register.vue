<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import axios from 'axios';
import api from '../../services/api';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import AuthLayout from '../../layouts/AuthLayout.vue';

const router = useRouter();
const authStore = useAuthStore();
const { locale, setLocale, t } = useI18n();

const form = reactive({
    name: '',
    email: '',
    department: '',
    password: '',
});
const loading = ref(false);
const errorMessage = ref('');

const handleRegister = async () => {
    loading.value = true;
    errorMessage.value = '';
    try {
        const response = await api.post('/register', form);
        authStore.setAuth(response.data.user, response.data.token);
        router.push('/');
    } catch (error) {
        if (axios.isAxiosError(error) && error.response) {
            const firstValidationError = error.response.data?.errors
                ? Object.values(error.response.data.errors).flat()[0]
                : null;
            errorMessage.value =
                (typeof firstValidationError === 'string' && firstValidationError) ||
                error.response.data?.message ||
                'Registration failed. Please check your details.';
        } else {
            errorMessage.value = 'Network error. Please check your connection.';
        }
    } finally {
        loading.value = false;
    }
};
</script>

<script lang="ts">
export default {
    name: 'RegisterView',
};
</script>

<template>
    <AuthLayout>
        <div class="card shadow-sm border-0 rounded-4" style="width: 450px; max-width: 94vw;">
            <div class="card-body p-4 p-sm-5">
                <div class="d-flex justify-content-end mb-2">
                    <div class="btn-group btn-group-sm" role="group" aria-label="Language">
                        <button type="button" class="btn" :class="locale === 'en' ? 'btn-dark' : 'btn-outline-secondary'" @click="setLocale('en')">EN</button>
                        <button type="button" class="btn" :class="locale === 'id' ? 'btn-dark' : 'btn-outline-secondary'" @click="setLocale('id')">ID</button>
                    </div>
                </div>

                <div class="text-center mb-4">
                    <h4 class="fw-bold">{{ t('auth.createAccount', 'Create Account') }}</h4>
                    <p class="text-muted small">Join your team on BoxQ.</p>
                </div>

                <div v-if="errorMessage" class="alert alert-danger py-2 small text-center">
                    {{ errorMessage }}
                </div>

                <form @submit.prevent="handleRegister">
                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold">Full Name</label>
                        <input v-model="form.name" type="text" class="form-control" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold">Work Email</label>
                        <input v-model="form.email" type="email" class="form-control" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold">{{ t('req.department', 'Department') }}</label>
                        <select v-model="form.department" class="form-select" :class="{ 'text-muted': !form.department }" required>
                            <option value="" disabled>Select Department</option>
                            <option value="Engineering">Engineering</option>
                            <option value="IT">IT</option>
                            <option value="Finance">Finance</option>
                            <option value="Marketing">Marketing</option>
                            <option value="HR">Human Resources</option>
                            <option value="Operations">Operations</option>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label class="form-label text-secondary small fw-bold">{{ t('auth.password', 'Password') }}</label>
                        <input v-model="form.password" type="password" class="form-control" minlength="8" required>
                    </div>

                    <button type="submit" class="btn btn-dark w-100 py-2 mb-3 fw-medium" :disabled="loading">
                        <span v-if="loading" class="spinner-border spinner-border-sm me-2"></span>
                        {{ t('auth.createAccount', 'Register') }}
                    </button>

                    <div class="text-center">
                        <span class="text-muted small">Already have an account? </span>
                        <RouterLink to="/login" class="text-decoration-none fw-bold text-dark">{{ t('auth.signIn', 'Sign In') }}</RouterLink>
                    </div>
                </form>
            </div>
        </div>
    </AuthLayout>
</template>
