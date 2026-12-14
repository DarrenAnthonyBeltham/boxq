import { describe, it, expect, beforeEach } from 'vitest';
import { useI18n } from '../i18n';

describe('EN / ID i18n composable', () => {
    beforeEach(() => {
        localStorage.clear();
        useI18n().setLocale('en');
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

    it('falls back gracefully when a translation key is unknown', () => {
        const { t } = useI18n();

        expect(t('nav.UnknownKey', 'Fallback Label')).toBe('Fallback Label');
        expect(t('nav.UnknownKey')).toBe('nav.UnknownKey');
    });
});
