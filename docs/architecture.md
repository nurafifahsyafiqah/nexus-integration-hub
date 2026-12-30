# Architecture and database

One application with separate modules (a modular monolith), plus a background worker.

```mermaid
flowchart LR
  ERP[Source system] -->|API key| API
  UI[Web app] -->|Session| API
  API --> T[Transactions]
  API --> A[Approvals]
  API --> I[Integrations and mapping]
  T --> DB[(Database)]
  A --> DB
  I --> DB
  W[Worker] -->|takes due work| DB
  W -->|same idempotency key every time| F[Finance system]
```

## Life of a transaction

```mermaid
stateDiagram-v2
  [*] --> pending_approval: above RM 10,000
  [*] --> queued: RM 10,000 or less
  pending_approval --> queued: all steps approved
  pending_approval --> rejected
  queued --> processing
  processing --> completed
  processing --> retrying: temporary error
  retrying --> processing
  processing --> failed: refused, or 4 attempts used
  failed --> queued: retried by hand
```

## Main tables

```mermaid
erDiagram
  organizations ||--o{ users : has
  organizations ||--o{ integrations : owns
  integrations ||--o{ mapping_configs : versions
  mapping_configs ||--o{ mapping_fields : contains
  integrations ||--o{ approval_steps : requires
  integrations ||--o{ transactions : runs
  mapping_configs ||--o{ transactions : "used by"
  transactions ||--o{ approval_requests : needs
  transactions ||--o{ transaction_logs : records
  organizations ||--o{ audit_logs : records
```

The full schema is in [`database/schema.sql`](../database/schema.sql). Two rules are enforced by the database itself:

- `UNIQUE (integration_id, reference)`: the same invoice cannot be stored twice.
- `one_active_mapping`: an integration has only one active mapping version.
