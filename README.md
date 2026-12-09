# BoxQ

> **BoxQ is an end-to-end procurement and spend-management platform that takes a purchase request from requisition to approval, purchase order, goods receipt, payment, and reconciliation — with budgets, vendors, OCR, and analytics built in.**

---

## About

**Short description (GitHub "About"):**

> End-to-end procurement and spend-management platform — requisitions, multi-stage approvals, budgets, purchase orders, goods receipts, vendor portal, OCR invoice capture, payments, and analytics.

**Longer description:**

BoxQ is a full-stack procurement platform for teams that need control over how money is requested and spent. Employees raise requisitions with line items, taxes, attachments, and cost centers; managers, VPs, and finance approve them through a configurable multi-stage workflow; finance then issues purchase orders, receives goods, uploads invoices (optionally captured with OCR), and pays vendors. Budgets are checked automatically, every step is auditable, and analytics surface spend by department, vendor, and item.

The project is split into two deployable parts:

| Part | What it is |
| --- | --- |
| `boxq-api` | Laravel 12 REST API backed by MongoDB, with Sanctum auth, workflow/services layer, mail + in-app notifications, PDF generation, and third-party integrations. |
| `boxq-app` | Vue 3 + TypeScript SPA (Vite, Pinia, Vue Router) that consumes the API. |

---

## Features

### Requisitions
- Draft, submit, edit, recall, and cancel requisitions.
- Line items, subtotal, configurable tax (default 11%), attachments, and per-line cost centers.
- Multi-currency support (USD base, IDR) with live exchange rates and cached fallback rates.
- Automatic over-budget detection against department monthly budgets.
- Full audit trail per requisition.

### Approvals
- Multi-stage approval: **Manager → VP (high value) → Finance Director**.
- Automatic approval for requests under a configurable USD threshold.
- Approval/rejection with reasons, email approval links with expiring tokens.
- Manager delegation by department and date range.
- Email + in-app notifications for every state change.

### Procurement & vendors
- Vendor directory with bank details, tax IDs, payment terms, and contacts.
- Purchase order generation with sequential document numbers and PDF download.
- Send purchase orders to vendors by email.
- Vendor portal for vendors to view their orders, upload invoices, and download documents.
- Goods receipt notes (GRN) to record received deliveries.

### Payments & reconciliation
- Xendit disbursement integration (bank transfers), disabled by default.
- Webhook handling with signature/token validation and idempotent payment claiming.
- Partial payments, payment failure states, and reconciliation.
- Invoice amount tolerance checks and duplicate/in-flight payment protection.

### Insight & administration
- Analytics dashboard: MTD spend, burn rate projection, spend by department/vendor/item, average cycle time, duplicate-request anomalies.
- CSV export of analytics data.
- Invoice OCR via Mindee (async enqueue + poll) with configurable model.
- Admin screens for users, products/catalog, and department budgets.
- Role-based access control, account activation checks, rate limiting, and API tokens.

---

## Tech stack

| Layer | Technologies |
| --- | --- |
| **Frontend** | Vue 3, TypeScript, Vite, Pinia, Vue Router, Bootstrap 5, Chart.js / vue-chartjs, Axios, Laravel Echo + Pusher, vue-toastification |
| **Backend** | PHP 8.2+, Laravel 12, Laravel Sanctum, MongoDB (`mongodb/laravel-mongodb`), DomPDF, Laravel Telescope |
| **Integrations** | Xendit (disbursements), Mindee (invoice OCR), SMTP/Resend (email), Pusher (broadcasting), exchange-rate API |
| **Tooling** | PHPUnit, Laravel Pint, ESLint + Oxlint, Prettier, Vitest, vue-tsc |

---

## Repository structure

```text
boxq/
├── boxq-api/                 # Laravel REST API
│   ├── app/
│   │   ├── Http/Controllers/ # Auth, requisitions, POs, vendors, analytics, webhooks, OCR…
│   │   ├── Models/           # Requisition, User, Vendor, PurchaseOrder, Payment, Budget…
│   │   ├── Services/         # Workflow, notifications, payments, budgets, FX, OCR helpers
│   │   ├── Policies/         # Role/ownership authorization
│   │   └── Mail/             # Transactional emails
│   ├── config/boxq.php       # Product-specific configuration
│   ├── database/seeders/     # Demo users, products, and requisitions
│   └── routes/api.php        # API surface
└── boxq-app/                 # Vue 3 SPA
    └── src/
        ├── views/            # Auth, procurement, admin, analytics, vendor, settings
        ├── layouts/          # Auth, main, vendor shells
        ├── stores/           # Pinia auth store
        ├── router/           # Routes + auth/role guards
        └── services/api.ts   # Axios client + interceptors
```

