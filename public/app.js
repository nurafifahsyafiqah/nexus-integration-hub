const root = document.getElementById('root');
let user = null;
let main = null;
let timer = null;

const LABELS = {
  pending_approval: 'Waiting for approval', queued: 'Queued', processing: 'Sending', retrying: 'Retrying soon', completed: 'Completed', failed: 'Failed', rejected: 'Rejected',
  active: 'Active', disabled: 'Disabled', archived: 'Archived', pending: 'Waiting for decision', waiting: 'Not started', approved: 'Approved', cancelled: 'Cancelled',
  received: 'Invoice received', approval_requested: 'Approval requested', approval_approved: 'Approved', approval_rejected: 'Rejected', delivered: 'Delivered to finance',
  attempt_failed: 'Attempt failed', administrator_notified: 'Administrator notified', manual_retry: 'Retried by hand', duplicate_ignored: 'Duplicate ignored',
};
const label = (value) => LABELS[value] ?? value.replaceAll('_', ' ');

// Builds elements with text, never HTML, because payloads come from outside.
function el(tag, props = {}, ...children) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(props)) {
    if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
    else if (key in node && key !== 'list') node[key] = value;
    else node.setAttribute(key, value);
  }
  node.append(...children.flat().filter((c) => c !== null && c !== false && c !== undefined));
  return node;
}
const card = (title, ...children) => el('section', { className: 'card' }, title && el('h2', {}, title), children);
const status = (value) => el('span', { className: `status ${value}` }, label(value));
const when = (seconds) => new Date(seconds * 1000).toLocaleString('en-MY', { dateStyle: 'medium', timeStyle: 'medium' });
const money = (data) => `${data.currency ?? ''} ${Number(data.amount).toLocaleString('en-MY', { minimumFractionDigits: 2 })}`.trim();
const can = (permission) => user.permissions.includes(permission);

function table(headings, rows, empty) {
  if (!rows.length) return el('p', { className: 'muted' }, empty);
  const cell = (tag, value, i) => el(tag, { className: headings[i].startsWith('#') ? 'number' : '' }, value ?? '');
  return el('div', { className: 'scroll' }, el('table', {},
    el('thead', {}, el('tr', {}, headings.map((h, i) => cell('th', h.replace('#', ''), i)))),
    el('tbody', {}, rows.map((row) => el('tr', {}, row.map((value, i) => cell('td', value, i)))))));
}

async function api(method, path, body) {
  const response = await fetch(`/api/v1${path}`, { method, headers: { 'content-type': 'application/json' }, body: method === 'GET' ? undefined : JSON.stringify(body ?? {}) });
  const result = await response.json();
  if (response.ok) return result;
  if (response.status === 401 && user) { user = null; showLogin('Your session ended. Sign in again.'); }
  const fields = Object.entries(result.error.fields ?? {}).map(([name, text]) => `${name}: ${text}`).join(' ');
  throw new Error([result.error.message, fields].filter(Boolean).join(' '));
}

// Runs an action from a button, and shows its result or error next to it.
function action(text, work, className = '') {
  const message = el('span', { role: 'status' });
  const button = el('button', { type: 'button', className, onclick: async () => {
    button.disabled = true;
    message.textContent = '';
    try { const done = await work(); message.className = 'done'; message.textContent = done ?? ''; }
    catch (error) { message.className = 'error'; message.textContent = error.message; }
    finally { button.disabled = false; }
  } }, text);
  return [button, message];
}

// ---------- pages ----------
async function dashboard() {
  const { data } = await api('GET', '/dashboard');
  const c = data.counts;
  const stat = (value, text) => el('div', {}, el('b', {}, String(value)), text);
  return [
    el('div', { className: 'stats' }, stat(c.completed, 'Completed'), stat(c.queued + c.processing + c.retrying, 'In progress'), stat(c.pending_approval, 'Waiting for approval'), stat(c.failed, 'Failed')),
    data.success_rate !== null && el('p', { className: 'muted' }, `${data.success_rate}% of finished deliveries succeeded.`),
    card('Recent transactions', transactionTable(data.recent)),
    card('Notifications', data.notifications.length ? table(['Message', 'Time'], data.notifications.map((n) => [open(n.transaction_id, n.message), when(n.created_at)])) : el('p', { className: 'muted' }, 'No failures to report.')),
  ];
}
const open = (id, text) => el('button', { className: 'link', type: 'button', onclick: () => go('transaction', { id }) }, text);
const transactionTable = (rows) => table(['Invoice', 'Customer', '#Amount', 'Status', '#Attempts', 'Received'],
  rows.map((t) => [open(t.id, t.reference), t.mapped_payload.customer_name, money(t.mapped_payload), status(t.status), String(t.attempts), when(t.created_at)]), 'No transactions yet.');

