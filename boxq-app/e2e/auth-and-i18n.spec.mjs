import { test, expect } from '@playwright/test';

const financeUser = {
    id: 'user-fin-1',
    name: 'Finance Director',
    email: 'finance@boxq.test',
    role: 'finance',
    department: 'Finance',
};

test.describe('Authentication, i18n Switching, and 404 Handling', () => {
    test('signs in, switches EN ↔ ID with persistence, and renders localized 404', async ({ page }) => {
        await page.route('**/api/login', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ token: 'e2e-token', user: financeUser }),
            });
        });

        await page.route('**/api/requisitions**', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
            });
        });

        await page.route('**/api/notifications**', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });

        await page.route('**/api/saved-filters**', async (route) => {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
        });

        await page.goto('/login');
        await expect(page.getByText('Welcome Back')).toBeVisible();

        await page.locator('input[type="email"]').fill('finance@boxq.test');
        await page.locator('input[type="password"]').fill('password123');
        await page.locator('button[type="submit"]').click();

        await expect(page).toHaveURL(/\/$/);
        await expect(page.getByText('Procurement Dashboard')).toBeVisible();

        // Switch locale to Bahasa Indonesia via locale toggle button if present, or localStorage
        const idToggle = page.getByRole('button', { name: /^ID$/i });
        if (await idToggle.isVisible()) {
            await idToggle.click();
        } else {
            await page.evaluate(() => localStorage.setItem('boxq_locale', 'id'));
            await page.reload();
        }

        await expect(page.getByText('Dasbor Pengadaan')).toBeVisible();
        await page.reload();
        await expect(page.getByText('Dasbor Pengadaan')).toBeVisible();

        // Localized 404 route
        await page.goto('/non-existent-module');
        await expect(page.getByText('Halaman Tidak Ditemukan')).toBeVisible();
    });
});
