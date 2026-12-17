import { test, expect } from '@playwright/test';

test.describe('Error & Retry Resilience', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('token', 'e2e-admin-token');
            localStorage.setItem(
                'user',
                JSON.stringify({ id: 'admin-1', name: 'Admin', email: 'admin@boxq.test', role: 'admin', department: 'IT' })
            );
            localStorage.setItem('boxq_locale', 'en');
        });
        await page.route('**/api/notifications**', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });
    });

    test('PurchaseOrderDetail stays on page on API failure and recovers on Retry', async ({ page }) => {
        let attempts = 0;
        await page.route('**/api/purchase-orders/po-err', async (route) => {
            attempts += 1;
            if (attempts === 1) {
                await route.fulfill({
                    status: 500,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'Upstream ERP timeout' }),
                });
                return;
            }
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: 'po-err',
                    po_number: 'PO-2026-9999',
                    version: 1,
                    requisition_id: 'req-99',
                    vendor_name: 'Acme Supply',
                    department: 'IT',
                    currency: 'USD',
                    subtotal: 1200,
                    tax_amount: 0,
                    total_amount: 1200,
                    status: 'Sent',
                    fulfillment_status: 'Pending',
                    items: [{ name: 'Switch', qty: 1, unit_price: 1200 }],
                    amendments: [],
                    created_at: '2026-12-17T00:00:00Z',
                }),
            });
        });

        await page.goto('/purchase-orders/po-err');
        await expect(page).toHaveURL(/\/purchase-orders\/po-err$/);
        await expect(page.getByTestId('async-error')).toContainText('Upstream ERP timeout');

        await page.getByTestId('async-retry').click();
        await expect(page.getByText('PO-2026-9999')).toBeVisible();
    });

    test('BudgetsAdmin renders error alert and recovers when clicking Retry', async ({ page }) => {
        let attempts = 0;
        await page.route('**/api/budgets**', async (route) => {
            attempts += 1;
            if (attempts === 1) {
                await route.fulfill({
                    status: 503,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'Budget service unavailable' }),
                });
                return;
            }
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify([
                    {
                        id: 'b-1',
                        department: 'Engineering',
                        category: 'Hardware',
                        period_type: 'monthly',
                        period_key: '2026-12',
                        currency: 'USD',
                        allocated_amount: 25000,
                        rollover_amount: 0,
                        reallocated_in: 0,
                        reallocated_out: 0,
                        effective_limit: 25000,
                        committed: 3000,
                        spent: 7000,
                        used: 10000,
                        remaining: 15000,
                        utilization_pct: 40,
                        soft_threshold_pct: 80,
                        hard_threshold_pct: 100,
                        enforcement_mode: 'hard_block',
                        status: 'active',
                    },
                ]),
            });
        });

        await page.goto('/admin/budgets');
        await expect(page.getByTestId('async-error')).toContainText('Budget service unavailable');

        await page.getByTestId('async-retry').click();
        await expect(page.getByText('Engineering')).toBeVisible();
        await expect(page.getByText('$25,000')).toBeVisible();
    });
});
