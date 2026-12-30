# API

Base path: `/api/v1`. Send and receive JSON.

## For source systems

`POST /inbound/{integration_id}` with the header `X-Api-Key`. The key is shown once, when the integration is created.

```json
{
  "invoiceNo": "INV-2026-001",
  "customer": { "name": "ABC Technology Sdn Bhd" },
  "totalAmount": "12,500.00",
  "invoiceDate": "2026-11-05"
}
```

| Response | Meaning |
|---|---|
| 202 | Accepted |
| 200 | Already received. Nothing new was created |
| 401 | Wrong key |
| 409 | Same invoice number with different details, or the integration is disabled |
| 422 | Invalid fields, listed by name |

## For the web app

These need a signed-in session, except login.

| Method | Path | Who |
|---|---|---|
| POST | `/auth/login`, `/auth/logout` | Everyone |
| GET | `/me`, `/dashboard`, `/integrations`, `/transactions`, `/transactions/{id}` | Everyone |
| POST | `/integrations` | Admin |
| PUT | `/integrations/{id}/status` | Admin |
| POST | `/integrations/{id}/test` | Admin |
| POST | `/integrations/{id}/sync` | Admin, manager |
| GET | `/integrations/{id}/mapping` | Everyone |
| PUT | `/integrations/{id}/mapping` | Admin |
| POST | `/transactions/{id}/retry` | Admin |
| GET | `/approvals` | Lists steps the user can decide |
| POST | `/approvals/{id}/approve`, `/approvals/{id}/reject` | Manager, director |
| GET | `/audit-logs` | Admin, director |

`/transactions` and `/audit-logs` accept `page`. `/transactions` also accepts `status`.

## Errors

```json
{ "error": { "code": "validation_failed", "message": "The invoice has invalid fields.", "fields": { "totalAmount": "Not a valid money value." } } }
```
