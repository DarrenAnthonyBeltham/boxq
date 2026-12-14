import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

declare global {
    interface Window {
        Pusher?: typeof Pusher;
    }
}

let echoInstance: Echo<'pusher'> | null = null;

export function getEcho(token: string | null): Echo<'pusher'> | null {
    const key = import.meta.env.VITE_PUSHER_APP_KEY as string | undefined;
    const cluster = (import.meta.env.VITE_PUSHER_APP_CLUSTER as string | undefined) || 'ap1';

    if (!key || !token) {
        return null;
    }

    if (echoInstance) {
        return echoInstance;
    }

    window.Pusher = Pusher;
    const apiBase = ((import.meta.env.VITE_API_BASE_URL as string | undefined) || 'http://127.0.0.1:8000/api').replace(/\/api\/?$/, '');

    echoInstance = new Echo({
        broadcaster: 'pusher',
        key,
        cluster,
        forceTLS: import.meta.env.VITE_PUSHER_SCHEME !== 'http',
        authEndpoint: `${apiBase}/broadcasting/auth`,
        auth: {
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
            },
        },
    });

    return echoInstance;
}

export function disconnectEcho(): void {
    if (echoInstance) {
        echoInstance.disconnect();
        echoInstance = null;
    }
}
