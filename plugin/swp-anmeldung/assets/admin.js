/* SWP Anmeldung – backend: toggle paid / check-in without reload, select all rows, confirm deletion. */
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
    if (!e.target.classList.contains('swpa-all')) return;
    var t = e.target.closest('table');
    t.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
  });
})();
