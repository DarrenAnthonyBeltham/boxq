import { describe, it, expect, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import AsyncState from '../components/AsyncState.vue';
import { useI18n } from '../i18n';

describe('AsyncState component', () => {
    beforeEach(() => {
        localStorage.clear();
        useI18n().setLocale('en');
    });

    it('renders accessible loading state in EN and ID', () => {
        const wrapper = mount(AsyncState, {
            props: { loading: true, error: null },
        });
        expect(wrapper.find('[data-testid="async-loading"]').exists()).toBe(true);
        expect(wrapper.find('[role="status"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Loading data...');

        useI18n().setLocale('id');
        const idWrapper = mount(AsyncState, {
            props: { loading: true, error: null },
        });
        expect(idWrapper.text()).toContain('Memuat data...');
    });

    it('renders error alert and emits retry on click', async () => {
        const wrapper = mount(AsyncState, {
            props: { loading: false, error: 'Database unreachable' },
        });
        expect(wrapper.find('[data-testid="async-error"]').exists()).toBe(true);
        expect(wrapper.find('[role="alert"]').text()).toContain('Database unreachable');

        await wrapper.find('[data-testid="async-retry"]').trigger('click');
        expect(wrapper.emitted('retry')).toHaveLength(1);
    });

    it('renders empty state when empty is true', () => {
        const wrapper = mount(AsyncState, {
            props: { loading: false, error: null, empty: true, emptyMessage: 'No purchase orders yet.' },
        });
        expect(wrapper.find('[data-testid="async-empty"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('No purchase orders yet.');
    });

    it('renders default slot content when ready', () => {
        const wrapper = mount(AsyncState, {
            props: { loading: false, error: null, empty: false },
            slots: { default: '<div class="ready-content">Loaded table</div>' },
        });
        expect(wrapper.find('.ready-content').text()).toBe('Loaded table');
    });
});
