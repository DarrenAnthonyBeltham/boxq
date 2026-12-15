# BoxQ

> **End-to-end procurement and spend management — from requisition to approval, purchase order, goods receipt, payment, and reconciliation.**

BoxQ is a full-stack procurement platform for teams that need control over how money is requested and spent. Employees raise requisitions, approvers review them through a multi-stage workflow, and finance handles purchase orders, receipts, vendor payments, and reconciliation — with budgets, vendors, OCR, and analytics built in.

## Features

- **Requisitions** — line items, tax, attachments, cost centers, drafts, recall/cancel, and a full audit trail.
- **Approvals** — manager → VP → finance workflow, auto-approval thresholds, email approval links, and delegation.
- **Budgets** — department monthly limits with automatic over-budget detection.
- **Procurement** — vendor directory, purchase orders with PDFs, email delivery, and goods receipt notes.
- **Vendor portal** — vendors view their orders and upload invoices.
- **Payments** — Xendit disbursements, partial payments, webhook handling, failures, and reconciliation.
- **Analytics** — MTD spend, burn-rate projection, spend by department/vendor/item, cycle time, and CSV export.
- **OCR** — invoice capture via Mindee.
- **Administration** — users, products, budgets, roles, and in-app/email notifications.
- **Multi-currency** — USD base with IDR support and live exchange rates.

## Tech stack

| Layer | Technologies |
| --- | --- |
| Frontend | Vue 3, TypeScript, Vite, Pinia, Vue Router, Bootstrap, Chart.js, Axios |
| Backend | PHP 8.2+, Laravel 12, Sanctum, MongoDB, DomPDF |
| Integrations | Xendit, Mindee, SMTP/Resend, Pusher |
| Tooling | PHPUnit, Pint, ESLint/Oxlint, Prettier, Vitest |

## Project structure

```text
boxq/
├── boxq-api/   # Laravel REST API (MongoDB-backed)
└── boxq-app/   # Vue 3 single-page application
```

## Roles

| Role | Capabilities |
| --- | --- |
| `employee` | Raise and track own requisitions; browse the catalog. |
| `manager` | Approve requests for their department; delegate approvals. |
| `finance` | Final approval, purchase orders, receipts, payments, reconciliation. |
| `admin` | Full access, including user, product, and budget administration. |
| `vendor` | Vendor portal: assigned orders and invoice uploads. |
