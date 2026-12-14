export type UserRole = 'employee' | 'manager' | 'vp' | 'finance' | 'admin' | 'vendor';

export interface NavItem {
    label: string;
    to: string;
    icon: string;
    roles: UserRole[];
    prefixMatch?: boolean;
    section?: 'main' | 'admin';
}

export const NAV_ITEMS: NavItem[] = [
    {
        label: 'Dashboard',
        to: '/',
        icon: 'fa-solid fa-chart-pie',
        roles: ['employee', 'manager', 'vp', 'finance', 'admin'],
        section: 'main',
    },
    {
        label: 'Analytics',
        to: '/analytics',
        icon: 'fa-solid fa-chart-line',
        roles: ['manager', 'vp', 'finance', 'admin'],
        section: 'main',
    },
    {
        label: 'Catalog',
        to: '/catalog',
        icon: 'fa-solid fa-book-open',
        roles: ['employee', 'manager', 'vp', 'finance', 'admin'],
        section: 'main',
    },
    {
        label: 'New Request',
        to: '/create',
        icon: 'fa-solid fa-plus',
        roles: ['employee', 'manager', 'vp', 'finance', 'admin'],
        section: 'main',
    },
    {
        label: 'Vendors',
        to: '/vendors',
        icon: 'fa-solid fa-building',
        roles: ['manager', 'vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'main',
    },
    {
        label: 'RFQ / Sourcing',
        to: '/rfqs',
        icon: 'fa-solid fa-gavel',
        roles: ['manager', 'vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'main',
    },
    {
        label: 'Contracts & Savings',
        to: '/contracts',
        icon: 'fa-solid fa-file-contract',
        roles: ['manager', 'vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'main',
    },
    {
        label: 'Purchase Orders',
        to: '/purchase-orders',
        icon: 'fa-solid fa-file-invoice',
        roles: ['manager', 'vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'main',
    },
    {
        label: 'Receiving',
        to: '/receipts',
        icon: 'fa-solid fa-box',
        roles: ['employee', 'manager', 'vp', 'finance', 'admin'],
        section: 'main',
    },
    {
        label: '3-Way Matching',
        to: '/invoices',
        icon: 'fa-solid fa-scale-balanced',
        roles: ['manager', 'vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'main',
    },
    {
        label: 'Payments Hub',
        to: '/payments',
        icon: 'fa-solid fa-money-bill-transfer',
        roles: ['vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'main',
    },
    {
        label: 'Users',
        to: '/admin/users',
        icon: 'fa-solid fa-users',
        roles: ['admin'],
        prefixMatch: true,
        section: 'admin',
    },
    {
        label: 'Approval Matrix',
        to: '/admin/approval-rules',
        icon: 'fa-solid fa-diagram-project',
        roles: ['admin'],
        prefixMatch: true,
        section: 'admin',
    },
    {
        label: 'Budgets',
        to: '/admin/budgets',
        icon: 'fa-solid fa-wallet',
        roles: ['admin', 'finance'],
        prefixMatch: true,
        section: 'admin',
    },
    {
        label: 'Products',
        to: '/admin/products',
        icon: 'fa-solid fa-tags',
        roles: ['admin'],
        prefixMatch: true,
        section: 'admin',
    },
    {
        label: 'Platform & Security',
        to: '/admin/platform',
        icon: 'fa-solid fa-shield-halved',
        roles: ['employee', 'manager', 'vp', 'finance', 'admin'],
        prefixMatch: true,
        section: 'admin',
    },
];

export function canAccessRoles(role: string | undefined | null, allowedRoles?: string[]): boolean {
    if (!allowedRoles || allowedRoles.length === 0) {
        return true;
    }

    if (!role) {
        return false;
    }

    return allowedRoles.includes(role);
}
