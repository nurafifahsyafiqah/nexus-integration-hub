# Nexus Integration Hub

[![CI](https://github.com/nurafifahsyafiqah/nexus-integration-hub/actions/workflows/ci.yml/badge.svg)](https://github.com/nurafifahsyafiqah/nexus-integration-hub/actions/workflows/ci.yml)

Moves invoices from one business system to another: checks them, maps the fields, collects approvals, delivers them, and recovers when the other system fails.

![An invoice that failed, retried and was delivered without a duplicate](docs/screenshot.png)

All companies, people and invoices here are invented. The ERP and finance systems are simulated.

## The scenario

1. The ERP sends invoice INV-2026-001 for RM 12,500.
2. Nexus validates it and maps its fields.
3. The amount is above RM 10,000, so a manager and then a director must approve it.
4. Nexus sends it to the finance system, which **saves it and then returns HTTP 500**.
5. Nexus waits, retries with the same idempotency key, and finance recognises it.

Result: one invoice in finance, and a full history of what happened.

## Run it

You need PHP 8.3 with the `pdo_sqlite`, `curl` and `sodium` extensions. There is nothing to install.

```bash
php bin/start.php           # add --reset to start again with fresh data
```

Open http://localhost:8080 and sign in as `admin@demo.test`. The demo password is filled in.

With Docker:

```bash
docker build -t nexus .
docker run -p 127.0.0.1:8080:8080 nexus
```

To see a recovery:

1. As the **admin**, open **Failure demo**, choose "Saves the invoice, then returns HTTP 500", and send an invoice.
2. Sign in as the **manager** and approve it. Do the same as the **director**.
3. As the **admin**, set the finance system back to "Working normally" and open the transaction.

## Test it

```bash
php tests/run.php
```

The tests cover retries, competing workers, a crashed worker, duplicate invoices, approval rules, encryption and keeping companies' data apart.

## What is built

| Area | Status |
|---|---|
| Several companies, kept apart in the backend | Built |
| Sign-in, four roles and permissions | Built |
| Integrations, connection test, encrypted credentials | Built. The screen for adding one is not: use the API |
| Field mapping with version history | Built |
| Two-step approval by amount | Built. Rules are fixed at RM 10,000 |
| Background worker, retry with backoff, no duplicates | Built |
| Dashboard, transaction history, audit log | Built |
| Laravel, Vue 3, MySQL and Redis | **Next stage** |
| User management, OAuth 2.0, webhooks, email | Not started |

This first stage is plain PHP with SQLite, so the core engine could be proven before adding a framework. The [decisions](docs/decisions.md) page explains why, and what changes in the next stage.

## Documents

- [Architecture and database](docs/architecture.md)
- [API](docs/api.md)
- [Technical decisions](docs/decisions.md)