---

## Roles

| Role | Capabilities |
| --- | --- |
| `employee` | Create and manage own requisitions, browse catalog, track status. |
| `manager` | Approve requests for their department; can delegate approval rights. |
| `finance` | Final-stage approvals, purchase orders, receipts, payments, reconciliation. |
| `admin` | Full access, including user, product, and budget administration. |
| `vendor` | Vendor portal only: view assigned orders, upload invoices. |

---

## Approval workflow

```text
Draft
  └─ submit ──► Pending (Manager)
                  ├─ amount <  $500  ─► Approved (auto)
                  ├─ amount <= $5000 ─► Approved
                  └─ amount >  $5000 ─► Pending (VP) ─► Pending (Finance Director) ─► Approved
                                                                                     │
                                        Approved ─► PO Created ─► Received ─────────┘
                                                                   │
                                            Processing Payment ─► Partially Paid ─► Paid ─► Reconciled
```

Rejected, Cancelled, and Payment Failed are terminal/branch states. Amounts are normalized to USD for approval and budget logic; IDR payments are reconciled against the expected invoice total.

---

## Getting started

### Prerequisites

- PHP **8.2+** with the MongoDB PHP extension
- Composer 2
- MongoDB running locally (or a connection URI)
- Node.js **20.19+** or **22.12+** (per `boxq-app` engines)
- npm

### 1. Backend — `boxq-api`

```bash
cd boxq-api
composer install
cp .env.example .env          # Windows: copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed           # loads demo users, products, requisitions
php artisan serve             # http://127.0.0.1:8000
```

Make sure `.env` points at MongoDB:

```dotenv
DB_CONNECTION=mongodb
DB_URI="mongodb://127.0.0.1:27017"
DB_DATABASE=boxq_db
```

> `DatabaseSeeder` **truncates** the `users`, `requisitions`, and `products` collections before seeding. Do not run it against data you want to keep.

### 2. Frontend — `boxq-app`

```bash
cd boxq-app
npm install
npm run dev                   # http://localhost:5173
```

The SPA talks to the API at `http://127.0.0.1:8000/api`, configured in `boxq-app/src/services/api.ts`. The API's CORS origins come from `CORS_ALLOWED_ORIGINS` (defaults to the Vite dev server).

---

## Demo accounts

After seeding, all demo users share the password **`password123`**:

| Email | Role | Department |
| --- | --- | --- |
| `admin@boxq.com` | admin | IT |
| `marcus@boxq.com` | finance | Finance |
| `sarah@boxq.com` | manager | HR |
| `albert@boxq.com` | manager | Engineering |
| `esdeekid@boxq.com` | employee | HR |
| `darren@boxq.com` | employee | Engineering |
| `alex@boxq.com` | employee | Engineering |

---

## Configuration

Product behavior is centralized in `boxq-api/config/boxq.php` and driven by environment variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| `FRONTEND_URL` | `http://localhost:5173` | Base URL used in emails and approval links |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:5173` | Comma-separated allowed origins |
| `SANCTUM_EXPIRATION_MINUTES` | `10080` | API token lifetime |
| `BOXQ_ALLOW_PUBLIC_REGISTRATION` | `false` | Enable public self-registration |
| `BOXQ_TAX_RATE` | `0.11` | Default tax rate |
| `BOXQ_AUTO_APPROVE_UNDER_USD` | `500` | Auto-approval threshold |
| `BOXQ_VP_ABOVE_USD` | `5000` | Amount above which VP approval is required |
| `BOXQ_APPROVAL_TOKEN_TTL_HOURS` | `168` | Email approval link lifetime |
| `BOXQ_DEFAULT_IDR_RATE` | `15500` | Fallback USD→IDR rate |
| `BOXQ_FX_URL` | exchangerate-api | Exchange-rate provider endpoint |
| `BOXQ_PAYMENTS_ENABLED` | `false` | Enable Xendit disbursements |
| `BOXQ_PAYMENT_TOLERANCE` | `1.0` | Allowed payment amount variance (IDR) |
| `BOXQ_ATTACHMENT_DISK` | `local` | Disk for requisition/invoice attachments |
| `BOXQ_ATTACHMENT_MAX_KB` | `5120` | Attachment size limit |
| `BOXQ_FALLBACK_APPROVER_EMAIL` | — | Approver notified when no manager is found |
| `BOXQ_PER_PAGE` / `BOXQ_MAX_PER_PAGE` | `15` / `100` | Pagination defaults |

### Optional integrations

| Integration | Variables | Notes |
| --- | --- | --- |
| **Xendit** | `XENDIT_SECRET_KEY`, `XENDIT_WEBHOOK_TOKEN`, `XENDIT_BASE_URL` | Required for payments; webhook endpoint is `POST /api/webhooks/xendit`. |
| **Mindee OCR** | `MINDEE_API_KEY`, `MINDEE_MODEL_ID`, `MINDEE_BASE_URL` | Required for invoice scanning; returns `503 OCR_NOT_CONFIGURED` when absent. |
| **Email** | `MAIL_*` | Defaults to Resend SMTP in `.env.example`. Queued mail requires a worker. |
| **Broadcasting** | `BROADCAST_CONNECTION`, Pusher keys | Set to `log` by default for local development. |

> Payments are off by default. Enabling them also requires the vendor to have an invoice and bank details on file, and a running queue worker for notifications.

---

## API overview

Base URL: `http://127.0.0.1:8000/api`

