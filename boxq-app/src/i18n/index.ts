import { ref } from 'vue';

export type Locale = 'en' | 'id';

const messages: Record<Locale, Record<string, string>> = {
    en: {
        // Navigation
        'nav.Dashboard': 'Dashboard',
        'nav.Analytics': 'Analytics',
        'nav.Catalog': 'Catalog',
        'nav.New Request': 'New Request',
        'nav.Vendors': 'Vendors',
        'nav.RFQ / Sourcing': 'RFQ / Sourcing',
        'nav.Contracts & Savings': 'Contracts & Savings',
        'nav.Purchase Orders': 'Purchase Orders',
        'nav.Receiving': 'Receiving',
        'nav.3-Way Matching': '3-Way Matching',
        'nav.Payments Hub': 'Payments Hub',
        'nav.Users': 'Users',
        'nav.Approval Matrix': 'Approval Matrix',
        'nav.Budgets': 'Budgets',
        'nav.Products': 'Products',
        'nav.Platform & Security': 'Platform & Security',
        'nav.catalog': 'Product Catalog',
        'nav.manageCatalog': 'Product Management',
        'nav.approvalMatrix': 'Approval Matrix Builder',

        // Header & Menus
        'header.search': 'Search...',
        'header.searchPlaceholder': 'Search requisitions, POs, vendors, invoices, or jump to a page...',
        'header.adminSection': 'Administration',
        'header.notifications': 'Notifications',
        'header.noNotifications': 'You have no notifications.',
        'header.markAllRead': 'Mark all as read',
        'header.myProfile': 'My Profile',
        'header.settings': 'Settings',
        'header.signOut': 'Sign Out',

        // Auth / Login / 2FA / SSO
        'auth.welcomeBack': 'Welcome Back',
        'auth.signInSubtitle': 'Sign in to access BoxQ Procurement.',
        'auth.email': 'Email',
        'auth.password': 'Password',
        'auth.signIn': 'Sign In',
        'auth.signingIn': 'Signing in...',
        'auth.newEmployee': 'New employee?',
        'auth.createAccount': 'Create Account',
        'auth.twoFactorTitle': 'Two-Factor Verification',
        'auth.twoFactorSubtitle': 'Enter the 6-digit code from your authenticator app or a recovery code.',
        'auth.totpCode': 'Authenticator Code (6 digits)',
        'auth.recoveryCode': 'Recovery Code',
        'auth.useRecoveryCode': 'Use a recovery code instead',
        'auth.useTotpCode': 'Use 6-digit authenticator code instead',
        'auth.verifyContinue': 'Verify & Sign In',
        'auth.backToLogin': 'Back to Sign In',
        'auth.orContinueWith': 'Or continue with SSO',

        // Dashboard
        'dashboard.title': 'Procurement Dashboard',
        'dashboard.subtitle': 'Manage purchase requests, approvals, and spend workflows.',
        'dashboard.newRequest': 'New Request',
        'dashboard.searchPlaceholder': 'Search by requester, department, or item...',
        'dashboard.allStatuses': 'All Statuses',
        'dashboard.saveFilter': 'Save Filter',
        'dashboard.bulkApprove': 'Bulk Approve',
        'dashboard.bulkAssignVendor': 'Assign Vendor',
        'dashboard.noRequests': 'No requisitions found matching your filters.',
        'dashboard.view': 'View',

        // Create & Detail Requisition
        'req.createTitle': 'Create Request',
        'req.editDraft': 'Edit Draft',
        'req.cloneRequest': 'Clone Request',
        'req.loadTemplate': 'Load Template...',
        'req.saveTemplate': 'Save Template',
        'req.makeRecurring': 'Make Recurring',
        'req.generalInfo': 'General Information',
        'req.requesterName': 'Requester Name',
        'req.department': 'Department',
        'req.category': 'Spend Category',
        'req.justification': 'Business Justification',
        'req.lineItems': 'Line Items',
        'req.suggestVendors': 'Suggest Vendors (AI)',
        'req.addItem': 'Add Item',
        'req.saveDraft': 'Save Draft',
        'req.submitRequest': 'Submit Request',
        'req.detailsTitle': 'Requisition Details',
        'req.detailsSubtitle': 'Review and process the purchase request.',
        'req.approve': 'Approve',
        'req.reject': 'Reject',
        'req.duplicateDraft': 'Duplicate Draft',
        'req.aiApprovalBrief': 'AI Approval Brief',

        // Analytics
        'analytics.title': 'Financial Intelligence & Analytics',
        'analytics.subtitle': 'MongoDB aggregation pipelines with date attribution, drill-down, 8 operational reports, and 5-rule anomaly detection.',
        'analytics.askAi': 'Ask AI About Spend',
        'analytics.askPlaceholder': "Ask in plain English, e.g. 'show me IT spend above $10k this quarter'...",
        'analytics.askBtn': 'Ask',
        'analytics.apply': 'Apply',
        'analytics.saveView': 'Save View',
        'analytics.scheduleEmail': 'Schedule Email',

        // Procurement Modules
        'vendors.title': 'Vendor Directory',
        'vendors.subtitle': 'Manage approved suppliers, KYC compliance, and performance scorecards.',
        'po.title': 'Purchase Orders',
        'po.subtitle': 'Track PO lifecycle, amendments, and vendor acknowledgements.',
        'grn.title': 'Goods Receipt & Receiving',
        'grn.subtitle': 'Record line-level received, accepted, rejected, and damaged quantities.',
        'invoices.title': '3-Way Invoice Matching',
        'invoices.subtitle': 'Verify PO ↔ GRN ↔ Invoice line quantities, unit prices, tolerance rules, and duplicate checks.',
        'payments.title': 'Payment Operations & Treasury Hub',
        'payments.subtitle': 'Schedule due dates, approve payment batches, reconcile bank statements, and forecast cash flow.',
        'platform.title': 'Platform, Integrations & Security',
        'platform.subtitle': 'Manage 2FA, active sessions, SSO, webhooks, ERP connectors, multi-entity ledgers, API keys, and PDPA/GDPR compliance.',

        // Common
        'common.cancel': 'Cancel',
        'common.save': 'Save',
        'common.close': 'Close',
        'common.loading': 'Loading...',
        'common.clear': 'Clear',
    },
    id: {
        // Navigation
        'nav.Dashboard': 'Dasbor',
        'nav.Analytics': 'Analitik',
        'nav.Catalog': 'Katalog',
        'nav.New Request': 'Permintaan Baru',
        'nav.Vendors': 'Vendor',
        'nav.RFQ / Sourcing': 'RFQ / Pengadaan',
        'nav.Contracts & Savings': 'Kontrak & Penghematan',
        'nav.Purchase Orders': 'Pesanan Pembelian (PO)',
        'nav.Receiving': 'Penerimaan Barang',
        'nav.3-Way Matching': 'Pencocokan 3-Arah',
        'nav.Payments Hub': 'Pusat Pembayaran',
        'nav.Users': 'Pengguna',
        'nav.Approval Matrix': 'Matriks Persetujuan',
        'nav.Budgets': 'Anggaran',
        'nav.Products': 'Produk',
        'nav.Platform & Security': 'Platform & Keamanan',
        'nav.catalog': 'Katalog Produk',
        'nav.manageCatalog': 'Manajemen Produk',
        'nav.approvalMatrix': 'Pembuat Matriks Persetujuan',

        // Header & Menus
        'header.search': 'Cari...',
        'header.searchPlaceholder': 'Cari permintaan, PO, vendor, faktur, atau buka halaman...',
        'header.adminSection': 'Administrasi',
        'header.notifications': 'Notifikasi',
        'header.noNotifications': 'Tidak ada notifikasi.',
        'header.markAllRead': 'Tandai semua dibaca',
        'header.myProfile': 'Profil Saya',
        'header.settings': 'Pengaturan',
        'header.signOut': 'Keluar',

        // Auth / Login / 2FA / SSO
        'auth.welcomeBack': 'Selamat Datang Kembali',
        'auth.signInSubtitle': 'Masuk untuk mengakses BoxQ Procurement.',
        'auth.email': 'Email',
        'auth.password': 'Kata Sandi',
        'auth.signIn': 'Masuk',
        'auth.signingIn': 'Memproses...',
        'auth.newEmployee': 'Karyawan baru?',
        'auth.createAccount': 'Buat Akun',
        'auth.twoFactorTitle': 'Verifikasi Dua Faktor (2FA)',
        'auth.twoFactorSubtitle': 'Masukkan kode 6 digit dari aplikasi autentikator atau kode pemulihan.',
        'auth.totpCode': 'Kode Autentikator (6 digit)',
        'auth.recoveryCode': 'Kode Pemulihan',
        'auth.useRecoveryCode': 'Gunakan kode pemulihan',
        'auth.useTotpCode': 'Gunakan kode autentikator 6 digit',
        'auth.verifyContinue': 'Verifikasi & Masuk',
        'auth.backToLogin': 'Kembali ke Halaman Masuk',
        'auth.orContinueWith': 'Atau masuk dengan SSO',

        // Dashboard
        'dashboard.title': 'Dasbor Pengadaan',
        'dashboard.subtitle': 'Kelola permintaan pembelian, persetujuan, dan alur belanja.',
        'dashboard.newRequest': 'Permintaan Baru',
        'dashboard.searchPlaceholder': 'Cari berdasarkan pemohon, departemen, atau barang...',
        'dashboard.allStatuses': 'Semua Status',
        'dashboard.saveFilter': 'Simpan Filter',
        'dashboard.bulkApprove': 'Setujui Massal',
        'dashboard.bulkAssignVendor': 'Tetapkan Vendor',
        'dashboard.noRequests': 'Tidak ada permintaan yang cocok dengan filter Anda.',
        'dashboard.view': 'Lihat',

        // Create & Detail Requisition
        'req.createTitle': 'Buat Permintaan',
        'req.editDraft': 'Ubah Draf',
        'req.cloneRequest': 'Duplikat Permintaan',
        'req.loadTemplate': 'Muat Templat...',
        'req.saveTemplate': 'Simpan Templat',
        'req.makeRecurring': 'Jadwalkan Berulang',
        'req.generalInfo': 'Informasi Umum',
        'req.requesterName': 'Nama Pemohon',
        'req.department': 'Departemen',
        'req.category': 'Kategori Belanja',
        'req.justification': 'Justifikasi Bisnis',
        'req.lineItems': 'Daftar Barang',
        'req.suggestVendors': 'Rekomendasi Vendor (AI)',
        'req.addItem': 'Tambah Barang',
        'req.saveDraft': 'Simpan Draf',
        'req.submitRequest': 'Kirim Permintaan',
        'req.detailsTitle': 'Detail Permintaan',
        'req.detailsSubtitle': 'Tinjau dan proses permintaan pembelian.',
        'req.approve': 'Setujui',
        'req.reject': 'Tolak',
        'req.duplicateDraft': 'Duplikat ke Draf',
        'req.aiApprovalBrief': 'Ringkasan Persetujuan AI',

        // Analytics
        'analytics.title': 'Intelijen Keuangan & Analitik',
        'analytics.subtitle': 'Pipeline agregasi MongoDB dengan atribusi tanggal, drill-down, 8 laporan operasional, dan deteksi anomali 5 aturan.',
        'analytics.askAi': 'Tanya AI Tentang Belanja',
        'analytics.askPlaceholder': "Tanya langsung, mis. 'show me IT spend above $10k this quarter'...",
        'analytics.askBtn': 'Tanya',
        'analytics.apply': 'Terapkan',
        'analytics.saveView': 'Simpan Tampilan',
        'analytics.scheduleEmail': 'Jadwalkan Email',

        // Procurement Modules
        'vendors.title': 'Direktori Vendor',
        'vendors.subtitle': 'Kelola pemasok resmi, kepatuhan KYC, dan kartu skor kinerja.',
        'po.title': 'Pesanan Pembelian (PO)',
        'po.subtitle': 'Pantau siklus PO, amandemen versi, dan tanda tangan vendor.',
        'grn.title': 'Penerimaan Barang (GRN)',
        'grn.subtitle': 'Catat jumlah barang diterima, disetujui, ditolak, dan rusak per baris.',
        'invoices.title': 'Pencocokan Faktur 3-Arah',
        'invoices.subtitle': 'Verifikasi kuantitas & harga PO ↔ GRN ↔ Faktur, toleransi, dan deteksi duplikat.',
        'payments.title': 'Operasional Pembayaran & Kas',
        'payments.subtitle': 'Jadwalkan jatuh tempo, setujui batch pembayaran, rekonsiliasi bank, dan proyeksi arus kas.',
        'platform.title': 'Platform, Integrasi & Keamanan',
        'platform.subtitle': 'Kelola 2FA, sesi aktif, SSO, webhook, konektor ERP, multi-entitas, API key, dan kepatuhan PDPA/GDPR.',

        // Common
        'common.cancel': 'Batal',
        'common.save': 'Simpan',
        'common.close': 'Tutup',
        'common.loading': 'Memuat...',
        'common.clear': 'Hapus',
    },
};

const currentLocale = ref<Locale>((localStorage.getItem('boxq_locale') as Locale) || 'en');

export function useI18n() {
    const setLocale = (next: Locale) => {
        currentLocale.value = next;
        localStorage.setItem('boxq_locale', next);
    };

    const t = (key: string, fallback?: string): string => {
        return messages[currentLocale.value]?.[key] ?? messages.en[key] ?? fallback ?? key;
    };

    return {
        locale: currentLocale,
        setLocale,
        t,
    };
}
