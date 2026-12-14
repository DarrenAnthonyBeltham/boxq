import { describe, it, expect } from 'vitest';
import {
    formatMoney,
    formatShortId,
    getBatchStatusBadge,
    getMatchStatusBadge,
    getPoStatusBadge,
    getRequisitionStatusBadge,
} from '../utils/formatting';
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

    it('maps requisition, PO, 3-way match, and batch statuses to canonical Bootstrap badges', () => {
        expect(getRequisitionStatusBadge('Draft')).toContain('bg-secondary');
        expect(getRequisitionStatusBadge('Approved')).toContain('bg-success');
        expect(getRequisitionStatusBadge('Rejected')).toContain('bg-danger');
        expect(getPoStatusBadge('Sent')).toContain('bg-info');
        expect(getPoStatusBadge('Cancelled')).toContain('bg-danger');
        expect(getMatchStatusBadge('exception')).toContain('bg-danger');
        expect(getMatchStatusBadge('matched')).toContain('bg-success');
        expect(getBatchStatusBadge('partially_failed')).toContain('bg-danger');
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
