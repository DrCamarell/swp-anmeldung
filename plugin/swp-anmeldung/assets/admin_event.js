/* SWP Anmeldung – event editor: repeatable rows (add, remove, reorder), copy fields. */
(function () {
  'use strict';
  var counter = 1000;

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t.classList.contains('swpa-consents-tpl')) {
      var used = parseInt(t.getAttribute('data-used') || '0', 10);
      if (!window.confirm('Alle Zustimmungen dieses Events durch die der Vorlage ersetzen?'
          + (used ? ' Es gibt schon ' + used + ' Anmeldungen: deren bisherige Zustimmungen bleiben gespeichert, '
          + 'erscheinen aber nur noch, wenn der Schlüssel in der Vorlage gleich ist.' : '')
          + ' Ungespeicherte Änderungen auf dieser Seite gehen verloren.')) ev.preventDefault();
      return;
    }
    if (t.classList.contains('swpa-items-tpl')) {
      if (!window.confirm('Alle Positionen dieses Events durch die der Vorlage ersetzen? Ungespeicherte Änderungen auf dieser Seite gehen verloren.')) ev.preventDefault();
      return;
    }
    if (t.classList.contains('swpa-evdelete-btn')) {
      var regs = parseInt(t.getAttribute('data-regs') || '0', 10), inv = parseInt(t.getAttribute('data-inv') || '0', 10);
      var word = t.getAttribute('data-slug');
      var typed = window.prompt('Event „' + t.getAttribute('data-title') + '“ endgültig löschen?'
          + (regs ? ' Dabei werden auch ' + regs + ' Anmeldungen gelöscht' + (inv ? ', davon ' + inv + ' mit Rechnung' : '') + '.' : '')
          + ' Das lässt sich nicht rückgängig machen.\n\nZum Bestätigen den Kurznamen eintippen: ' + word);
      if (typed === null || typed.trim() !== word) {
        ev.preventDefault();
        if (typed !== null) window.alert('Der Kurzname stimmt nicht – nichts gelöscht.');
        return;
      }
      t.form.querySelector('input[name="confirm"]').value = typed.trim();
      return;
    }
    if (t.classList.contains('swpa-mode') && t.getAttribute('data-mode') === 'test') {
      if (!window.confirm('Testmodus einschalten? Nur eingeloggte Admins sehen dann das Formular; ihre Anmeldungen werden als TESTLAUF markiert (eigene Rechnungsnummern TEST-…). Besucher*innen sehen den normalen Stand nach Anmeldezeitraum.')) ev.preventDefault();
    }
    if (t.classList.contains('swpa-deltests')) {
      if (!window.confirm(t.getAttribute('data-n') + ' Testanmeldungen endgültig löschen?')) ev.preventDefault();
    }
    if (t.classList.contains('swpa-mode') && t.getAttribute('data-mode') === 'open') {
      if (!window.confirm('Anmeldung jetzt öffnen, unabhängig vom Anmeldezeitraum? Das Formular ist dann für alle sichtbar.')) ev.preventDefault();
      return;
    }
    if (t.classList.contains('swpa-purge-btn')) {
      if (!window.confirm('Anmeldedaten dieses Events endgültig löschen? Das lässt sich nicht rückgängig machen.')) ev.preventDefault();
      return;
    }
    if (t.classList.contains('swpa-copy')) {
      t.select();
      return;
    }
    if (t.classList.contains('swpa-add')) {
      var id = t.getAttribute('data-rep');
      var tpl = document.getElementById('swpa-tpl-' + id);
      var body = document.querySelector('#swpa-rep-' + id + ' tbody');
      if (!tpl || !body) return;
      var html = tpl.innerHTML.replace(/__i__/g, 'n' + (counter++));
      body.insertAdjacentHTML('beforeend', html);
      var first = body.lastElementChild.querySelector('input[type=text], textarea');
      if (first) first.focus();
      return;
    }
    var row = t.closest && t.closest('.swpa-rep tbody tr');
    if (!row) return;
    if (t.classList.contains('swpa-del')) {
      var n = parseInt(row.getAttribute('data-count') || '0', 10);
      if (n > 0 && !window.confirm('Diese Zeile wurde schon ' + n + '× gebucht bzw. gewählt. Wirklich entfernen? '
          + 'Die Anmeldungen bleiben erhalten, die Position fehlt dann aber in Auswertung, Rechnung und Formular.')) return;
      row.parentNode.removeChild(row);
    } else if (t.classList.contains('swpa-up') && row.previousElementSibling) {
      row.parentNode.insertBefore(row, row.previousElementSibling);
    } else if (t.classList.contains('swpa-down') && row.nextElementSibling) {
      row.parentNode.insertBefore(row.nextElementSibling, row);
    }
  });

  // warn when answer lines of an already used question are removed
  document.addEventListener('focusin', function (ev) {
    if (ev.target.classList && ev.target.classList.contains('swpa-opts') && !ev.target.dataset.orig) {
      ev.target.dataset.orig = ev.target.value;
    }
  });
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t.classList || !t.classList.contains('swpa-opts')) return;
    var row = t.closest('tr');
    var used = parseInt((row && row.getAttribute('data-count')) || '0', 10);
    var lines = function (s) { return s.split(/\r?\n/).filter(function (l) { return l.trim() !== ''; }).length; };
    if (used > 0 && t.dataset.orig && lines(t.value) < lines(t.dataset.orig)) {
      window.alert('Achtung: Für diese Frage gibt es schon Antworten. Eine gelöschte Antwortzeile fällt aus der Auswertung. '
        + 'Texte ändern oder umsortieren ist dagegen unproblematisch.');
    }
  });
})();

/* media picker for the shirt mockups (event editor) */
document.querySelectorAll('.swpa-ev .swpa-media').forEach(function (box) {
  var input = box.querySelector('input'), img = box.querySelector('img');
  box.querySelector('.swpa-media-pick').addEventListener('click', function () {
    if (!window.wp || !wp.media) return;
    var frame = wp.media({ title: 'Bild wählen', library: { type: 'image' }, multiple: false });
    frame.on('select', function () {
      var a = frame.state().get('selection').first().toJSON();
      input.value = a.id;
      img.src = (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url);
      img.style.display = '';
    });
    frame.open();
  });
  box.querySelector('.swpa-media-clear').addEventListener('click', function () { input.value = '0'; img.style.display = 'none'; });
});
