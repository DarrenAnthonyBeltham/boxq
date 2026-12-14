import { reactive } from 'vue';

interface DialogState {
    open: boolean;
    mode: 'confirm' | 'prompt';
    title: string;
    message: string;
    confirmLabel: string;
    cancelLabel: string;
    danger: boolean;
    placeholder: string;
    inputValue: string;
    required: boolean;
    resolve: ((val: boolean | string | null) => void) | null;
}

export const dialogState = reactive<DialogState>({
    open: false,
    mode: 'confirm',
    title: '',
    message: '',
    confirmLabel: 'Confirm',
    cancelLabel: 'Cancel',
    danger: false,
    placeholder: '',
    inputValue: '',
    required: false,
    resolve: null,
});

export function confirmDialog(options: {
    title?: string;
    message: string;
    confirmLabel?: string;
    confirmText?: string;
    cancelLabel?: string;
    danger?: boolean;
}): Promise<boolean> {
    return new Promise((resolve) => {
        dialogState.open = true;
        dialogState.mode = 'confirm';
        dialogState.title = options.title || 'Confirm Action';
        dialogState.message = options.message;
        dialogState.confirmLabel = options.confirmLabel || options.confirmText || 'Confirm';
        dialogState.cancelLabel = options.cancelLabel || 'Cancel';
        dialogState.danger = Boolean(options.danger);
        dialogState.placeholder = '';
        dialogState.inputValue = '';
        dialogState.required = false;
        dialogState.resolve = (val) => resolve(Boolean(val));
    });
}

export function promptDialog(options: {
    title?: string;
    message: string;
    placeholder?: string;
    initialValue?: string;
    confirmLabel?: string;
    confirmText?: string;
    cancelLabel?: string;
    required?: boolean;
}): Promise<string | null> {
    return new Promise((resolve) => {
        dialogState.open = true;
        dialogState.mode = 'prompt';
        dialogState.title = options.title || 'Enter Value';
        dialogState.message = options.message;
        dialogState.confirmLabel = options.confirmLabel || options.confirmText || 'Save';
        dialogState.cancelLabel = options.cancelLabel || 'Cancel';
        dialogState.danger = false;
        dialogState.placeholder = options.placeholder || '';
        dialogState.inputValue = options.initialValue || '';
        dialogState.required = Boolean(options.required);
        dialogState.resolve = (val) => resolve(typeof val === 'string' ? val : null);
    });
}

export function closeDialog(confirmed: boolean): void {
    const resolver = dialogState.resolve;
    const mode = dialogState.mode;
    const value = dialogState.inputValue;
    dialogState.open = false;
    dialogState.resolve = null;
    if (!resolver) return;
    if (mode === 'confirm') {
        resolver(confirmed);
    } else {
        resolver(confirmed ? value : null);
    }
}
