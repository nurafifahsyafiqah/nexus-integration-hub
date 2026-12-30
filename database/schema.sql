CREATE TABLE organizations (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL
);
CREATE TABLE users (
  id INTEGER PRIMARY KEY,
  organization_id INTEGER NOT NULL REFERENCES organizations(id),
  name TEXT NOT NULL,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('admin', 'manager', 'director', 'viewer'))
);
CREATE TABLE sessions (
  token_hash TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES users(id),
  expires_at INTEGER NOT NULL
);
CREATE TABLE login_failures (
  email TEXT NOT NULL,
  failed_at INTEGER NOT NULL
);
CREATE INDEX login_failures_recent ON login_failures (email, failed_at);

CREATE TABLE integrations (
  id INTEGER PRIMARY KEY,
  organization_id INTEGER NOT NULL REFERENCES organizations(id),
  name TEXT NOT NULL,
  source_type TEXT NOT NULL,
  destination_type TEXT NOT NULL,
  destination_url TEXT NOT NULL,
  secret_encrypted TEXT NOT NULL,        -- key we send to the destination
  inbound_key_hash TEXT NOT NULL UNIQUE, -- key the source sends to us
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'disabled'))
);
CREATE INDEX integrations_org ON integrations (organization_id);

CREATE TABLE mapping_configs (
  id INTEGER PRIMARY KEY,
  integration_id INTEGER NOT NULL REFERENCES integrations(id),
  version INTEGER NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('active', 'archived')),
  created_at INTEGER NOT NULL,
  UNIQUE (integration_id, version)
);
-- The database itself guarantees one active version per integration.
CREATE UNIQUE INDEX one_active_mapping ON mapping_configs (integration_id) WHERE status = 'active';

CREATE TABLE mapping_fields (
  id INTEGER PRIMARY KEY,
  mapping_config_id INTEGER NOT NULL REFERENCES mapping_configs(id),
  source_field TEXT NOT NULL,
  destination_field TEXT NOT NULL,
  data_type TEXT NOT NULL,
  required INTEGER NOT NULL,
  default_value TEXT,
  transformation TEXT,
  UNIQUE (mapping_config_id, destination_field)
);
CREATE TABLE approval_steps (
  id INTEGER PRIMARY KEY,
  integration_id INTEGER NOT NULL REFERENCES integrations(id),
  sequence INTEGER NOT NULL,
  approver_role TEXT NOT NULL,
  above_cents INTEGER NOT NULL, -- needed when the amount is above this
  UNIQUE (integration_id, sequence)
);
CREATE TABLE transactions (
  id INTEGER PRIMARY KEY,
  organization_id INTEGER NOT NULL REFERENCES organizations(id),
  integration_id INTEGER NOT NULL REFERENCES integrations(id),
  mapping_config_id INTEGER NOT NULL REFERENCES mapping_configs(id),
  reference TEXT NOT NULL,
  payload_hash TEXT NOT NULL,
  source_payload TEXT NOT NULL,
  mapped_payload TEXT NOT NULL,
  submitted_by INTEGER REFERENCES users(id), -- NULL when an external system sent it
  status TEXT NOT NULL CHECK (status IN ('pending_approval', 'queued', 'processing', 'retrying', 'completed', 'failed', 'rejected')),
  attempts INTEGER NOT NULL DEFAULT 0,
  run_at INTEGER,
  locked_at INTEGER,
  last_error TEXT,
  destination_id TEXT,
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL,
  UNIQUE (integration_id, reference) -- the same invoice can never be stored twice
);
CREATE INDEX transactions_due ON transactions (status, run_at);
CREATE INDEX transactions_org ON transactions (organization_id, id);

CREATE TABLE approval_requests (
  id INTEGER PRIMARY KEY,
  transaction_id INTEGER NOT NULL REFERENCES transactions(id),
  sequence INTEGER NOT NULL,
  approver_role TEXT NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('waiting', 'pending', 'approved', 'rejected', 'cancelled')),
  reviewer_id INTEGER REFERENCES users(id),
  comment TEXT,
  reviewed_at INTEGER,
  UNIQUE (transaction_id, sequence)
);
CREATE TABLE transaction_logs (
  id INTEGER PRIMARY KEY,
  transaction_id INTEGER NOT NULL REFERENCES transactions(id),
  event TEXT NOT NULL,
  details TEXT NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE INDEX transaction_logs_tx ON transaction_logs (transaction_id, id);
CREATE TABLE notifications (
  id INTEGER PRIMARY KEY,
  organization_id INTEGER NOT NULL REFERENCES organizations(id),
  transaction_id INTEGER NOT NULL REFERENCES transactions(id),
  message TEXT NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE TABLE audit_logs (
  id INTEGER PRIMARY KEY,
  organization_id INTEGER NOT NULL REFERENCES organizations(id),
  user_id INTEGER REFERENCES users(id),
  action TEXT NOT NULL,
  changes TEXT NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE INDEX audit_logs_org ON audit_logs (organization_id, id);
