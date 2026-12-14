<script setup lang="ts">
import { ref, reactive, onMounted, computed } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from 'vue-toastification';
import axios from 'axios';
import api, { API_ORIGIN } from '../../services/api';
import { useAuthStore } from '../../stores/auth';
import { useI18n } from '../../i18n';
import MainLayout from '../../layouts/MainLayout.vue';

const router = useRouter();
const toast = useToast();
const authStore = useAuthStore();
const { t } = useI18n();

const currentUser = ref({
    name: '',
    email: '',
    department: '',
    role: '',
    avatar: ''
});

const passwordForm = reactive({
    current_password: '',
    new_password: '',
    new_password_confirmation: ''
});

const isSubmittingPassword = ref(false);
const isUploading = ref(false);
const passSuccess = ref('');
const passError = ref('');
const fileInput = ref<HTMLInputElement | null>(null);

onMounted(() => {
    const userData = localStorage.getItem('user');
    if (userData) {
        currentUser.value = JSON.parse(userData);
    }
});

const avatarSrc = computed(() => {
    if (!currentUser.value.avatar) return '';
    return currentUser.value.avatar.startsWith('http')
        ? currentUser.value.avatar
        : `${API_ORIGIN}${currentUser.value.avatar}`;
});

const passwordsMatch = computed(() =>
    passwordForm.new_password.length >= 8 && passwordForm.new_password === passwordForm.new_password_confirmation
);

const updatePassword = async () => {
    if (!passwordsMatch.value) {
        passError.value = 'New password and confirmation must match (min 8 characters).';
        return;
    }
    isSubmittingPassword.value = true;
    passSuccess.value = '';
    passError.value = '';

    try {
        await api.put('/user/password', passwordForm);
        toast.success('Password updated! Please sign in again with your new password.');
        authStore.clearAuth();
        router.push('/login');
    } catch (error) {
        if (axios.isAxiosError(error) && error.response?.status === 422) {
            passError.value = error.response.data.errors?.current_password?.[0]
                || error.response.data.errors?.new_password?.[0]
                || 'Invalid input provided.';
        } else {
            passError.value = 'A server error occurred. Please try again later.';
        }
    } finally {
        isSubmittingPassword.value = false;
    }
};

const triggerFileUpload = () => {
    fileInput.value?.click();
};

const handleFileUpload = async (event: Event) => {
    const target = event.target as HTMLInputElement;
    if (!target.files || target.files.length === 0) return;

    const file = target.files[0];
    if (!file) return;

    const formData = new FormData();
    formData.append('avatar', file);

    isUploading.value = true;
    try {
        const response = await api.post('/user/avatar', formData, {
            headers: { 'Content-Type': 'multipart/form-data' }
        });
        
        currentUser.value = response.data.user;
        if (authStore.token) {
            authStore.setAuth(response.data.user, authStore.token);
        } else {
            localStorage.setItem('user', JSON.stringify(response.data.user));
        }

        window.dispatchEvent(new Event('user-updated'));
        toast.success('Profile avatar updated.');
    } catch {
        toast.error('Failed to upload image. Must be a JPEG/PNG under 2MB.');
    } finally {
        isUploading.value = false;
        if (fileInput.value) fileInput.value.value = ''; 
    }
};
</script>

<script lang="ts">
export default { name: 'ProfileView' }
</script>

<template>
    <MainLayout>
        <div class="mb-4">
            <h3 class="fw-bold text-dark mb-1">{{ t('header.myProfile', 'My Profile') }}</h3>
            <p class="text-muted mb-0">Manage your personal identity and security credentials.</p>
        </div>

        <div class="row">
            <div class="col-lg-4 col-md-5 mb-4 mb-md-0">
                <div class="card border-0 shadow-sm text-center p-4">
                    <div class="position-relative d-inline-block mx-auto mb-3" @click="triggerFileUpload" style="cursor: pointer;">
                        <input type="file" class="d-none" ref="fileInput" accept="image/*" @change="handleFileUpload">
                        <img v-if="avatarSrc" :src="avatarSrc" alt="User avatar" width="120" height="120" class="rounded-circle object-fit-cover shadow-sm" style="width: 120px; height: 120px; border: 4px solid white;">
                        <div v-else class="bg-secondary bg-opacity-10 rounded-circle d-flex align-items-center justify-content-center shadow-sm" style="width: 120px; height: 120px; border: 4px solid white;">
                            <span class="fs-1 fw-bold text-secondary">
                                {{ currentUser.name ? currentUser.name.split(' ').map(n => n[0]).join('').substring(0, 2).toUpperCase() : '' }}
                            </span>
                        </div>
                        <div class="position-absolute bottom-0 end-0 bg-dark text-white rounded-circle d-flex align-items-center justify-content-center border border-white" style="width: 35px; height: 35px; right: 5px !important; bottom: 5px !important;">
                            <span v-if="isUploading" class="spinner-border spinner-border-sm" role="status"></span>
                            <i v-else class="fa-solid fa-camera small"></i>
                        </div>
                    </div>
                    <h5 class="fw-bold mb-1">{{ currentUser.name }}</h5>
                    <p class="text-muted small mb-3">{{ currentUser.email }}</p>
                    <div class="d-flex justify-content-center gap-2">
                        <span class="badge bg-light text-dark border">{{ currentUser.department }}</span>
                        <span class="badge bg-dark text-capitalize">{{ currentUser.role }}</span>
                    </div>
                </div>
            </div>

            <div class="col-lg-8 col-md-7">
                <div class="card border-0 shadow-sm p-4 mb-4">
                    <h6 class="text-uppercase text-muted small fw-bold mb-4">Change Password</h6>

                    <div v-if="passSuccess" class="alert alert-success py-2 small">
                        <i class="fa-solid fa-circle-check me-2"></i>{{ passSuccess }}
                    </div>
                    <div v-if="passError" class="alert alert-danger py-2 small">
                        <i class="fa-solid fa-circle-exclamation me-2"></i>{{ passError }}
                    </div>

                    <form @submit.prevent="updatePassword">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Current Password</label>
                            <input v-model="passwordForm.current_password" type="password" class="form-control" required>
                        </div>
                        <div class="row mb-4">
                            <div class="col-md-6 mb-3 mb-md-0">
                                <label class="form-label small fw-bold text-secondary">New Password</label>
                                <input v-model="passwordForm.new_password" type="password" class="form-control" minlength="8" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-secondary">Confirm New Password</label>
                                <input v-model="passwordForm.new_password_confirmation" type="password" class="form-control" minlength="8" required>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-dark px-4" :disabled="isSubmittingPassword || !passwordForm.current_password || !passwordsMatch">
                                <span v-if="isSubmittingPassword" class="spinner-border spinner-border-sm me-2" role="status"></span>
                                Update Password
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </MainLayout>
</template>