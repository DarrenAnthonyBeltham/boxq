import { describe, it, expect } from 'vitest';
import { AxiosError, AxiosHeaders } from 'axios';
import {
    FULFILLMENT_STATUSES,
    formatMoney,
    formatShortId,
    getBatchStatusBadge,
    getFulfillmentStatusBadge,
    getFulfillmentStatusIcon,
    getMatchStatusBadge,
    getPoStatusBadge,
    getRequisitionStatusBadge,
} from '../utils/formatting';
import { extractApiError } from '../services/api';
import { closeDialog, confirmDialog, dialogState, promptDialog } from '../composables/useDialog';

describe('formatting utilities', () => {
    it('formats short IDs consistently without double prefixing', () => {
        expect(formatShortId('674f1234567890abcdef')).toBe('ABCDEF');
        expect(formatShortId('674f1234567890abcdef', '#')).toBe('#ABCDEF');
        expect(formatShortId('674f1234567890abcdef', 'PO-')).toBe('PO-ABCDEF');
        expect(formatShortId(null)).toBe('------');
    });

    it('formats USD and IDR amounts with currency symbols', () => {
        expect(formatMoney(1250.5, 'USD')).toBe('$1,250.50');
        expect(formatMoney(15500000, 'IDR')).toMatch(/^Rp15[.,]500[.,]000$/);
    });

    it('maps requisition, PO, 3-way match, batch, and fulfillment statuses to canonical badges and icons', () => {
        expect(getRequisitionStatusBadge('Draft')).toContain('bg-secondary');
        expect(getRequisitionStatusBadge('Approved')).toContain('bg-success');
        expect(getRequisitionStatusBadge('Rejected')).toContain('bg-danger');
        expect(getPoStatusBadge('Sent')).toContain('bg-info');
        expect(getPoStatusBadge('Cancelled')).toContain('bg-danger');
        expect(getMatchStatusBadge('exception')).toContain('bg-danger');
        expect(getMatchStatusBadge('matched')).toContain('bg-success');
        expect(getBatchStatusBadge('partially_failed')).toContain('bg-danger');

        expect(FULFILLMENT_STATUSES).toEqual([
            'Pending',
            'Acknowledged',
            'Preparing',
            'Shipped',
            'Partially Delivered',
            'Delivered',
        ]);
        expect(getFulfillmentStatusBadge('Pending')).toContain('bg-secondary');
        expect(getFulfillmentStatusBadge('Preparing')).toContain('bg-warning');
        expect(getFulfillmentStatusBadge('Shipped')).toContain('bg-info');
        expect(getFulfillmentStatusBadge('Delivered')).toContain('bg-success');
        expect(getFulfillmentStatusIcon('Shipped')).toContain('fa-truck-fast');
        expect(getFulfillmentStatusIcon('Delivered')).toContain('fa-circle-check');
    });
});

describe('extractApiError helper', () => {
    it('extracts message from Axios response payload', () => {
        const err = new AxiosError('Request failed', '422', undefined, undefined, {
            status: 422,
            statusText: 'Unprocessable Entity',
            headers: {},
            config: { headers: new AxiosHeaders() },
            data: { message: 'Tracking number is required when shipped.' },
        });
        expect(extractApiError(err, 'Fallback')).toBe('Tracking number is required when shipped.');
    });

    it('extracts first validation error when response.data.errors is present', () => {
        const err = new AxiosError('Validation failed', '422', undefined, undefined, {
            status: 422,
            statusText: 'Unprocessable Entity',
            headers: {},
            config: { headers: new AxiosHeaders() },
            data: { errors: { shipping_carrier: ['Shipping carrier is required.'] } },
        });
        expect(extractApiError(err, 'Fallback')).toBe('Shipping carrier is required.');
    });

    it('falls back gracefully for generic or unknown errors', () => {
        expect(extractApiError(new Error('Network down'), 'Fallback')).toBe('Network down');
        expect(extractApiError(null, 'Fallback')).toBe('Fallback');
    });
});

describe('useDialog composable', () => {
    it('resolves confirmDialog true on confirm and false on cancel', async () => {
        const p1 = confirmDialog({ title: 'Delete', message: 'Proceed?' });
        closeDialog(true);
        expect(await p1).toBe(true);

        const p2 = confirmDialog({ title: 'Delete', message: 'Proceed?' });
        closeDialog(false);
        expect(await p2).toBe(false);
    });

    it('resolves promptDialog with entered string or null when cancelled', async () => {
        const p1 = promptDialog({ title: 'Name', message: 'Enter name' });
        dialogState.inputValue = 'Q1 Template';
        closeDialog(true);
        expect(await p1).toBe('Q1 Template');

        const p2 = promptDialog({ title: 'Name', message: 'Enter name' });
        dialogState.inputValue = 'Ignored';
        closeDialog(false);
        expect(await p2).toBeNull();
    });
});
