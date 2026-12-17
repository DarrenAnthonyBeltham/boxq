<script setup lang="ts">
import { ref, computed } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../services/api';
import { useI18n } from '../i18n';

const props = defineProps<{
    resource: 'vendors' | 'products';
    show: boolean;
}>();

const emit = defineEmits<{
    (e: 'close'): void;
    (e: 'imported'): void;
}>();

const toast = useToast();
const { t } = useI18n();
const csvText = ref('');
const loading = ref(false);
const preview = ref<{ valid_count: number; error_count: number; errors: { row: number; message: string }[] } | null>(null);

const sampleHeader = computed(() =>
    props.resource === 'vendors'
        ? 'name,email,tax_id,payment_terms,address\nAcme Supply,billing@acme.com,01.234.567.8-901.000,Net 30,Jakarta'
        : 'name,sku,category,price,description\nUSB-C Hub,HUB-001,Hardware,45.00,7-in-1 Aluminum Hub'
);

const endpoint = computed(() => (props.resource === 'vendors' ? '/vendors/import' : '/products/import'));

const onFileSelect = (e: Event) => {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => {
        csvText.value = String(reader.result || '');
        preview.value = null;
    };
    reader.readAsText(file);
};

const runDryRun = async () => {
    if (!csvText.value.trim()) return;
    loading.value = true;
    try {
        const res = await api.post(endpoint.value, { csv: csvText.value, dry_run: true });
        preview.value = res.data;
    } catch (error) {
        toast.error(extractApiError(error, 'CSV preview failed.'));
    } finally {
        loading.value = false;
    }
};

const commitImport = async () => {
    if (!csvText.value.trim()) return;
    loading.value = true;
    try {
        const res = await api.post(endpoint.value, { csv: csvText.value, dry_run: false });
        toast.success(`Imported ${res.data.imported} ${props.resource} record(s).`);
        csvText.value = '';
        preview.value = null;
        emit('imported');
        emit('close');
    } catch (error) {
        toast.error(extractApiError(error, 'CSV import failed.'));
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <div v-if="show" class="modal-backdrop fade show" style="opacity: 0.5;"></div>
    <div v-if="show" class="modal d-block" tabindex="-1" @click.self="emit('close')">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold">{{ t('csv.importTitle', { resource }) }}</h5>
                    <button type="button" class="btn-close btn-close-white" :aria-label="t('common.close')" @click="emit('close')"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary">{{ t('csv.uploadFile') }}</label>
                        <input type="file" accept=".csv,.txt" class="form-control form-control-sm" @change="onFileSelect">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary">{{ t('csv.pasteContent') }}</label>
                        <textarea v-model="csvText" class="form-control font-monospace small" rows="6" :placeholder="sampleHeader"></textarea>
                    </div>

                    <div v-if="preview" class="alert py-2 small" :class="preview.error_count > 0 ? 'alert-warning' : 'alert-success'">
                        <strong>{{ t('csv.validationPreview') }}</strong>
                        {{ t('csv.previewSummary', { valid: preview.valid_count, errors: preview.error_count }) }}
                        <ul v-if="preview.errors.length" class="mb-0 mt-1">
                            <li v-for="(err, idx) in preview.errors.slice(0, 5)" :key="idx">Row {{ err.row }}: {{ err.message }}</li>
                        </ul>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" @click="emit('close')">{{ t('common.cancel') }}</button>
                    <button type="button" class="btn btn-outline-dark fw-bold" :disabled="loading || !csvText.trim()" @click="runDryRun">
                        {{ t('csv.validateBtn') }}
                    </button>
                    <button type="button" class="btn btn-dark fw-bold" :disabled="loading || !csvText.trim()" @click="commitImport">
                        {{ t('csv.importBtn') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
