<script setup lang="ts">
interface Props {
    currentPage: number;
    lastPage: number;
    total?: number;
}

defineProps<Props>();

const emit = defineEmits<{
    (e: 'change', page: number): void;
}>();
</script>

<template>
    <div
        v-if="lastPage > 1"
        class="card-footer bg-white border-top px-4 py-3 d-flex justify-content-between align-items-center"
    >
        <span class="text-muted small">
            Page <strong>{{ currentPage }}</strong> of {{ lastPage }}
            <span v-if="total !== undefined"> ({{ total }} total)</span>
        </span>
        <div class="btn-group shadow-sm">
            <button
                type="button"
                class="btn btn-light border btn-sm"
                :disabled="currentPage <= 1"
                @click="emit('change', currentPage - 1)"
            >
                <i class="fa-solid fa-chevron-left"></i>
            </button>
            <button
                type="button"
                class="btn btn-light border btn-sm"
                :disabled="currentPage >= lastPage"
                @click="emit('change', currentPage + 1)"
            >
                <i class="fa-solid fa-chevron-right"></i>
            </button>
        </div>
    </div>
</template>
