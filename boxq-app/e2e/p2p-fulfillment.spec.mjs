import { test, expect } from '@playwright/test';

test.describe('End-to-End P2P Fulfillment Tracking', () => {
    test('vendor updates shipment tracking and buyer views synced fulfillment on PO and Requisition', async ({ page }) => {
        const vendorUser = {
            id: 'user-ven-1',
            name: 'PT Nusantara Tech',
            email: 'vendor@nusantara.test',
            role: 'vendor',
            department: 'External Vendor',
        };

        let poRecord = {
            id: 'po-100',
            po_number: 'PO-2026-0100',
            version: 1,
            requisition_id: 'req-100',
            vendor_name: 'PT Nusantara Tech',
            department: 'Engineering',
            currency: 'USD',
            subtotal: 4000,
            tax_amount: 0,
            total_amount: 4000,
            status: 'Acknowledged',
            fulfillment_status: 'Acknowledged',
            shipping_carrier: null,
            tracking_number: null,
            expected_delivery_date: null,
            fulfillment_notes: null,
            fulfillment_history: [
                {
                    status: 'Acknowledged',
                    actor: 'PT Nusantara Tech (Vendor)',
                    notes: 'PO electronically signed and acknowledged.',
                    timestamp: '2026-12-17T08:00:00Z',
                },
            ],
            items: [{ name: 'Edge Server', qty: 2, unit_price: 2000 }],
            amendments: [],
            created_at: '2026-12-16T00:00:00Z',
        };

        await page.addInitScript((user) => {
            localStorage.setItem('token', 'e2e-vendor-token');
            localStorage.setItem('user', JSON.stringify(user));
            localStorage.setItem('boxq_locale', 'en');
        }, vendorUser);

        await page.route('**/api/vendor-portal/purchase-orders', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: [poRecord] }),
            });
        });

        await page.route('**/api/vendor-portal/orders**', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: [], current_page: 1, last_page: 1, total: 0 }),
            });
        });

        await page.route('**/api/vendor-portal/rfqs**', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });

        await page.route('**/api/vendor-portal/purchase-orders/po-100/fulfillment', async (route) => {
            const body = route.request().postDataJSON();
            poRecord = {
                ...poRecord,
                fulfillment_status: body.fulfillment_status,
                shipping_carrier: body.shipping_carrier,
                tracking_number: body.tracking_number,
                expected_delivery_date: body.expected_delivery_date || null,
                fulfillment_notes: body.fulfillment_notes || null,
                fulfillment_history: [
                    ...poRecord.fulfillment_history,
                    {
                        status: body.fulfillment_status,
                        actor: 'PT Nusantara Tech (Vendor)',
                        carrier: body.shipping_carrier,
                        tracking_number: body.tracking_number,
                        timestamp: '2026-12-17T10:00:00Z',
                    },
                ],
            };
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ message: 'Fulfillment status updated.', purchase_order: poRecord }),
            });
        });

        await page.goto('/vendor/dashboard');
        await expect(page.getByText('PO-2026-0100')).toBeVisible();

        await page.getByTestId('open-fulfillment-btn').click();
        await page.getByTestId('fulfillment-status-select').selectOption('Shipped');

        // Button stays disabled until carrier and tracking are filled
        await expect(page.getByTestId('submit-fulfillment-btn')).toBeDisabled();

        await page.getByTestId('fulfillment-carrier-input').fill('JNE Express');
        await page.getByTestId('fulfillment-tracking-input').fill('JNE-E2E-7788');
        await expect(page.getByTestId('submit-fulfillment-btn')).toBeEnabled();
        await page.getByTestId('submit-fulfillment-btn').click();

        await expect(page.getByTestId('po-fulfillment-badge')).toContainText('Shipped');
        await expect(page.getByText('JNE Express: JNE-E2E-7788')).toBeVisible();

        // Switch to Finance user and inspect PO Detail + synced Requisition Detail
        await page.evaluate(() => {
            localStorage.setItem(
                'user',
                JSON.stringify({ id: 'user-fin-1', name: 'Finance User', email: 'finance@boxq.test', role: 'finance', department: 'Finance' })
            );
        });

        await page.route('**/api/notifications**', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });

        await page.route('**/api/purchase-orders/po-100', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(poRecord),
            });
        });

        await page.goto('/purchase-orders/po-100');
        await expect(page.getByText('PO-2026-0100')).toBeVisible();
        await expect(page.getByText('JNE-E2E-7788')).toBeVisible();

        await page.route('**/api/requisitions/req-100', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    data: {
                        id: 'req-100',
                        user_id: 'user-emp-1',
                        requester: 'Engineering Lead',
                        department: 'Engineering',
                        justification: 'Production servers',
                        items: [{ name: 'Edge Server', qty: 2, price: 2000 }],
                        subtotal: 4000,
                        has_tax: false,
                        tax_amount: 0,
                        total_price: 4000,
                        currency: 'USD',
                        exchange_rate: 16000,
                        cost_centers: [],
                        status: 'PO Created',
                        po_number: poRecord.po_number,
                        fulfillment_status: poRecord.fulfillment_status,
                        shipping_carrier: poRecord.shipping_carrier,
                        tracking_number: poRecord.tracking_number,
                        fulfillment_history: poRecord.fulfillment_history,
                        created_at: '2026-12-15T00:00:00Z',
                    },
                }),
            });
        });
        await page.route('**/api/requisitions/req-100/audit-logs', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });
        await page.route('**/api/requisitions/req-100/comments', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });
        await page.route('**/api/users/mentionable', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });
        await page.route('**/api/ai/requisitions/req-100/summary', async (route) => {
            await route.fulfill({ status: 404, contentType: 'application/json', body: JSON.stringify({}) });
        });
        await page.route('**/api/vendors**', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });

        await page.goto('/requisition/req-100');
        const fulfillmentCard = page.getByTestId('req-fulfillment-card');
        await expect(fulfillmentCard).toBeVisible();
        await expect(fulfillmentCard).toContainText('PO-2026-0100');
        await expect(fulfillmentCard).toContainText('JNE Express');
        await expect(fulfillmentCard).toContainText('JNE-E2E-7788');
    });
});