Authentication uses Sanctum personal access tokens:

```http
Authorization: Bearer <token>
```

| Area | Endpoints |
| --- | --- |
| **Auth** | `POST /register`, `POST /login`, `POST /logout`, `GET /user` |
| **Requisitions** | `GET/POST /requisitions`, `GET/PUT /requisitions/{id}`, `PATCH /requisitions/{id}/status`, `POST /{id}/assign-vendor`, `/invoice`, `/send-po`, `/recall`, `/cancel`; `GET /{id}/po`, `/file/{type}`, `/audit-logs` |
| **Email approvals** | `GET/POST /requisitions/{id}/email-approval` |
| **Purchase orders** | `GET/POST /purchase-orders`, `GET /purchase-orders/{id}/pdf` |
| **Vendors** | `GET/POST /vendors`, `GET/PUT/DELETE /vendors/{id}` |
| **Vendor portal** | `GET /vendor-portal/orders`, `GET /vendor-portal/orders/{id}`, invoice upload/download |
| **Receipts** | `GET/POST /grn` |
| **Budgets** | `GET /budgets`, `GET /budget/current`, `POST /budgets` |
| **Payments** | `POST /webhooks/xendit` (public, token-validated webhook) |
| **OCR** | `POST /ocr/scan-invoice`, `POST /ocr/poll-invoice` |
| **Analytics** | `GET /analytics/dashboard`, `GET /analytics/export` |
| **Notifications** | `GET /notifications`, `POST /notifications/read` |
| **Users & profile** | `GET/POST/PUT /users`, `POST /user/delegate`, `PUT /user/password`, `POST /user/avatar`, `PUT /user/preferences` |
| **Catalog** | `apiResource /products` |
| **Meta** | `GET /meta` |

---

## Scripts

### Backend (`boxq-api`)

| Command | Description |
| --- | --- |
| `composer setup` | Install deps, create `.env`, generate key, migrate, build frontend assets |
| `composer dev` | Run server, queue listener, log tail, and Vite concurrently |
| `composer test` | Clear config and run the test suite |
| `composer lint` / `composer lint:fix` | Check / apply Laravel Pint formatting |

### Frontend (`boxq-app`)

| Command | Description |
| --- | --- |
| `npm run dev` | Start Vite dev server |
| `npm run build` | Type-check and build for production |
| `npm run preview` | Preview the production build |
| `npm run test:unit` | Run Vitest unit tests |
| `npm run lint` | Run Oxlint and ESLint with fixes |
| `npm run format` | Format `src/` with Prettier |

---

## Testing

```bash
# API
cd boxq-api
php artisan test

# Frontend
cd boxq-app
npm run test:unit
```

CI-style checks:

```bash
cd boxq-api && composer lint
cd boxq-app && npm run build && npm run lint
```

---

## Operational notes

- **MongoDB is the datastore.** All core models use the `mongodb` connection; `DB_CONNECTION` must be `mongodb`.
- **Queues matter.** Notification emails are queued; use `php artisan queue:work` (or `composer dev`) so they are delivered. `QUEUE_CONNECTION=sync` executes them inline.
- **Public registration is disabled** by default. Admins create users from the user-management screen.
- **Email approval links** are time-limited and invalidated when the requisition advances or is decided.
- **Webhooks are public endpoints**, protected by the Xendit token middleware plus rate limiting — keep secrets out of source control.
- **Telescope** is installed for local debugging at `/telescope` in non-production environments.

---

Built with Laravel + Vue. Internal procurement tooling, organized as a two-app monorepo.