const pager = (page, more, target, params) => el('div', { className: 'actions' },
  page > 1 && el('button', { className: 'plain', onclick: () => go(target, { ...params, page: page - 1 }) }, 'Newer'),
  more && el('button', { className: 'plain', onclick: () => go(target, { ...params, page: page + 1 }) }, 'Older'));

async function transactions({ page = 1, filter = '' }) {
  const result = await api('GET', `/transactions?page=${page}&status=${filter}`);
  const select = el('select', { onchange: () => go('transactions', { filter: select.value }) },
    el('option', { value: '' }, 'All'), ['pending_approval', 'queued', 'retrying', 'completed', 'failed', 'rejected'].map((s) => el('option', { value: s, selected: s === filter }, label(s))));
  return [card(null, el('label', {}, 'Status', select), transactionTable(result.data), pager(page, result.has_more, 'transactions', { filter }))];
}

function describe({ event, details: d }) {
  if (event === 'received') return `Mapped with version ${d.mapping_version}.`;
  if (event === 'approval_requested') return `Needs: ${d.approvers.join(', then ')}.`;
  if (event.startsWith('approval_')) return `${d.by} (${d.role})${d.comment ? `: ${d.comment}` : ''}`;
  if (event === 'attempt_failed') return `Attempt ${d.attempt}. ${d.error} ${d.retry_in_seconds !== undefined ? `Next try in ${d.retry_in_seconds} seconds.` : 'No more automatic retries.'}`;
  if (event === 'delivered') return `Attempt ${d.attempt}, HTTP ${d.http_status}, ${d.duration_ms} ms.${d.already_existed ? ' Finance already had this invoice, so no duplicate was made.' : ''}`;
  if (event === 'manual_retry') return `By ${d.by}.`;
  return '';
}
async function transaction({ id }) {
  const { data: t } = await api('GET', `/transactions/${id}`);
  if (['queued', 'processing', 'retrying'].includes(t.status)) timer = setTimeout(() => go('transaction', { id }, true), 1500);
  return [
    card(null, table(['Customer', '#Amount', 'Status', '#Attempts', 'Finance number', 'Submitted by'],
      [[t.mapped_payload.customer_name, money(t.mapped_payload), status(t.status), String(t.attempts), t.destination_id ?? 'None yet', t.submitted_by_name ?? 'External system']]),
    t.last_error && el('p', { className: 'error' }, t.last_error),
    t.status === 'failed' && can('retry') && el('div', { className: 'actions' }, action('Retry now', async () => { await api('POST', `/transactions/${id}/retry`); go('transaction', { id }); }))),
    el('div', { className: 'two' },
      card('What happened', el('ol', { className: 'timeline' }, t.logs.map((l) => el('li', { className: l.event }, el('b', {}, label(l.event)), el('div', {}, describe(l)), el('div', { className: 'muted' }, when(l.created_at)))))),
      el('div', {},
        t.approvals.length > 0 && card('Approvals', table(['Step', 'Status', 'Decided by'], t.approvals.map((a) => [a.approver_role, status(a.status), a.reviewer ?? '']))),
        card('Data', el('h2', {}, 'Received'), el('pre', {}, JSON.stringify(t.source_payload, null, 2)), el('h2', {}, `Sent (mapping version ${t.mapping_version})`), el('pre', {}, JSON.stringify(t.mapped_payload, null, 2))))),
  ];
}

async function approvals() {
  const { data } = await api('GET', '/approvals');
  if (!can('approve')) return [card(null, el('p', {}, 'Only managers and directors approve invoices. Sign in as one of them to continue.'))];
  if (!data.length) return [card(null, el('p', { className: 'muted' }, 'Nothing is waiting for you.'))];
  return data.map((a) => {
    const comment = el('input', { maxLength: 500 });
    const decide = (result) => async () => { await api('POST', `/approvals/${a.id}/${result}`, { comment: comment.value }); go('approvals'); };
    return card(null, el('h2', {}, open(a.transaction_id, a.reference)), el('p', {}, `${a.mapped_payload.customer_name}, ${money(a.mapped_payload)}`),
      el('label', {}, 'Comment (required to reject)', comment), el('div', { className: 'actions' }, action('Approve', decide('approve')), action('Reject', decide('reject'), 'danger')));
  });
}

