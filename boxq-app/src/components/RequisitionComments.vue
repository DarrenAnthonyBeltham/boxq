<script setup lang="ts">
import { ref, computed, onMounted } from 'vue';
import { useToast } from 'vue-toastification';
import api, { extractApiError } from '../services/api';
import AsyncState from './AsyncState.vue';
import { useI18n } from '../i18n';

interface CommentItem {
    id?: string;
    _id?: string;
    user_name: string;
    user_role?: string;
    body: string;
    created_at: string;
}

interface MentionUser {
    id: string;
    name: string;
    email: string;
    role: string;
}

const props = defineProps<{ requisitionId: string }>();

const toast = useToast();
const { t } = useI18n();
const comments = ref<CommentItem[]>([]);
const users = ref<MentionUser[]>([]);
const body = ref('');
const selectedMentionIds = ref<string[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);
const submitting = ref(false);

const mentionQuery = computed(() => {
    const match = body.value.match(/@([A-Za-z0-9._-]*)$/);
    return match ? (match[1] ?? '').toLowerCase() : null;
});

const mentionSuggestions = computed(() => {
    if (mentionQuery.value === null) return [];
    const q = mentionQuery.value;
    return users.value
        .filter(u => u.name.toLowerCase().includes(q) || u.email.toLowerCase().includes(q))
        .slice(0, 6);
});

const fetchComments = async () => {
    loading.value = true;
    loadError.value = null;
    try {
        const res = await api.get(`/requisitions/${props.requisitionId}/comments`);
        comments.value = Array.isArray(res.data) ? res.data : (res.data?.data || []);
    } catch (error) {
        loadError.value = extractApiError(error, t('comments.loadError'));
    } finally {
        loading.value = false;
    }
};

const fetchUsers = async () => {
    try {
        const res = await api.get('/users/mentionable');
        users.value = Array.isArray(res.data) ? res.data : (res.data?.data || []);
    } catch {
        // Non-fatal
    }
};

const insertMention = (u: MentionUser) => {
    body.value = body.value.replace(/@([A-Za-z0-9._-]*)$/, `@${u.name.replace(/\s+/g, '.')} `);
    if (!selectedMentionIds.value.includes(u.id)) {
        selectedMentionIds.value.push(u.id);
    }
};

const postComment = async () => {
    if (!body.value.trim()) return;
    submitting.value = true;
    try {
        const res = await api.post(`/requisitions/${props.requisitionId}/comments`, {
            body: body.value.trim(),
            mention_ids: selectedMentionIds.value,
        });
        comments.value.push(res.data);
        body.value = '';
        selectedMentionIds.value = [];
    } catch (error) {
        toast.error(extractApiError(error, 'Failed to post comment.'));
    } finally {
        submitting.value = false;
    }
};

onMounted(() => {
    fetchComments();
    fetchUsers();
});
</script>

<template>
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold text-dark mb-3">
                <i class="fa-regular fa-comments me-2"></i>{{ t('comments.title') }} ({{ comments.length }})
            </h6>

            <AsyncState :loading="loading" :error="loadError" compact @retry="fetchComments">
                <div v-if="comments.length === 0" class="text-muted small mb-3">
                    {{ t('comments.empty') }}
                </div>
                <div v-else class="d-flex flex-column gap-3 mb-3">
                    <div v-for="c in comments" :key="c.id || c._id" class="bg-light p-3 rounded border">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="fw-bold small text-dark">
                                {{ c.user_name }}
                                <span v-if="c.user_role" class="badge bg-white text-secondary border ms-1 text-uppercase" style="font-size: 0.65rem;">{{ c.user_role }}</span>
                            </span>
                            <span class="text-muted" style="font-size: 0.72rem;">{{ new Date(c.created_at).toLocaleString() }}</span>
                        </div>
                        <p class="mb-0 small text-dark" style="white-space: pre-wrap;">{{ c.body }}</p>
                    </div>
                </div>
            </AsyncState>

            <div class="position-relative">
                <textarea
                    v-model="body"
                    class="form-control form-control-sm mb-2"
                    rows="2"
                    :placeholder="t('comments.placeholder')"
                ></textarea>

                <div
                    v-if="mentionSuggestions.length > 0"
                    class="list-group shadow position-absolute w-100 boxq-scroll"
                    style="bottom: 100%; z-index: 20; max-height: 220px; overflow-y: auto;"
                >
                    <button
                        v-for="u in mentionSuggestions"
                        :key="u.id"
                        type="button"
                        class="list-group-item list-group-item-action py-1 px-3 small d-flex justify-content-between align-items-center gap-2"
                        @click="insertMention(u)"
                    >
                        <span class="fw-bold text-truncate">{{ u.name }}</span>
                        <span class="text-muted text-truncate" style="max-width: 60%;">{{ u.role }} · {{ u.email }}</span>
                    </button>
                </div>

                <div class="d-flex justify-content-end">
                    <button
                        type="button"
                        class="btn btn-dark btn-sm fw-bold px-3"
                        :disabled="submitting || !body.trim()"
                        @click="postComment"
                    >
                        <span v-if="submitting" class="spinner-border spinner-border-sm me-1"></span>
                        {{ t('comments.postBtn') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
