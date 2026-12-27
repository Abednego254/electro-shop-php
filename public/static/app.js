'use strict';

/* ---------- tiny helpers ---------- */

// Every value interpolated into h`...` is HTML-escaped unless it was built by h`...` or raw().
class Safe { constructor(s) { this.s = s; } }
const raw = (s) => new Safe(s);
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const part = (v) => (v instanceof Safe ? v.s : Array.isArray(v) ? v.map(part).join('') : esc(v));
const h = (strings, ...vals) => new Safe(strings.reduce((out, s, i) => out + s + (i < vals.length ? part(vals[i]) : ''), ''));

const $ = (sel, root = document) => root.querySelector(sel);
const kesNum = (n) => Number(n || 0).toLocaleString('en-KE', { maximumFractionDigits: 0 });
const kes = (n) => 'KES ' + kesNum(n);
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-KE', { dateStyle: 'medium', timeStyle: 'short' }) : '');
const isoDay = (offset = 0) => { const d = new Date(); d.setDate(d.getDate() - offset); return d.toLocaleDateString('en-CA'); };

const state = {
  token: sessionStorage.getItem('token'),
  user: null,
  view: 'sale',
  cart: [],
  pay: freshPay(),
  products: [],
  lastSale: null,
  salesFilter: freshFilter(),
  range: { preset: 'today', from: isoDay(0), to: isoDay(0) },
};

function freshPay() { return { method: 'cash', mpesa_ref: '', customer_name: '', customer_phone: '' }; }
function freshFilter() { return { seller_id: '', date_from: '', date_to: '', status: '', flagged: false, q: '' }; }
const isOwner = () => state.user && state.user.role === 'owner';

function toast(message, bad = false) {
  const el = document.createElement('div');
  el.className = 'toast' + (bad ? ' bad' : '');
  el.textContent = message;
  $('#toasts').appendChild(el);
  setTimeout(() => el.remove(), 4500);
}