async function integrations() {
  const { data } = await api('GET', '/integrations');
  return data.map((i) => card(i.name,
    table(['From', 'To', 'Destination address', 'Mapping', 'Status'], [[i.source_type, i.destination_type, i.destination_url, `Version ${i.mapping_version}`, status(i.status)]]),
    el('div', { className: 'actions' },
      el('button', { className: 'plain', onclick: () => go('mapping', { id: i.id, name: i.name }) }, 'Field mapping'),
      can('configure') && [
        action('Test connection', async () => { const r = (await api('POST', `/integrations/${i.id}/test`)).data; if (!r.ok) throw new Error(`Failed (HTTP ${r.http_status}).`); return 'Connection works.'; }, 'plain'),
        action(i.status === 'active' ? 'Disable' : 'Enable', async () => { await api('PUT', `/integrations/${i.id}/status`, { status: i.status === 'active' ? 'disabled' : 'active' }); go('integrations'); }, i.status === 'active' ? 'danger' : 'plain'),
      ].flat())));
}

async function mapping({ id }) {
  const { data } = await api('GET', `/integrations/${id}/mapping`);
  const locked = !can('configure');
  const options = (values, chosen) => values.map((v) => el('option', { value: v, selected: v === (chosen ?? '') }, v || 'None'));
  const body = el('tbody');
  const add = (f = { source_field: '', destination_field: '', data_type: 'string', required: 1 }) => {
    const input = (name, text) => el('input', { name, value: f[name] ?? '', disabled: locked, 'aria-label': text });
    const row = el('tr', {}, [
      input('source_field', 'Source field'), input('destination_field', 'Destination field'),
      el('select', { name: 'data_type', disabled: locked, 'aria-label': 'Type' }, options(['string', 'money', 'date', 'integer'], f.data_type)),
      el('input', { type: 'checkbox', name: 'required', checked: Boolean(f.required), disabled: locked, 'aria-label': 'Required' }), input('default_value', 'Default'),
      el('select', { name: 'transformation', disabled: locked, 'aria-label': 'Change text' }, options(['', 'trim', 'uppercase', 'lowercase'], f.transformation)),
      !locked && el('button', { className: 'link', type: 'button', onclick: () => row.remove() }, 'Remove'),
    ].map((c) => el('td', {}, c || '')));
    body.append(row);
  };
  data.fields.forEach(add);
  const save = async () => {
    const fields = [...body.rows].map((row) => Object.fromEntries([...row.querySelectorAll('[name]')].map((i) => [i.name, i.type === 'checkbox' ? i.checked : i.value.trim()])));
    await api('PUT', `/integrations/${id}/mapping`, { fields });
    go('mapping', { id });
  };
  return [
    card(`Version ${data.version}`, el('div', { className: 'scroll' }, el('table', {}, el('thead', {}, el('tr', {}, ['Source field', 'Destination field', 'Type', 'Required', 'Default', 'Change text', ''].map((h) => el('th', {}, h)))), body)),
      !locked && el('div', { className: 'actions' }, el('button', { className: 'plain', onclick: () => add() }, 'Add field'), action('Save as new version', save)),
      el('p', { className: 'muted' }, 'Saving never changes an old version, so past transactions still show the mapping they used.')),
    card('Version history', table(['Version', 'Status', 'Created'], data.history.map((h) => [String(h.version), status(h.status), when(h.created_at)]))),
  ];
}

async function audit({ page = 1 }) {
  const result = await api('GET', `/audit-logs?page=${page}`);
  return [card(null, table(['Time', 'User', 'Action', 'Details'], result.data.map((a) => [when(a.created_at), a.user ?? 'System', a.action, el('pre', {}, JSON.stringify(a.changes, null, 1))])), pager(page, result.has_more, 'audit', {}))];
}

