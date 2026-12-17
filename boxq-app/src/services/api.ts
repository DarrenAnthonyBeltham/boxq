import axios from 'axios';
import { useToast } from 'vue-toastification';

export const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL as string | undefined) || 'http://127.0.0.1:8000/api';
export const API_ORIGIN = API_BASE_URL.replace(/\/api\/?$/, '');

export function extractApiError(error: unknown, fallback: string): string {
    if (axios.isAxiosError(error) && error.response) {
        const data = error.response.data;
        if (data?.errors && typeof data.errors === 'object') {
            const first = Object.values(data.errors).flat()[0];
            if (typeof first === 'string' && first.trim()) {
                return first;
            }
        }
        if (typeof data?.message === 'string' && data.message.trim()) {
            return data.message;
        }
        if (typeof data?.error === 'string' && data.error.trim()) {
            return data.error;
        }
    }
    if (error instanceof Error && error.message && !axios.isAxiosError(error)) {
        return error.message;
    }
    return fallback;
}

const api = axios.create({
    baseURL: API_BASE_URL,
    headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json'
    }
});

let isHandlingUnauthorized = false;

api.interceptors.request.use(
    (config) => {
        const token = localStorage.getItem('token');
        if (token) {
            config.headers.Authorization = `Bearer ${token}`;
        }
        return config;
    },
    (error) => {
        return Promise.reject(error);
    }
);

api.interceptors.response.use(
    (response) => {
        return response;
    },
    (error) => {
        const toast = useToast();
        
        if (error.response) {
            if (error.response.status === 401) {
                localStorage.removeItem('token');
                localStorage.removeItem('user');
                window.dispatchEvent(new Event('auth-unauthorized'));

                if (window.location.pathname !== '/login' && !isHandlingUnauthorized) {
                    isHandlingUnauthorized = true;
                    toast.error('Your session has expired. Please log in again.');
                    setTimeout(() => {
                        isHandlingUnauthorized = false;
                        window.location.href = '/login';
                    }, 800);
                }
            } else if (error.response.status === 429) {
                toast.warning('You are making too many requests. Please slow down.');
            }
        }

        return Promise.reject(error);
    }
);

export default api;