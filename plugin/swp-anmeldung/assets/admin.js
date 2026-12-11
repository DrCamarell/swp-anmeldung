/* SWP Anmeldung – backend: toggle paid / check-in without reload, select all rows, confirm deletion,
   sort the ticket list by any column (kept in the URL as orderby/order), count of selected rows. */
(function () {
  document.addEventListener('click', function (e) {
    var a = e.target.closest('.swpa-toggle');
    if (!a || !window.fetch || !window.SWPA) return;
    e.preventDefault();
    var on = a.classList.contains('is-on') ? 0 : 1;
    var body = new URLSearchParams({ action: 'swpa_toggle', id: a.dataset.id, flag: a.dataset.flag, on: on, _wpnonce: a.dataset.nonce });
    a.style.opacity = '.5';
    fetch(SWPA.ajax, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        a.style.opacity = '';
        if (!j.success) { window.location = a.href; return; }
        a.classList.toggle('is-on', !!on);
        a.textContent = on ? '✔ ja' : '✘ nein';
        var td = a.closest('td[data-sort]');
        if (td) td.dataset.sort = on;
      })
      .catch(function () { window.location = a.href; });
  });
  // confirm before deleting registrations for good
  document.addEventListener('click', function (e) {
    var b = e.target.closest('.swpa-delete, .swpa-bulk-go');
    if (!b) return;
    var msg = '';
    if (b.classList.contains('swpa-delete')) {
      msg = 'Diese Anmeldung endgültig löschen? Das lässt sich nicht rückgängig machen.'
        + (b.dataset.invoice ? ' Die Rechnungsnummer ' + b.dataset.invoice + ' wird nicht neu vergeben.' : '');
    } else {
      var f = b.closest('form'), sel = f && f.querySelector('select[name="bulk"]');
      if (!sel || sel.value !== 'delete') return;
      var n = f.querySelectorAll('input[name="ids[]"]:checked').length;
      msg = n + ' markierte Anmeldung(en) endgültig löschen? Das lässt sich nicht rückgängig machen. Rechnungsnummern werden nicht neu vergeben.';
    }
    if (!window.confirm(msg)) e.preventDefault();
  });
  document.addEventListener('change', function (e) {
    if (e.target.classList.contains('swpa-all')) {
      var t = e.target.closest('table');
      t.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
    }
    if (e.target.classList.contains('swpa-all') || e.target.name === 'ids[]') updateSelCount();
  });

  function updateSelCount() {
    document.querySelectorAll('.swpa-selcount').forEach(function (s) {
      var f = s.closest('form');
      s.textContent = (f ? f.querySelectorAll('input[name="ids[]"]:checked').length : 0) + ' markiert';
    });
  }

  /* ---------- ticket list: client-side sorting ---------- */
  var coll = window.Intl && Intl.Collator ? new Intl.Collator('de', { numeric: true, sensitivity: 'base' }) : null;
  function cmpStr(a, b) { return coll ? coll.compare(a, b) : a.localeCompare(b, 'de'); }

  function sortTable(table, col, order) {
    var th = table.querySelector('th.swpa-sort[data-col="' + col + '"]');
    var tbody = table.tBodies[0];
    if (!th || !tbody) return;
    var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
    var num = th.dataset.type === 'num', dir = order === 'desc' ? -1 : 1;
    var rows = Array.prototype.filter.call(tbody.rows, function (r) { return r.cells.length > idx && r.cells[idx].hasAttribute('data-sort'); });
    var keyed = rows.map(function (r, i) {
      var v = r.cells[idx].getAttribute('data-sort');
      return { r: r, i: i, v: num ? (parseFloat(v) || 0) : v };
    });
    keyed.sort(function (a, b) {
      if (!num && (a.v === '') !== (b.v === '')) return a.v === '' ? 1 : -1; // empty values always last
      var c = (num ? a.v - b.v : cmpStr(a.v, b.v)) * dir;
      return c || a.i - b.i;
    });
    keyed.forEach(function (k) { tbody.appendChild(k.r); });
    table.querySelectorAll('th.swpa-sort').forEach(function (h) {
      var on = h === th;
      h.classList.toggle('sorted', on);
      h.setAttribute('aria-sort', on ? (order === 'desc' ? 'descending' : 'ascending') : 'none');
      var ind = h.querySelector('.swpa-ind');
      if (ind) ind.textContent = on ? (order === 'desc' ? ' ▼' : ' ▲') : '';
    });
    table.dataset.orderby = col;
    table.dataset.order = order;
  }

  /* keep the sort in the URL, the filter form, the reset link and the bulk form's referer */
  function rememberSort(col, order) {
    var u = new URL(window.location.href);
    u.searchParams.set('orderby', col);
    u.searchParams.set('order', order);
    u.searchParams.delete('swpa_msg');
    u.searchParams.delete('swpa_err');
    if (window.history && history.replaceState) history.replaceState(null, '', u.toString());
    document.querySelectorAll('.swpa-filters input[name="orderby"]').forEach(function (i) { i.value = col; });
    document.querySelectorAll('.swpa-filters input[name="order"]').forEach(function (i) { i.value = order; });
    document.querySelectorAll('a.swpa-reset').forEach(function (a) {
      var r = new URL(a.href, window.location.href);
      r.searchParams.set('orderby', col);
      r.searchParams.set('order', order);
      a.href = r.toString();
    });
    document.querySelectorAll('input[name="_wp_http_referer"]').forEach(function (i) { i.value = u.pathname + u.search; });
  }

  function onSortClick(th) {
    var table = th.closest('table');
    var col = th.dataset.col;
    var order = table.dataset.orderby === col && table.dataset.order === 'asc' ? 'desc' : 'asc';
    sortTable(table, col, order);
    rememberSort(col, order);
  }
  document.addEventListener('click', function (e) {
    var th = e.target.closest('th.swpa-sort');
    if (th && !e.target.closest('a, input')) onSortClick(th);
  });
  document.addEventListener('keydown', function (e) {
    var th = e.target.closest && e.target.closest('th.swpa-sort');
    if (th && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); onSortClick(th); }
  });

  function init() {
    document.querySelectorAll('table.swpa-table').forEach(function (t) {
      if (t.dataset.orderby) sortTable(t, t.dataset.orderby, t.dataset.order === 'desc' ? 'desc' : 'asc');
    });
    updateSelCount();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