async function demo() {
  const [{ data: finance }, { data: list }] = await Promise.all([api('GET', '/demo/destination'), api('GET', '/integrations')]);
  const modes = { normal: 'Working normally', error: 'Down: returns HTTP 500', save_then_error: 'Saves the invoice, then returns HTTP 500', refuse: 'Refuses the invoice: returns HTTP 400' };
  const number = el('input', { value: `INV-2026-${String(Math.floor(Math.random() * 9000) + 1000)}` });
  const amount = el('input', { value: '12,500.00' });
  const message = el('p', { role: 'status' });
  return [
    el('div', { className: 'two' },
      card('1. Choose how the finance system behaves', el('fieldset', {}, el('legend', {}, 'Simulated finance system'), Object.entries(modes).map(([mode, text]) =>
        el('label', { className: 'choice' }, el('input', { type: 'radio', name: 'mode', checked: mode === finance.mode, onchange: async () => {
          try { await api('PUT', '/demo/destination', { mode }); message.className = 'done'; message.textContent = `Finance system: ${text.toLowerCase()}.`; }
          catch (error) { message.className = 'error'; message.textContent = error.message; }
        } }), text))), message),
      card('2. Send an invoice from the ERP', el('label', {}, 'Invoice number', number), el('label', {}, 'Amount (RM)', amount),
        el('p', { className: 'muted' }, 'Above RM 10,000 it needs a manager, then a director.'),
        el('div', { className: 'actions' }, action('Send invoice', async () => {
          const { data } = await api('POST', `/integrations/${list[0].id}/sync`, { invoiceNo: number.value, customer: { name: 'ABC Technology Sdn Bhd' }, totalAmount: amount.value, invoiceDate: '2026-11-05' });
          if (data.duplicate) return 'Already received. No second transaction was made.';
          go('transaction', { id: data.id });
        })))),
    card('Invoices inside the finance system', table(['Finance number', 'Invoice', '#Amount'], finance.invoices.map((i) => [i.id, i.invoice_number, i.amount]), 'None yet.')),
  ];
}

// ---------- layout ----------
const PAGES = {
  dashboard: ['Dashboard', dashboard, 'view'], transactions: ['Transactions', transactions, 'view'], approvals: ['Approvals', approvals, 'view'],
  integrations: ['Integrations', integrations, 'view'], audit: ['Audit log', audit, 'audit'], demo: ['Failure demo', demo, 'configure'],
  transaction: ['Transaction', transaction, null, 'transactions'], mapping: ['Field mapping', mapping, null, 'integrations'],
};
let current = 0;
async function go(name, params = {}, quiet = false) {
  clearTimeout(timer);
  const visit = ++current;
  const [title, render, , parent] = PAGES[name];
  document.querySelectorAll('nav button').forEach((b) => (b.dataset.page === (parent ?? name) ? b.setAttribute('aria-current', 'page') : b.removeAttribute('aria-current')));
  if (!quiet) main.replaceChildren(el('h1', {}, title), el('p', { className: 'muted' }, 'Loading…'));
  let content;
  try { content = await render(params); }
  catch (error) { content = [el('p', { className: 'error' }, error.message)]; }
  if (visit === current && user) main.replaceChildren(el('h1', {}, title), ...content.filter(Boolean)); // ignore a slow, older page
}
function showApp() {
  main = el('main');
  root.replaceChildren(el('div', { className: 'shell' },
    el('aside', {}, el('div', { className: 'brand' }, 'Nexus'),
      el('nav', { 'aria-label': 'Main' }, Object.entries(PAGES).filter(([, p]) => p[2] && can(p[2])).map(([name, [title]]) => el('button', { type: 'button', 'data-page': name, onclick: () => go(name) }, title))),
      el('div', { className: 'person' }, el('div', {}, user.name), el('div', {}, user.organization), el('button', { className: 'link', onclick: async () => { clearTimeout(timer); current++; await api('POST', '/auth/logout').catch(() => {}); user = null; showLogin(); } }, 'Sign out'))),
    main));
  go('dashboard');
}
function showLogin(note = '') {
  clearTimeout(timer);
  const email = el('select', {}, ['admin', 'manager', 'director', 'viewer'].map((r) => `${r}@demo.test`).concat('admin@other.test').map((e) => el('option', {}, e)));
  const password = el('input', { type: 'password', value: 'demo-password', autocomplete: 'off' });
  const error = el('p', { className: 'error', role: 'status' }, note);
  root.replaceChildren(el('div', { className: 'login' }, el('h1', {}, 'Nexus Integration Hub'), el('p', {}, 'Demo accounts share one password, already filled in.'),
    el('form', { className: 'card', onsubmit: async (event) => {
      event.preventDefault();
      try { user = (await api('POST', '/auth/login', { email: email.value, password: password.value })).data; showApp(); }
      catch (e) { error.textContent = e.message; }
    } }, el('label', {}, 'Account', email), el('label', {}, 'Password', password), el('button', {}, 'Sign in'), error)));
}
try { user = (await api('GET', '/me')).data; showApp(); } catch { showLogin(); }
