/* SWP Anmeldung – backend: toggle paid / check-in without reload, select all rows. */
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
  document.addEventListener('change', function (e) {
    if (!e.target.classList.contains('swpa-all')) return;
    var t = e.target.closest('table');
    t.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
  });
})();
