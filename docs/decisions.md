# Technical decisions

## Start without a framework

The riskiest part is delivery: approvals, retries and duplicates. Stage 1 builds only that, in plain PHP, so it can be tested in seconds. The service classes do not depend on HTTP, which keeps the move to Laravel manageable.

| Now | Next stage |
|---|---|
| `Api.php` | Laravel routes, controllers and policies |
| `Worker.php` and the transactions table | Laravel queue on Redis |
| SQLite | MySQL 8 |
| Plain JavaScript | Vue 3 with TypeScript |

## Modular monolith, not microservices

One deployment and one database transaction are enough here. Splitting services would add network failures without solving a current problem.

## Three layers against duplicates

1. A unique constraint stops the same invoice being stored twice.
2. One `UPDATE` finds and locks each job, so two workers cannot take the same one.
3. Every attempt sends the same idempotency key, so the destination can recognise a repeat.

The third layer matters most. When finance saves an invoice and the reply is lost, Nexus cannot know it worked. It has to ask again safely. **This only works if the destination supports idempotency keys.** If it does not, search for the invoice number there before sending again.

## Retry only what may recover

No response, 408, 429 and 5xx are retried. Other errors, such as 400, would fail again, so a person is told straight away. Delays grow (2, 4, 8 seconds) with a random extra, so many failures do not all retry together. Real systems would use longer delays than this demo.

## Mapping versions are never edited

Each transaction records the version it used. An old invoice can still be explained after the mapping changes.

## Security

- Every lookup includes the organisation. Another company's record gives 404, not 403, so its existence is not revealed.
- Destination credentials are encrypted. Passwords, sessions and inbound keys are stored only as hashes.
- Integrations can only call hosts on an allowed list, so nobody can point one at an internal server.
- People cannot approve an invoice they submitted.

## Known limits

- SQLite allows one writer at a time. High volume needs MySQL and more workers.
- The encryption key is a file. Production should use a secrets manager.
- Notifications appear in the app only.
- PHP's built-in web server is for development, not production.
