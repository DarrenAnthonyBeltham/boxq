export const FULFILLMENT_STATUSES = [
    'Pending',
    'Acknowledged',
    'Preparing',
    'Shipped',
    'Partially Delivered',
    'Delivered',
] as const;

export type FulfillmentStatus = (typeof FULFILLMENT_STATUSES)[number];

export function formatShortId(id: string | number | null | undefined, prefix = ''): string {
    if (!id) return `${prefix}------`;
    return `${prefix}${String(id).slice(-6).toUpperCase()}`;
}

export function formatMoney(amount: number | string | null | undefined, currency = 'USD'): string {
    const num = Number(amount || 0);
    const curr = String(currency || 'USD').toUpperCase();
    if (curr === 'IDR') {
        return `Rp${num.toLocaleString('id-ID', { maximumFractionDigits: 0 })}`;
    }
    return `$${num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function getRequisitionStatusBadge(status: string): string {
    const map: Record<string, string> = {
        Draft: 'bg-secondary text-white',
        Pending: 'bg-warning text-dark',
        Approved: 'bg-success text-white',
        'PO Created': 'bg-info text-dark',
        Received: 'bg-primary text-white',
        'Processing Payment': 'bg-warning text-dark',
        'Partially Paid': 'bg-info text-dark',
        'Payment Failed': 'bg-danger text-white',
        Paid: 'bg-success text-white',
        Reconciled: 'bg-dark text-white',
        Rejected: 'bg-danger text-white',
        Cancelled: 'bg-secondary text-white',
    };
    return map[status] || 'bg-secondary text-white';
}

export function getPoStatusBadge(status: string): string {
    const map: Record<string, string> = {
        Generated: 'bg-secondary text-white',
        Sent: 'bg-info text-dark',
        Acknowledged: 'bg-primary text-white',
        'Partially Received': 'bg-warning text-dark',
        Received: 'bg-success text-white',
        Closed: 'bg-dark text-white',
        Cancelled: 'bg-danger text-white',
    };
    return map[status] || 'bg-secondary text-white';
}

export function getFulfillmentStatusBadge(status?: string | null): string {
    const map: Record<string, string> = {
        Pending: 'bg-secondary bg-opacity-10 text-secondary border',
        Acknowledged: 'bg-primary bg-opacity-10 text-primary border border-primary',
        Preparing: 'bg-warning bg-opacity-25 text-dark border border-warning',
        Shipped: 'bg-info bg-opacity-25 text-dark border border-info',
        'Partially Delivered': 'bg-warning text-dark',
        Delivered: 'bg-success text-white',
    };
    return map[status || 'Pending'] || 'bg-secondary bg-opacity-10 text-secondary border';
}

export function getFulfillmentStatusIcon(status?: string | null): string {
    const map: Record<string, string> = {
        Pending: 'fa-clock',
        Acknowledged: 'fa-file-signature',
        Preparing: 'fa-box-open',
        Shipped: 'fa-truck-fast',
        'Partially Delivered': 'fa-boxes-packing',
        Delivered: 'fa-circle-check',
    };
    return map[status || 'Pending'] || 'fa-clock';
}

export function getMatchStatusBadge(status: string): string {
    const map: Record<string, string> = {
        matched: 'bg-success text-white',
        matched_with_tolerance: 'bg-info text-dark',
        override_approved: 'bg-primary text-white',
        exception: 'bg-danger text-white',
        unmatched: 'bg-secondary text-white',
    };
    return map[status] || 'bg-secondary text-white';
}

export function getBatchStatusBadge(status: string): string {
    const map: Record<string, string> = {
        draft: 'bg-secondary text-white',
        approved: 'bg-primary text-white',
        processing: 'bg-warning text-dark',
        completed: 'bg-success text-white',
        partially_failed: 'bg-danger text-white',
    };
    return map[status] || 'bg-secondary text-white';
}

export function downloadBlob(blob: Blob, filename: string): void {
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', filename);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => window.URL.revokeObjectURL(url), 5000);
}

export function openBlobInNewTab(blob: Blob): void {
    const url = window.URL.createObjectURL(blob);
    window.open(url, '_blank', 'noopener');
    setTimeout(() => window.URL.revokeObjectURL(url), 60000);
}
