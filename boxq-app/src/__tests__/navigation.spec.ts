import { describe, it, expect } from 'vitest';
import { NAV_ITEMS, canAccessRoles } from '../config/navigation';

describe('Role-aware navigation config', () => {
    it('restricts admin, vendors, and purchase orders from employee role', () => {
        const employeeLinks = NAV_ITEMS.filter(item => canAccessRoles('employee', item.roles)).map(i => i.to);

        expect(employeeLinks).toContain('/');
        expect(employeeLinks).toContain('/catalog');
        expect(employeeLinks).toContain('/create');
        expect(employeeLinks).toContain('/receipts');
        expect(employeeLinks).toContain('/admin/platform');

        expect(employeeLinks).not.toContain('/analytics');
        expect(employeeLinks).not.toContain('/vendors');
        expect(employeeLinks).not.toContain('/rfqs');
        expect(employeeLinks).not.toContain('/contracts');
        expect(employeeLinks).not.toContain('/purchase-orders');
        expect(employeeLinks).not.toContain('/invoices');
        expect(employeeLinks).not.toContain('/payments');
        expect(employeeLinks).not.toContain('/admin/users');
        expect(employeeLinks).not.toContain('/admin/budgets');
        expect(employeeLinks).not.toContain('/admin/approval-rules');
    });

    it('grants vp access to analytics, vendors, purchase orders, 3-way matching, and payments without admin links', () => {
        const vpLinks = NAV_ITEMS.filter(item => canAccessRoles('vp', item.roles)).map(i => i.to);

        expect(vpLinks).toContain('/analytics');
        expect(vpLinks).toContain('/vendors');
        expect(vpLinks).toContain('/purchase-orders');
        expect(vpLinks).toContain('/invoices');
        expect(vpLinks).toContain('/payments');
        expect(vpLinks).not.toContain('/admin/users');
        expect(vpLinks).not.toContain('/admin/approval-rules');
    });

    it('grants finance access to budgets and admin access to approval matrix', () => {
        const financeLinks = NAV_ITEMS.filter(item => canAccessRoles('finance', item.roles)).map(i => i.to);
        const adminLinks = NAV_ITEMS.filter(item => canAccessRoles('admin', item.roles)).map(i => i.to);

        expect(financeLinks).toContain('/admin/budgets');
        expect(financeLinks).not.toContain('/admin/approval-rules');
        expect(adminLinks).toContain('/admin/approval-rules');
        expect(adminLinks).toContain('/admin/users');
        expect(adminLinks).toContain('/admin/budgets');
    });

    it('denies access when role is missing for role-protected routes', () => {
        expect(canAccessRoles('', ['admin'])).toBe(false);
        expect(canAccessRoles(null, ['admin'])).toBe(false);
        expect(canAccessRoles('employee', undefined)).toBe(true);
    });
});