async function api(path, { method = 'GET', body, query } = {}) {
  const url = new URL('/api' + path, location.origin);
  for (const [k, v] of Object.entries(query || {})) if (v !== '' && v != null && v !== false) url.searchParams.set(k, v);
  const headers = {};
  if (body) headers['Content-Type'] = 'application/json';
  if (state.token) headers.Authorization = 'Bearer ' + state.token;
  const res = await fetch(url, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let data = null;
  try { data = await res.json(); } catch { /* empty body */ }
  if (res.status === 401 && path !== '/auth/login') {
    logout();
    throw new Error((data && data.error) || 'Please log in');
  }
  if (!res.ok) throw new Error((data && data.error) || `Something went wrong (${res.status})`);
  return data;
}

function logout() {
  sessionStorage.removeItem('token');
  Object.assign(state, { token: null, user: null, cart: [], pay: freshPay(), lastSale: null, salesFilter: freshFilter() });
  render();
}

/* ---------- forms in dialogs ---------- */

function fieldHtml(f) {
  if (f.type === 'checkbox') {
    return h`<label class="check"><input type="checkbox" name="${f.name}" ${f.value ? raw('checked') : ''}>${f.label}</label>`;
  }
  if (f.type === 'select') {
    return h`<label>${f.label}<select name="${f.name}">${f.options.map((o) => h`<option value="${o.value}" ${String(o.value) === String(f.value) ? raw('selected') : ''}>${o.label}</option>`)}</select></label>`;
  }
  return h`<label>${f.label}<input name="${f.name}" type="${f.type || 'text'}" value="${f.value ?? ''}" placeholder="${f.placeholder || ''}" autocomplete="off" ${f.required ? raw('required') : ''} ${f.min != null ? raw(`min="${Number(f.min)}"`) : ''}></label>`;
}

function openForm({ title, note, fields, submit = 'Save', onSubmit }) {
  const dlg = document.createElement('dialog');
  dlg.innerHTML = h`<form class="form">
    <h3>${title}</h3>
    ${note ? h`<p class="muted small">${note}</p>` : ''}
    ${fields.map(fieldHtml)}
    <p class="error" hidden></p>
    <div class="actions"><button type="button" class="ghost" data-cancel>Cancel</button><button class="primary">${submit}</button></div>
  </form>`.s;
  document.body.appendChild(dlg);
  const form = $('form', dlg);
  const errorBox = $('.error', dlg);
  dlg.addEventListener('close', () => dlg.remove());
  $('[data-cancel]', dlg).onclick = () => dlg.close();
  form.onsubmit = async (e) => {
    e.preventDefault();
    const values = {};
    for (const f of fields) {
      const el = form.elements[f.name];
      values[f.name] = f.type === 'checkbox' ? el.checked : el.value;
    }
    errorBox.hidden = true;
    try {
      await onSubmit(values);
      dlg.close();
    } catch (err) {
      errorBox.textContent = err.message;
      errorBox.hidden = false;
    }
  };
  dlg.showModal();
  const first = $('input, select', form);
  if (first) first.focus();
}

function openInfo(title, content, wide = true) {
  const dlg = document.createElement('dialog');
  if (wide) dlg.className = 'wide';
  dlg.innerHTML = h`<div class="form"><h3>${title}</h3>${content}<div class="actions"><button class="ghost" data-close>Close</button></div></div>`.s;
  document.body.appendChild(dlg);
  dlg.addEventListener('close', () => dlg.remove());
  $('[data-close]', dlg).onclick = () => dlg.close();
  dlg.showModal();
}

/* ---------- shell ---------- */

const TABS = {
  owner: [['dashboard', 'Dashboard'], ['sale', 'New sale'], ['sales', 'Sales'], ['stock', 'Stock'], ['staff', 'Staff'], ['audit', 'Audit log']],
  employee: [['sale', 'New sale'], ['sales', 'My sales'], ['stock', 'Price list']],
};

function go(view) {
  state.view = view;
  state.lastSale = null;
  render();
}

function render() {
  const app = $('#app');
  if (!state.user) return renderLogin();
  app.innerHTML = h`
    <header class="topbar no-print">
      <div class="brand">Electro Shop<span>sales and stock</span></div>
      <div class="who"><span>${state.user.full_name} (${state.user.role})</span><button class="ghost" id="logout">Log out</button></div>
    </header>
    <nav class="tabs">${TABS[state.user.role].map(([key, label]) => h`<button data-view="${key}" ${state.view === key ? raw('aria-current="page"') : ''}>${label}</button>`)}</nav>
    <main id="view"></main>`.s;
  $('#logout').onclick = logout;
  $('nav.tabs').onclick = (e) => { const b = e.target.closest('[data-view]'); if (b) go(b.dataset.view); };
  loadView();
}

async function loadView() {
  try {
    await VIEWS[state.view]();
  } catch (err) {
    const view = $('#view');
    if (state.user && view) view.innerHTML = h`<div class="error">${err.message}</div>`.s;
  }
}

function renderLogin() {
  $('#app').innerHTML = h`<div class="login">
    <h1>Electro Shop</h1>
    <p class="muted">Sign in to record sales and manage stock.</p>
    <form id="login">
      <label>Username<input name="username" autocomplete="username" required autofocus></label>
      <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
      <p class="error" hidden></p>
      <button class="primary">Sign in</button>
    </form>
    <p class="muted small" style="margin-top:1rem">Demo accounts: owner / owner123, brian / brian123, faith / faith123</p>
  </div>`.s;
  $('#login').onsubmit = async (e) => {
    e.preventDefault();
    const form = e.target;
    const box = $('.error', form);
    box.hidden = true;
    try {
      const data = await api('/auth/login', { method: 'POST', body: { username: form.username.value, password: form.password.value } });
      state.token = data.access_token;
      state.user = data.user;
      sessionStorage.setItem('token', data.access_token);
      state.view = isOwner() ? 'dashboard' : 'sale';
      render();
    } catch (err) {
      box.textContent = err.message;
      box.hidden = false;
    }
  };
}

/* ---------- new sale ---------- */

async function viewSale() {
  if (state.lastSale) return showReceipt();
  state.products = await api('/products');
  $('#view').innerHTML = h`<div class="pos">
    <section class="panel">
      <h2>Products</h2>
      <input id="search" type="search" placeholder="Search by name, code or category" autocomplete="off">
      <div id="plist" class="plist"></div>
    </section>
    <section class="panel"><h2>Current sale</h2><div id="cart"></div></section>
  </div>`.s;

  $('#search').oninput = drawProducts;
  $('#plist').onclick = (e) => { const b = e.target.closest('[data-add]'); if (b) addToCart(Number(b.dataset.add)); };

  const cart = $('#cart');
  cart.addEventListener('input', onCartInput);
  cart.addEventListener('change', (e) => { if (e.target.dataset.pay === 'method') { state.pay.method = e.target.value; drawCart(); } });
  cart.addEventListener('click', (e) => {
    const rm = e.target.closest('[data-remove]');
    if (rm) { state.cart.splice(Number(rm.dataset.remove), 1); drawCart(); }
    if (e.target.id === 'complete') completeSale();
  });
  drawProducts();
  drawCart();
}

function drawProducts() {
  const q = ($('#search').value || '').trim().toLowerCase();
  const list = state.products.filter((p) => !q || [p.name, p.sku, p.category].some((t) => t.toLowerCase().includes(q)));
  $('#plist').innerHTML = list.length
    ? list.map((p) => h`<button class="pitem" data-add="${p.id}" ${p.stock <= 0 ? raw('disabled') : ''}>
        <span><strong>${p.name}</strong><br><span class="meta">${p.sku} · ${p.category}</span></span>
        <span class="right"><strong>${kes(p.sell_price)}</strong><br><span class="meta">${p.stock <= 0 ? 'Out of stock' : p.stock + ' in stock'}</span></span>
      </button>`).map((x) => x.s).join('')
    : '<p class="muted">No products match.</p>';
}

function addToCart(id) {
  const p = state.products.find((x) => x.id === id);
  const inCart = state.cart.filter((l) => l.id === id).reduce((n, l) => n + Number(l.qty), 0);
  if (inCart >= p.stock) return toast(`Only ${p.stock} of ${p.name} in stock`, true);
  const existing = state.cart.find((l) => l.id === id);
  if (existing && !p.tracks_serial) {
    existing.qty = Number(existing.qty) + 1;
  } else {
    state.cart.push({ id, name: p.name, list: p.sell_price, price: String(p.sell_price), qty: 1, stock: p.stock, serial: '', reason: '', tracks: p.tracks_serial });
  }
  drawCart();
}

function drawCart() {
  const pay = state.pay;
  $('#cart').innerHTML = h`
    ${state.cart.length ? state.cart.map((l, i) => h`<div class="line" data-i="${i}">
      <div class="line-top"><strong>${l.name}</strong><button class="link danger" data-remove="${i}">Remove</button></div>
      <div class="line-grid">
        <label>Qty<input type="number" min="1" max="${l.stock}" value="${l.qty}" data-f="qty" ${l.tracks ? raw('disabled') : ''}></label>
        <label>Price each (KES)<input type="number" min="0" step="1" value="${l.price}" data-f="price"></label>
        <div class="line-total" data-total></div>
      </div>
      ${l.tracks ? h`<div class="extra"><label>Serial number<input data-f="serial" value="${l.serial}" placeholder="Type or scan the serial number" autocomplete="off"></label></div>` : ''}
      <div class="extra" data-reasonbox hidden><label>Why is the price not KES ${kesNum(l.list)}? (required)<input data-f="reason" value="${l.reason}" placeholder="e.g. regular customer, bought two" autocomplete="off"></label></div>
    </div>`) : h`<p class="muted">No items yet. Tap a product on the left.</p>`}

    <h2>Payment</h2>
    <div class="pay">
      ${[['cash', 'Cash'], ['mpesa', 'M-Pesa'], ['card', 'Card']].map(([v, label]) => h`<label><input type="radio" name="method" value="${v}" data-pay="method" ${pay.method === v ? raw('checked') : ''}>${label}</label>`)}
    </div>
    ${pay.method === 'mpesa' ? h`<label>M-Pesa transaction code (from the till SMS)<input data-pay="mpesa_ref" value="${pay.mpesa_ref}" placeholder="e.g. SLK4T9X2QA" autocomplete="off"></label>` : ''}
    <div class="row" style="margin-top:0.6rem">
      <label>Customer name (optional)<input data-pay="customer_name" value="${pay.customer_name}" autocomplete="off"></label>
      <label>Customer phone (optional)<input data-pay="customer_phone" value="${pay.customer_phone}" autocomplete="off"></label>
    </div>
    <div class="total-bar"><span>Total</span><span id="grand" class="num"></span></div>
    <p class="error" id="sale-error" hidden></p>
    <button class="primary" id="complete" style="width:100%">Complete sale</button>`.s;
  refreshCart();
}

function onCartInput(e) {
  const t = e.target;
  if (t.dataset.pay && t.dataset.pay !== 'method') { state.pay[t.dataset.pay] = t.value; return; }
  const field = t.dataset.f;
  const line = t.closest('.line');
  if (!field || !line) return;
  state.cart[line.dataset.i][field] = t.value;
  refreshCart();
}

function refreshCart() {
  let total = 0;
  document.querySelectorAll('#cart .line').forEach((el) => {
    const l = state.cart[el.dataset.i];
    const price = Number(l.price);
    const lineTotal = (Number.isFinite(price) ? price : 0) * (Number(l.qty) || 0);
    total += lineTotal;
    $('[data-total]', el).textContent = kes(lineTotal);
    $('[data-reasonbox]', el).hidden = !(l.price !== '' && price !== Number(l.list));
  });
  $('#grand').textContent = kes(total);
  $('#complete').disabled = !state.cart.length;
}

async function completeSale() {
  const button = $('#complete');
  const box = $('#sale-error');
  box.hidden = true;
  button.disabled = true;
  const body = {
    payment_method: state.pay.method,
    mpesa_ref: state.pay.mpesa_ref,
    customer_name: state.pay.customer_name,
    customer_phone: state.pay.customer_phone,
    items: state.cart.map((l) => ({ product_id: l.id, quantity: Number(l.qty), unit_price: l.price, price_reason: l.reason, serial_number: l.serial })),
  };
  try {
    state.lastSale = await api('/sales', { method: 'POST', body });
    state.cart = [];
    state.pay = freshPay();
    showReceipt();
  } catch (err) {
    box.textContent = err.message;
    box.hidden = false;
    button.disabled = false;
  }
}

function showReceipt() {
  const s = state.lastSale;
  $('#view').innerHTML = h`<div class="panel receipt">
    <p class="ok">Sale recorded</p>
    <h2>Receipt ${s.receipt_no}</h2>
    <p class="muted small">${when(s.created_at)} · served by ${s.seller}</p>
    <table><thead><tr><th>Item</th><th class="right">Qty</th><th class="right">Price</th><th class="right">Total</th></tr></thead>
    <tbody>${s.items.map((i) => h`<tr><td>${i.product_name}${i.serial_number ? h`<br><span class="muted small">Serial ${i.serial_number}</span>` : ''}</td><td class="right">${i.quantity}</td><td class="right num">${kesNum(i.unit_price)}</td><td class="right num">${kesNum(i.line_total)}</td></tr>`)}</tbody></table>
    <div class="total-bar"><span>Total</span><span class="num">${kes(s.total)}</span></div>
    <p class="small">Paid by ${s.payment_method === 'mpesa' ? 'M-Pesa (' + s.mpesa_ref + ')' : s.payment_method}</p>
    <div class="actions no-print"><button class="ghost" id="print">Print</button><button class="primary" id="again">New sale</button></div>
  </div>`.s;
  $('#print').onclick = () => window.print();
  $('#again').onclick = () => { state.lastSale = null; render(); };
}

/* ---------- sales history ---------- */

function saleBadges(s) {
  return h`${s.flagged ? h`<span class="badge warn">⚠ Price changed</span>` : ''}${s.status === 'voided' ? h`<span class="badge crit">✕ Voided</span>` : ''}`;
}

async function viewSales() {
  const f = state.salesFilter;
  const owner = isOwner();
  const [staff, sales] = await Promise.all([
    owner ? api('/staff') : Promise.resolve([]),
    api('/sales', { query: { ...f, flagged: f.flagged ? 1 : '' } }),
  ]);
  const done = sales.filter((s) => s.status === 'completed');
  const sum = done.reduce((n, s) => n + s.total, 0);

  $('#view').innerHTML = h`<div class="stack">
    <form class="panel row" id="filters">
      ${owner ? h`<label>Employee<select name="seller_id"><option value="">Everyone</option>${staff.map((u) => h`<option value="${u.id}" ${String(u.id) === String(f.seller_id) ? raw('selected') : ''}>${u.full_name}</option>`)}</select></label>` : ''}
      <label>From<input type="date" name="date_from" value="${f.date_from}"></label>
      <label>To<input type="date" name="date_to" value="${f.date_to}"></label>
      <label>Status<select name="status"><option value="">All</option><option value="completed" ${f.status === 'completed' ? raw('selected') : ''}>Completed</option><option value="voided" ${f.status === 'voided' ? raw('selected') : ''}>Voided</option></select></label>
      <label>Receipt or M-Pesa code<input name="q" value="${f.q}" autocomplete="off"></label>
      <label class="check"><input type="checkbox" name="flagged" ${f.flagged ? raw('checked') : ''}>Price changed only</label>
      <button class="primary">Apply</button>
      <button type="button" class="ghost" id="clear">Clear</button>
    </form>
    <section class="panel">
      <h2>${sales.length} ${sales.length === 1 ? 'sale' : 'sales'} · ${kes(sum)} completed</h2>
      ${sales.length ? h`<div class="table-wrap"><table>
        <thead><tr><th>Receipt</th><th>When</th>${owner ? h`<th>Sold by</th>` : ''}<th>Items</th><th>Payment</th><th class="right">Total</th><th></th></tr></thead>
        ${sales.map((s) => h`<tbody>
          <tr class="clickable ${s.status === 'voided' ? 'voided' : ''}" data-sale="${s.id}">
            <td class="nowrap"><strong>${s.receipt_no}</strong></td>
            <td class="nowrap">${when(s.created_at)}</td>
            ${owner ? h`<td>${s.seller}</td>` : ''}
            <td>${s.items.map((i) => `${i.quantity}× ${i.product_name}`).join(', ')}</td>
            <td>${s.payment_method === 'mpesa' ? 'M-Pesa' : s.payment_method}</td>
            <td class="right num amount">${kesNum(s.total)}</td>
            <td>${saleBadges(s)}</td>
          </tr>
          <tr class="detail" hidden><td colspan="${owner ? 7 : 6}">${saleDetail(s, owner)}</td></tr>
        </tbody>`)}
      </table></div>` : h`<p class="muted">No sales match these filters.</p>`}
    </section>
  </div>`.s;

  $('#filters').onsubmit = (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    state.salesFilter = { seller_id: fd.get('seller_id') || '', date_from: fd.get('date_from') || '', date_to: fd.get('date_to') || '', status: fd.get('status') || '', q: fd.get('q') || '', flagged: fd.get('flagged') === 'on' };
    viewSales().catch((err) => toast(err.message, true));
  };
  $('#clear').onclick = () => { state.salesFilter = freshFilter(); viewSales(); };
  $('#view').onclick = async (e) => {
    const voidBtn = e.target.closest('[data-void]');
    if (voidBtn) {
      const reason = prompt('Why is this sale being voided? The items go back into stock.');
      if (!reason) return;
      try {
        await api(`/sales/${voidBtn.dataset.void}/void`, { method: 'POST', body: { reason } });
        toast('Sale voided and stock returned');
        viewSales();
      } catch (err) { toast(err.message, true); }
      return;
    }
    const row = e.target.closest('tr[data-sale]');
    if (row) row.nextElementSibling.hidden = !row.nextElementSibling.hidden;
  };
}

function saleDetail(s, owner) {
  return h`<table>
    <thead><tr><th>Item</th><th>Serial</th><th class="right">Qty</th><th class="right">List price</th><th class="right">Sold at</th><th class="right">Line total</th>${owner ? h`<th class="right">Profit</th>` : ''}<th>Reason for price</th></tr></thead>
    <tbody>${s.items.map((i) => h`<tr>
      <td>${i.product_name}</td><td>${i.serial_number || ''}</td><td class="right">${i.quantity}</td>
      <td class="right num">${kesNum(i.list_price)}</td>
      <td class="right num">${kesNum(i.unit_price)}${i.price_changed ? h` <span class="badge warn">${i.unit_price < i.list_price ? '▼ lower' : '▲ higher'}</span>` : ''}</td>
      <td class="right num">${kesNum(i.line_total)}</td>
      ${owner ? h`<td class="right num">${kesNum(i.line_total - i.buy_price * i.quantity)}</td>` : ''}
      <td>${i.price_reason || ''}</td>
    </tr>`)}</tbody></table>
    <p class="small muted" style="margin-top:0.5rem">
      ${s.mpesa_ref ? h`M-Pesa code ${s.mpesa_ref}. ` : ''}${s.customer_name || s.customer_phone ? h`Customer: ${s.customer_name || ''} ${s.customer_phone || ''}. ` : ''}
      ${s.status === 'voided' ? h`Voided by ${s.voided_by} on ${when(s.voided_at)}: ${s.void_reason}.` : ''}
    </p>
    ${owner && s.status === 'completed' ? h`<button class="ghost danger" data-void="${s.id}">Void this sale</button>` : ''}`;
}

/* ---------- stock ---------- */

async function viewStock() {
  const owner = isOwner();
  const products = await api('/products', { query: { include_inactive: owner ? 1 : '' } });
  state.products = products;

  $('#view').innerHTML = h`<div class="stack"><section class="panel">
    <div class="row" style="justify-content:space-between;align-items:center;margin-bottom:0.6rem">
      <h2 style="margin:0">${owner ? 'Stock' : 'Price list'} · ${products.length} products</h2>
      ${owner ? h`<div class="row"><button class="ghost" id="ledger-all">Stock ledger</button><button class="primary" id="add-product">Add product</button></div>` : ''}
    </div>
    <div class="table-wrap"><table>
      <thead><tr><th>Code</th><th>Product</th><th>Category</th><th class="right">In stock</th>${owner ? h`<th class="right">Reorder at</th><th class="right">Buy</th><th class="right">Lowest</th>` : ''}<th class="right">Price</th>${owner ? h`<th></th>` : ''}</tr></thead>
      <tbody>${products.map((p) => h`<tr class="${p.is_active ? '' : 'voided'}">
        <td class="nowrap">${p.sku}</td>
        <td>${p.name}${p.tracks_serial ? h` <span class="badge">serial</span>` : ''}${p.is_active ? '' : h` <span class="badge crit">✕ Not sold</span>`}</td>
        <td>${p.category}</td>
        <td class="right num">${p.stock} ${p.stock <= 0 ? h`<span class="badge crit">✕ Out</span>` : p.low_stock ? h`<span class="badge warn">⚠ Low</span>` : ''}</td>
        ${owner ? h`<td class="right num">${p.reorder_level}</td><td class="right num">${kesNum(p.buy_price)}</td><td class="right num">${kesNum(p.min_price)}</td>` : ''}
        <td class="right num">${kesNum(p.sell_price)}</td>
        ${owner ? h`<td class="nowrap"><button class="link" data-act="restock" data-id="${p.id}">Add stock</button><button class="link" data-act="adjust" data-id="${p.id}">Count</button><button class="link" data-act="edit" data-id="${p.id}">Edit</button><button class="link" data-act="ledger" data-id="${p.id}">History</button></td>` : ''}
      </tr>`)}</tbody>
    </table></div></section></div>`.s;

  if (!owner) return;
  $('#add-product').onclick = addProductForm;
  $('#ledger-all').onclick = () => showLedger(null);
  $('#view').onclick = (e) => {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const p = products.find((x) => x.id === Number(b.dataset.id));
    ({ restock: () => restockForm(p, viewStock), adjust: () => adjustForm(p), edit: () => editProductForm(p), ledger: () => showLedger(p) })[b.dataset.act]();
  };
}

function restockForm(p, after) {
  openForm({
    title: `Add stock: ${p.name}`,
    note: `Currently ${p.stock} in stock. Whatever you add is recorded under your name.`,
    submit: 'Add stock',
    fields: [
      { name: 'quantity', label: 'Quantity received', type: 'number', min: 1, required: true },
      { name: 'buy_price', label: 'Buying price each (KES)', type: 'number', min: 0, value: p.buy_price },
      { name: 'note', label: 'Note (supplier, invoice number)', placeholder: 'optional' },
    ],
    onSubmit: async (v) => {
      await api(`/products/${p.id}/restock`, { method: 'POST', body: { quantity: Number(v.quantity), buy_price: v.buy_price, note: v.note } });
      toast('Stock added');
      after();
    },
  });
}

function adjustForm(p) {
  openForm({
    title: `Count stock: ${p.name}`,
    note: `The system says ${p.stock}. Enter what you actually counted and say why it differs. The correction is logged.`,
    submit: 'Correct stock',
    fields: [
      { name: 'new_stock', label: 'Counted stock', type: 'number', min: 0, required: true, value: p.stock },
      { name: 'reason', label: 'Reason', required: true, placeholder: 'e.g. damaged, stock count, found in store' },
    ],
    onSubmit: async (v) => {
      await api(`/products/${p.id}/adjust`, { method: 'POST', body: { new_stock: Number(v.new_stock), reason: v.reason } });
      toast('Stock corrected');
      viewStock();
    },
  });
}

function productFields(p = {}) {
  return [
    { name: 'name', label: 'Product name', required: true, value: p.name },
    { name: 'category', label: 'Category', value: p.category },
    { name: 'buy_price', label: 'Buying price (KES)', type: 'number', min: 0, required: true, value: p.buy_price },
    { name: 'sell_price', label: 'Selling price (KES)', type: 'number', min: 0, required: true, value: p.sell_price },
    { name: 'min_price', label: 'Lowest price an employee may sell at (KES)', type: 'number', min: 0, required: true, value: p.min_price },
    { name: 'reorder_level', label: 'Warn me when stock is at or below', type: 'number', min: 0, value: p.reorder_level ?? 3 },
    { name: 'warranty_months', label: 'Warranty (months)', type: 'number', min: 0, value: p.warranty_months ?? 0 },
    { name: 'tracks_serial', label: 'Record a serial number for every unit sold', type: 'checkbox', value: p.tracks_serial },
  ];
}

const toBody = (v, extra = {}) => ({ ...v, buy_price: Number(v.buy_price), sell_price: Number(v.sell_price), min_price: Number(v.min_price), reorder_level: Number(v.reorder_level), warranty_months: Number(v.warranty_months), ...extra });

function addProductForm() {
  openForm({
    title: 'Add product',
    submit: 'Add product',
    fields: [{ name: 'sku', label: 'Product code', required: true }, ...productFields(), { name: 'stock', label: 'Opening stock', type: 'number', min: 0, value: 0 }],
    onSubmit: async (v) => {
      await api('/products', { method: 'POST', body: toBody(v, { stock: Number(v.stock) }) });
      toast('Product added');
      viewStock();
    },
  });
}

function editProductForm(p) {
  openForm({
    title: `Edit ${p.name}`,
    note: 'Every price change is written to the audit log with the old and new value.',
    fields: [...productFields(p), { name: 'is_active', label: 'Still on sale', type: 'checkbox', value: p.is_active }],
    onSubmit: async (v) => {
      await api(`/products/${p.id}`, { method: 'PUT', body: toBody(v) });
      toast('Product updated');
      viewStock();
    },
  });
}

async function showLedger(p) {
  try {
    const rows = await api('/products/movements', { query: { product_id: p ? p.id : '' } });
    openInfo(p ? `Stock history: ${p.name}` : 'Stock ledger (latest 300)', h`<div class="table-wrap"><table>
      <thead><tr><th>When</th>${p ? '' : h`<th>Product</th>`}<th class="right">Change</th><th class="right">Balance</th><th>Why</th><th>Reference</th><th>By</th><th>Note</th></tr></thead>
      <tbody>${rows.map((m) => h`<tr><td class="nowrap">${when(m.created_at)}</td>${p ? '' : h`<td>${m.product}</td>`}<td class="right num">${m.change > 0 ? '+' : ''}${m.change}</td><td class="right num">${m.balance_after}</td><td>${m.reason}</td><td>${m.reference || ''}</td><td>${m.user}</td><td>${m.note || ''}</td></tr>`)}</tbody>
    </table></div>`);
  } catch (err) { toast(err.message, true); }
}

/* ---------- owner dashboard ---------- */

function setRange(preset) {
  const map = { today: [0, 0], week: [6, 0], month: [29, 0] };
  if (map[preset]) state.range = { preset, from: isoDay(map[preset][0]), to: isoDay(map[preset][1]) };
}

async function viewDashboard() {
  const r = state.range;
  const s = await api('/reports/summary', { query: { date_from: r.from, date_to: r.to } });
  const maxRev = Math.max(1, ...s.by_employee.map((e) => e.revenue));
  const margin = s.revenue ? Math.round((s.profit / s.revenue) * 100) : 0;

  $('#view').innerHTML = h`<div class="stack">
    <div class="panel row">
      <div class="chips" style="flex:2 1 280px">
        ${[['today', 'Today'], ['week', 'Last 7 days'], ['month', 'Last 30 days']].map(([k, l]) => h`<button class="chip" data-range="${k}" aria-pressed="${r.preset === k}">${l}</button>`)}
      </div>
      <label>From<input type="date" id="r-from" value="${r.from}"></label>
      <label>To<input type="date" id="r-to" value="${r.to}"></label>
    </div>

    <div class="tiles">
      <div class="tile lead"><div class="label">Revenue</div><div class="value num">${kes(s.revenue)}</div><div class="sub">${s.sales_count} ${s.sales_count === 1 ? 'sale' : 'sales'}${s.voided_count ? ` · ${s.voided_count} voided` : ''}</div></div>
      <div class="tile"><div class="label">Profit</div><div class="value num">${kes(s.profit)}</div><div class="sub">${margin}% of revenue</div></div>
      <div class="tile"><div class="label">Discounts given</div><div class="value num">${kes(s.discount_given)}</div><div class="sub">${s.flagged_count} ${s.flagged_count === 1 ? 'sale' : 'sales'} with a changed price${s.price_increase ? ` · ${kes(s.price_increase)} charged above list` : ''}</div></div>
      <div class="tile"><div class="label">Low or out of stock</div><div class="value num">${s.low_stock.length}</div><div class="sub">${s.low_stock.length ? 'See the list below' : 'All stocked up'}</div></div>
    </div>

    <section class="panel">
      <div class="row" style="justify-content:space-between;align-items:center"><h2 style="margin:0">Who sold what</h2>${s.flagged_count ? h`<button class="ghost" id="review-flagged">Review ${s.flagged_count} changed-price ${s.flagged_count === 1 ? 'sale' : 'sales'}</button>` : ''}</div>
      ${s.by_employee.length ? h`<div class="table-wrap"><table>
        <thead><tr><th>Employee</th><th class="right">Sales</th><th>Revenue</th><th class="right">Profit</th><th class="right">Discounts given</th><th class="right">Price changed</th><th class="right">Voided</th></tr></thead>
        <tbody>${s.by_employee.map((e) => h`<tr class="clickable" data-seller="${e.seller_id}">
          <td><strong>${e.seller}</strong></td><td class="right num">${e.sales}</td>
          <td><div class="bar-cell"><div class="bar-track"><div class="bar-fill" style="width:${Math.round((e.revenue / maxRev) * 100)}%"></div></div><span class="num nowrap">${kesNum(e.revenue)}</span></div></td>
          <td class="right num">${kesNum(e.profit)}</td><td class="right num">${kesNum(e.discount_given)}</td>
          <td class="right num">${e.flagged_sales ? h`<span class="badge warn">⚠ ${e.flagged_sales}</span>` : '0'}</td>
          <td class="right num">${e.voided_sales}</td></tr>`)}</tbody></table></div><p class="muted small">Click an employee to see every sale they made in this period.</p>` : h`<p class="muted">No sales in this period.</p>`}
    </section>

    <div class="pos" style="grid-template-columns:1fr 1fr">
      <section class="panel"><h2>Best sellers</h2>${s.top_products.length ? h`<table><thead><tr><th>Product</th><th class="right">Sold</th><th class="right">Revenue</th></tr></thead><tbody>${s.top_products.map((p) => h`<tr><td>${p.name}</td><td class="right num">${p.quantity}</td><td class="right num">${kesNum(p.revenue)}</td></tr>`)}</tbody></table>` : h`<p class="muted">Nothing sold yet.</p>`}</section>
      <section class="panel"><h2>How customers paid</h2>${s.by_payment.length ? h`<table><thead><tr><th>Method</th><th class="right">Sales</th><th class="right">Amount</th></tr></thead><tbody>${s.by_payment.map((p) => h`<tr><td>${p.method === 'mpesa' ? 'M-Pesa' : p.method}</td><td class="right num">${p.sales}</td><td class="right num">${kesNum(p.revenue)}</td></tr>`)}</tbody></table>` : h`<p class="muted">Nothing sold yet.</p>`}</section>
    </div>

    ${s.low_stock.length ? h`<section class="panel"><h2>Needs restocking</h2><table><thead><tr><th>Product</th><th class="right">In stock</th><th class="right">Reorder at</th><th></th></tr></thead><tbody>${s.low_stock.map((p) => h`<tr><td>${p.name}</td><td class="right num">${p.stock <= 0 ? h`<span class="badge crit">✕ Out</span>` : h`<span class="badge warn">⚠ ${p.stock}</span>`}</td><td class="right num">${p.reorder_level}</td><td class="right"><button class="link" data-restock="${p.id}">Add stock</button></td></tr>`)}</tbody></table></section>` : ''}
  </div>`.s;

  $('#view').onclick = (e) => {
    const chip = e.target.closest('[data-range]');
    if (chip) { setRange(chip.dataset.range); return viewDashboard(); }
    const seller = e.target.closest('tr[data-seller]');
    if (seller) return openSales({ seller_id: seller.dataset.seller });
    if (e.target.id === 'review-flagged') return openSales({ flagged: true });
    const restock = e.target.closest('[data-restock]');
    if (restock) restockForm(s.low_stock.find((p) => p.id === Number(restock.dataset.restock)), viewDashboard);
  };
  const custom = () => { state.range = { preset: 'custom', from: $('#r-from').value || isoDay(0), to: $('#r-to').value || isoDay(0) }; viewDashboard().catch((err) => toast(err.message, true)); };
  $('#r-from').onchange = custom;
  $('#r-to').onchange = custom;
}

function openSales(extra) {
  state.salesFilter = { ...freshFilter(), date_from: state.range.from, date_to: state.range.to, ...extra };
  go('sales');
}

/* ---------- staff ---------- */

async function viewStaff() {
  const staff = await api('/staff');
  $('#view').innerHTML = h`<section class="panel">
    <div class="row" style="justify-content:space-between;align-items:center;margin-bottom:0.6rem"><h2 style="margin:0">Staff</h2><button class="primary" id="add-staff">Add person</button></div>
    <p class="muted small">Everyone signs in with their own account, so every sale and stock change carries a name. Disable an account when someone leaves.</p>
    <div class="table-wrap"><table><thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th></th></tr></thead>
    <tbody>${staff.map((u) => h`<tr><td><strong>${u.full_name}</strong></td><td>${u.username}</td><td>${u.role}</td>
      <td>${u.is_active ? 'Active' : h`<span class="badge crit">✕ Disabled</span>`}</td>
      <td class="nowrap"><button class="link" data-reset="${u.id}">Reset password</button><button class="link ${u.is_active ? 'danger' : ''}" data-toggle="${u.id}">${u.is_active ? 'Disable' : 'Enable'}</button></td></tr>`)}</tbody></table></div></section>`.s;

  $('#add-staff').onclick = () => openForm({
    title: 'Add person',
    submit: 'Add',
    fields: [
      { name: 'full_name', label: 'Full name', required: true },
      { name: 'username', label: 'Username', required: true },
      { name: 'password', label: 'Password (at least 6 characters)', type: 'password', required: true },
      { name: 'role', label: 'Role', type: 'select', value: 'employee', options: [{ value: 'employee', label: 'Employee' }, { value: 'owner', label: 'Owner' }] },
    ],
    onSubmit: async (v) => { await api('/staff', { method: 'POST', body: v }); toast('Person added'); viewStaff(); },
  });

  $('#view').onclick = (e) => {
    const reset = e.target.closest('[data-reset]');
    const toggle = e.target.closest('[data-toggle]');
    if (reset) {
      const u = staff.find((x) => x.id === Number(reset.dataset.reset));
      openForm({
        title: `Reset password: ${u.full_name}`,
        fields: [{ name: 'password', label: 'New password (at least 6 characters)', type: 'password', required: true }],
        onSubmit: async (v) => { await api(`/staff/${u.id}`, { method: 'PUT', body: { password: v.password } }); toast('Password changed'); },
      });
    }
    if (toggle) {
      const u = staff.find((x) => x.id === Number(toggle.dataset.toggle));
      api(`/staff/${u.id}`, { method: 'PUT', body: { is_active: !u.is_active } })
        .then(() => { toast(u.is_active ? 'Account disabled' : 'Account enabled'); viewStaff(); })
        .catch((err) => toast(err.message, true));
    }
  };
}

/* ---------- audit log ---------- */

const ACTIONS = {
  'sale.create': 'Sale recorded', 'sale.void': 'Sale voided', 'product.create': 'Product added', 'product.update': 'Product changed',
  'stock.restock': 'Stock added', 'stock.adjust': 'Stock corrected', 'staff.create': 'Person added', 'staff.update': 'Person changed',
  login: 'Signed in', 'login.failed': 'Failed sign-in',
};

function fmtVal(v) {
  if (Array.isArray(v)) return v.length ? v.map(fmtVal).join('; ') : 'none';
  if (v && typeof v === 'object') return 'from' in v && 'to' in v ? `${v.from} → ${v.to}` : '(' + fmtDetail(v) + ')';
  return v ?? '-';
}
function fmtDetail(d) {
  if (d == null) return '';
  if (typeof d !== 'object') return String(d);
  return Object.entries(d).map(([k, v]) => `${k.replace(/_/g, ' ')}: ${fmtVal(v)}`).join(' · ');
}

async function viewAudit() {
  const prefix = state.auditFilter || '';
  const rows = await api('/reports/audit', { query: { action: prefix } });
  $('#view').innerHTML = h`<section class="panel">
    <div class="row" style="justify-content:space-between;align-items:center;margin-bottom:0.6rem">
      <h2 style="margin:0">Audit log</h2>
      <label>Show<select id="audit-filter">${[['', 'Everything'], ['sale', 'Sales'], ['product', 'Product and price changes'], ['stock', 'Stock changes'], ['staff', 'Staff changes'], ['login', 'Sign-ins']].map(([v, l]) => h`<option value="${v}" ${v === prefix ? raw('selected') : ''}>${l}</option>`)}</select></label>
    </div>
    <p class="muted small">A permanent record of who did what. Nobody, including the owner, can edit or delete these lines.</p>
    <div class="table-wrap"><table><thead><tr><th>When</th><th>Who</th><th>What</th><th>Details</th></tr></thead>
    <tbody>${rows.map((r) => h`<tr><td class="nowrap">${when(r.created_at)}</td><td>${r.user || 'unknown'}</td><td>${ACTIONS[r.action] || r.action}</td><td class="small">${fmtDetail(r.detail)}</td></tr>`)}</tbody></table></div></section>`.s;
  $('#audit-filter').onchange = (e) => { state.auditFilter = e.target.value; viewAudit(); };
}

const VIEWS = { dashboard: viewDashboard, sale: viewSale, sales: viewSales, stock: viewStock, staff: viewStaff, audit: viewAudit };

/* ---------- start ---------- */

(async function boot() {
  if (state.token) {
    try {
      state.user = await api('/auth/me');
      state.view = isOwner() ? 'dashboard' : 'sale';
    } catch { state.user = null; }
  }
  render();
})();
