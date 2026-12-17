import { describe, it, expect, beforeEach, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import VendorDashboard from '../views/vendor/VendorDashboard.vue';
import PurchaseOrderDetail from '../views/procurement/PurchaseOrderDetail.vue';
import RequisitionDetail from '../views/procurement/RequisitionDetail.vue';
import { useI18n } from '../i18n';
import api from '../services/api';

const pushMock = vi.fn();

vi.mock('vue-toastification', () => ({
    useToast: () => ({
        success: vi.fn(),
        error: vi.fn(),
        warning: vi.fn(),
        info: vi.fn(),
    }),
}));

vi.mock('vue-router', () => ({
    useRoute: () => ({ params: { id: 'doc-1' }, path: '/purchase-orders/doc-1' }),
    useRouter: () => ({ push: pushMock, back: vi.fn() }),
}));

const layoutStubs = {
    MainLayout: { template: '<div class="main-layout-stub"><slot /></div>' },
    VendorLayout: { template: '<div class="vendor-layout-stub"><slot /></div>' },
    SignaturePad: { template: '<div class="sig-pad-stub"></div>' },
    RequisitionComments: { template: '<div class="comments-stub"></div>' },
    RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
};

describe('Fulfillment and error-resilience flows across key views', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        localStorage.clear();
        useI18n().setLocale('en');
        pushMock.mockReset();
        vi.restoreAllMocks();
    });

    it('VendorDashboard recovers from load errors and submits shipment fulfillment update', async () => {
        const samplePo = {
            id: 'po-1',
            po_number: 'PO-2026-0001',
            version: 1,
            department: 'Engineering',
            currency: 'USD',
            total_amount: 2500,
            status: 'Acknowledged',
            fulfillment_status: 'Acknowledged',
            shipping_carrier: null,
            tracking_number: null,
            created_at: '2026-12-17T00:00:00Z',
        };

        let poCalls = 0;
        vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
            if (url === '/vendor-portal/purchase-orders') {
                poCalls += 1;
                if (poCalls === 1) throw new Error('Portal temporarily unavailable');
                return { data: { data: [samplePo] } } as never;
            }
            if (url === '/vendor-portal/orders') return { data: { data: [], current_page: 1, last_page: 1, total: 0 } } as never;
            if (url === '/vendor-portal/rfqs') return { data: [] } as never;
            return { data: {} } as never;
        });

        const postSpy = vi.spyOn(api, 'post').mockResolvedValue({ data: { message: 'Fulfillment status updated.' } } as never);

        const wrapper = mount(VendorDashboard, { global: { stubs: layoutStubs } });
        await flushPromises();

        expect(wrapper.find('[data-testid="async-error"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Portal temporarily unavailable');

        await wrapper.find('[data-testid="async-retry"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('PO-2026-0001');
        expect(wrapper.text()).toContain('Acknowledged');

        const updateBtn = wrapper.find('[data-testid="open-fulfillment-btn"]');
        expect(updateBtn.exists()).toBe(true);
        await updateBtn.trigger('click');

        await wrapper.find('[data-testid="fulfillment-status-select"]').setValue('Shipped');
        await wrapper.find('[data-testid="fulfillment-carrier-input"]').setValue('JNE Express');
        await wrapper.find('[data-testid="fulfillment-tracking-input"]').setValue('JNE-99887766');
        await wrapper.find('[data-testid="submit-fulfillment-btn"]').trigger('click');
        await flushPromises();

        expect(postSpy).toHaveBeenCalledWith(
            '/vendor-portal/purchase-orders/po-1/fulfillment',
            expect.objectContaining({
                fulfillment_status: 'Shipped',
                shipping_carrier: 'JNE Express',
                tracking_number: 'JNE-99887766',
            })
        );
    });

    it('PurchaseOrderDetail shows retryable error instead of redirecting and renders fulfillment timeline', async () => {
        localStorage.setItem('user', JSON.stringify({ id: 'u-fin', role: 'finance', name: 'Finance User' }));

        const samplePoDetail = {
            id: 'doc-1',
            po_number: 'PO-2026-0042',
            version: 1,
            requisition_id: 'req-42',
            vendor_name: 'PT Nusantara Tech',
            department: 'IT',
            currency: 'USD',
            subtotal: 5000,
            tax_amount: 0,
            total_amount: 5000,
            status: 'Acknowledged',
            fulfillment_status: 'Shipped',
            shipping_carrier: 'DHL Express',
            tracking_number: 'DHL-4242',
            expected_delivery_date: '2026-12-22',
            fulfillment_notes: 'Packed on pallet #4',
            fulfillment_history: [
                {
                    status: 'Shipped',
                    actor: 'Vendor Ops',
                    carrier: 'DHL Express',
                    tracking_number: 'DHL-4242',
                    timestamp: '2026-12-17T08:00:00Z',
                },
            ],
            items: [{ name: 'Server Rack', qty: 2, unit_price: 2500 }],
            amendments: [],
            created_at: '2026-12-16T00:00:00Z',
        };

        const getSpy = vi.spyOn(api, 'get')
            .mockRejectedValueOnce(new Error('PO fetch failed'))
            .mockResolvedValueOnce({ data: samplePoDetail } as never);

        const wrapper = mount(PurchaseOrderDetail, { global: { stubs: layoutStubs } });
        await flushPromises();

        expect(pushMock).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="async-error"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('PO fetch failed');

        await wrapper.find('[data-testid="async-retry"]').trigger('click');
        await flushPromises();

        expect(getSpy).toHaveBeenCalledTimes(2);
        expect(wrapper.text()).toContain('PO-2026-0042');
        expect(wrapper.text()).toContain('DHL Express');
        expect(wrapper.text()).toContain('DHL-4242');
        expect(wrapper.text()).toContain('Packed on pallet #4');
    });

    it('RequisitionDetail displays retryable error and renders synced fulfillment card', async () => {
        localStorage.setItem('user', JSON.stringify({ id: 'u-emp', role: 'employee', name: 'Requester' }));

        const sampleReq = {
            id: 'doc-1',
            user_id: 'u-emp',
            requester: 'Requester',
            department: 'Engineering',
            justification: 'Need servers for prod',
            items: [{ name: 'Server Node', qty: 1, price: 3000 }],
            subtotal: 3000,
            has_tax: false,
            tax_amount: 0,
            total_price: 3000,
            currency: 'USD',
            exchange_rate: 16000,
            cost_centers: [],
            status: 'PO Created',
            po_number: 'PO-2026-0099',
            fulfillment_status: 'Shipped',
            shipping_carrier: 'FedEx',
            tracking_number: 'FDX-778899',
            expected_delivery_date: '2026-12-24',
            fulfillment_history: [
                {
                    status: 'Shipped',
                    actor: 'Vendor Logistics',
                    carrier: 'FedEx',
                    tracking_number: 'FDX-778899',
                    timestamp: '2026-12-17T10:00:00Z',
                },
            ],
            created_at: '2026-12-15T00:00:00Z',
        };

        let reqCalls = 0;
        vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
            if (url === '/requisitions/doc-1') {
                reqCalls += 1;
                if (reqCalls === 1) throw new Error('Requisition timeout');
                return { data: { data: sampleReq } } as never;
            }
            if (url === '/requisitions/doc-1/audit-logs') return { data: [] } as never;
            if (url === '/ai/requisitions/doc-1/summary') return { data: null } as never;
            return { data: {} } as never;
        });

        const wrapper = mount(RequisitionDetail, { global: { stubs: layoutStubs } });
        await flushPromises();

        expect(pushMock).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="async-error"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Requisition timeout');

        await wrapper.find('[data-testid="async-retry"]').trigger('click');
        await flushPromises();

        const card = wrapper.find('[data-testid="req-fulfillment-card"]');
        expect(card.exists()).toBe(true);
        expect(card.text()).toContain('PO-2026-0099');
        expect(card.text()).toContain('FedEx');
        expect(card.text()).toContain('FDX-778899');
    });
});
