import { describe, it, expect, beforeEach, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import PaginationBar from '../components/PaginationBar.vue';
import ConfirmDialog from '../components/ConfirmDialog.vue';
import RequisitionComments from '../components/RequisitionComments.vue';
import NotFoundView from '../views/NotFoundView.vue';
import { confirmDialog } from '../composables/useDialog';
import { useI18n } from '../i18n';
import api from '../services/api';

vi.mock('vue-toastification', () => ({
    useToast: () => ({
        success: vi.fn(),
        error: vi.fn(),
        warning: vi.fn(),
        info: vi.fn(),
    }),
}));

vi.mock('vue-router', () => ({
    useRouter: () => ({ back: vi.fn(), push: vi.fn() }),
}));

describe('Shared UI components i18n and error resilience', () => {
    beforeEach(() => {
        localStorage.clear();
        useI18n().setLocale('en');
        vi.restoreAllMocks();
    });

    it('PaginationBar translates summary and emits page changes', async () => {
        const wrapper = mount(PaginationBar, {
            props: { currentPage: 2, lastPage: 4, total: 38 },
        });
        expect(wrapper.text()).toContain('Page 2 of 4');
        expect(wrapper.text()).toContain('(38 total)');

        const buttons = wrapper.findAll('button');
        await buttons[0]!.trigger('click');
        await buttons[1]!.trigger('click');
        expect(wrapper.emitted('change')).toEqual([[1], [3]]);

        useI18n().setLocale('id');
        await wrapper.vm.$nextTick();
        expect(wrapper.text()).toContain('Halaman 2 dari 4');
    });

    it('ConfirmDialog renders localized Cancel/Confirm buttons and resolves promise', async () => {
        useI18n().setLocale('id');
        const wrapper = mount(ConfirmDialog);
        const decision = confirmDialog({
            title: 'Konfirmasi',
            message: 'Lanjutkan proses?',
        });
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain('Batal');
        expect(wrapper.text()).toContain('Konfirmasi');

        await wrapper.find('form').trigger('submit');
        expect(await decision).toBe(true);
    });

    it('RequisitionComments shows inline error with retry and posts comments', async () => {
        const getSpy = vi.spyOn(api, 'get')
            .mockRejectedValueOnce(new Error('Comments API offline'))
            .mockResolvedValueOnce({ data: [] })
            .mockResolvedValueOnce({
                data: [
                    { id: 'c1', user_name: 'Alice', user_role: 'finance', body: 'Looks good', created_at: '2026-12-17T00:00:00Z' },
                ],
            });
        const postSpy = vi.spyOn(api, 'post').mockResolvedValueOnce({
            data: { id: 'c2', user_name: 'Bob', user_role: 'admin', body: 'Approved!', created_at: '2026-12-17T01:00:00Z' },
        });

        const wrapper = mount(RequisitionComments, {
            props: { requisitionId: 'req-123' },
        });
        await flushPromises();

        expect(wrapper.find('[data-testid="async-error"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Comments API offline');

        await wrapper.find('[data-testid="async-retry"]').trigger('click');
        await flushPromises();

        expect(getSpy).toHaveBeenCalledTimes(3);
        expect(wrapper.text()).toContain('Looks good');

        await wrapper.find('textarea').setValue('Approved!');
        await wrapper.find('button.btn-dark').trigger('click');
        await flushPromises();

        expect(postSpy).toHaveBeenCalledWith('/requisitions/req-123/comments', {
            body: 'Approved!',
            mention_ids: [],
        });
        expect(wrapper.text()).toContain('Approved!');
    });

    it('NotFoundView renders localized EN and ID copy', async () => {
        const wrapper = mount(NotFoundView, {
            global: {
                stubs: { RouterLink: { template: '<a><slot /></a>' } },
            },
        });
        expect(wrapper.text()).toContain('Page Not Found');

        useI18n().setLocale('id');
        await wrapper.vm.$nextTick();
        expect(wrapper.text()).toContain('Halaman Tidak Ditemukan');
    });
});
