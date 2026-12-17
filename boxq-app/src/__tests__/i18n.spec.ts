import { describe, it, expect, beforeEach } from 'vitest';
import { LOCALES, messages, useI18n } from '../i18n';
import { FULFILLMENT_STATUSES } from '../utils/formatting';

describe('EN / ID i18n composable', () => {
    beforeEach(() => {
        localStorage.clear();
        useI18n().setLocale('en');
    });

    it('exposes en and id locales with 100% translation key parity and non-empty values', () => {
        expect(LOCALES).toEqual(['en', 'id']);
        const enKeys = Object.keys(messages.en).sort();
        const idKeys = Object.keys(messages.id).sort();

        expect(idKeys).toEqual(enKeys);
        for (const key of enKeys) {
            expect(messages.en[key]?.trim().length).toBeGreaterThan(0);
            expect(messages.id[key]?.trim().length).toBeGreaterThan(0);
        }
    });

    it('defaults to English and translates navigation labels', () => {
        const { locale, t } = useI18n();

        expect(locale.value).toBe('en');
        expect(t('nav.Dashboard')).toBe('Dashboard');
        expect(t('nav.Purchase Orders')).toBe('Purchase Orders');
        expect(t('nav.Platform & Security')).toBe('Platform & Security');
    });

    it('switches to Bahasa Indonesia and persists locale in localStorage', () => {
        const { locale, setLocale, t } = useI18n();

        setLocale('id');

        expect(locale.value).toBe('id');
        expect(localStorage.getItem('boxq_locale')).toBe('id');
        expect(t('nav.Dashboard')).toBe('Dasbor');
        expect(t('nav.Purchase Orders')).toBe('Pesanan Pembelian (PO)');
        expect(t('nav.3-Way Matching')).toBe('Pencocokan 3-Arah');
        expect(t('nav.Platform & Security')).toBe('Platform & Keamanan');
    });

    it('interpolates named parameters in both locales', () => {
        const { setLocale, t } = useI18n();

        expect(t('pagination.summary', { current: 2, last: 5 })).toBe('Page 2 of 5');
        expect(t('budgets.empty', { period: '2026-12' })).toBe('No budgets configured for 2026-12.');

        setLocale('id');
        expect(t('pagination.summary', { current: 2, last: 5 })).toBe('Halaman 2 dari 5');
        expect(t('budgets.empty', { period: '2026-12' })).toBe('Belum ada anggaran dikonfigurasi untuk 2026-12.');
    });

    it('translates canonical statuses and all fulfillment statuses in EN and ID', () => {
        const { setLocale, translateStatus, translateFulfillment } = useI18n();

        expect(translateStatus('PO Created')).toBe('PO Created');
        expect(translateStatus('UnknownStatus')).toBe('UnknownStatus');

        for (const status of FULFILLMENT_STATUSES) {
            expect(translateFulfillment(status)).toBe(status);
        }

        setLocale('id');
        expect(translateStatus('PO Created')).toBe('PO Dibuat');
        expect(translateStatus('Paid')).toBe('Lunas');
        expect(translateFulfillment('Preparing')).toBe('Sedang Disiapkan');
        expect(translateFulfillment('Shipped')).toBe('Dikirim');
        expect(translateFulfillment('Delivered')).toBe('Terkirim Penuh');
        expect(translateFulfillment('CustomState')).toBe('CustomState');
    });

    it('falls back gracefully when a translation key is unknown', () => {
        const { t } = useI18n();

        expect(t('nav.UnknownKey', 'Fallback Label')).toBe('Fallback Label');
        expect(t('nav.UnknownKey')).toBe('nav.UnknownKey');
    });
});
