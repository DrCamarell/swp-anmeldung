/* SWP Anmeldung – public registration form: live total, rental rule, validation, submit via REST. */
(function () {
  'use strict';

  function money(v, lang) {
    var s = v.toFixed(2);
    if (lang === 'en') return '€' + s;
    return s.replace('.', ',') + ' €';
  }

  function init(form) {
    var lang = form.dataset.lang === 'en' ? 'en' : 'de';
    var T = function (de, en) { return lang === 'en' ? en : de; };
    var dayPrices = [];
    try { dayPrices = JSON.parse(form.dataset.dayPrices || '[]'); } catch (e) { dayPrices = []; }
    var workshopPct = form.dataset.workshopPct !== undefined ? Number(form.dataset.workshopPct) : 100;
    var codeEl = form.elements.code;
    var items = Array.prototype.slice.call(form.querySelectorAll('input[name="items[]"]'));
    var ecBox = form.querySelector('.swpa-emergency');
    var totalEl = form.querySelector('[data-total]');
    var errBox = form.querySelector('.swpa-errors');
    var btn = form.querySelector('.swpa-submit');
    var done = form.nextElementSibling && form.nextElementSibling.classList.contains('swpa-done') ? form.nextElementSibling : null;

    function update() {
      var days = {}, tourDays = {}, sum = 0;
      items.forEach(function (cb) {
        var g = cb.dataset.group, d = cb.dataset.day;
        if (cb.checked && (g === 'tournament' || g === 'workshop') && d) days[d] = true;
        if (cb.checked && g === 'tournament' && d) tourDays[d] = true;
      });
      // rental only together with a tournament on the same day
      items.forEach(function (cb) {
        if (cb.dataset.group !== 'rental') return;
        var ok = !cb.dataset.day || !!tourDays[cb.dataset.day];
        if (!ok && cb.checked) cb.checked = false;
        if (!cb.closest('.swpa-full')) cb.disabled = !ok;
        cb.closest('label').classList.toggle('swpa-off', !ok);
      });
      // emergency contact only for participants, not for spectators (disabled inputs are neither checked nor sent)
      if (ecBox) {
        var active = items.some(function (cb) { return cb.checked && (cb.dataset.group === 'tournament' || cb.dataset.group === 'workshop'); });
        ecBox.hidden = !active;
        ecBox.querySelectorAll('input').forEach(function (el) { el.disabled = !active; });
      }
      var n = Object.keys(days).length;
      if (n > 0 && dayPrices.length) {
        var ticket = Number(dayPrices[Math.min(n, dayPrices.length) - 1]) || 0;
        if (!Object.keys(tourDays).length) ticket = Math.round(ticket * workshopPct) / 100;   // workshop only
        sum += ticket;
      }
      items.forEach(function (cb) { if (cb.checked) sum += Number(cb.dataset.price) || 0; });
      items.forEach(function (cb) { cb.closest('label').classList.toggle('swpa-on', cb.checked); });
      if (totalEl) totalEl.textContent = money(sum, lang)
        + (codeEl && codeEl.value.trim() ? T(' (vor Rabatt)', ' (before discount)') : '');
    }

    // billing name follows "first last" until the user edits it
    var first = form.elements.first, last = form.elements.last, bill = form.elements.bill_name;
    var billTouched = false;
    if (bill) bill.addEventListener('input', function () { billTouched = bill.value.trim() !== ''; });
    function syncBill() {
      if (bill && !billTouched) bill.value = ((first ? first.value : '') + ' ' + (last ? last.value : '')).trim();
    }
    if (first) first.addEventListener('input', syncBill);
    if (last) last.addEventListener('input', syncBill);

    form.addEventListener('change', update);
    if (codeEl) codeEl.addEventListener('input', update);
    // clear the error marker of a field as soon as it is edited
    function unmark(ev) {
      var box = ev.target && ev.target.closest ? boxOf(ev.target) : null;
      if (box) box.classList.remove('swpa-invalid');
    }
    form.addEventListener('input', unmark);
    form.addEventListener('change', unmark);
    update();

    function collect() {
      var data = { items: [], answers: {}, consents: {} };
      Array.prototype.forEach.call(form.elements, function (el) {
        if (!el.name || el.disabled) return;
        if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) return;
        var m;
        if (el.name === 'items[]') data.items.push(el.value);
        else if ((m = el.name.match(/^(answers|consents)\[(.+)\]$/))) data[m[1]][m[2]] = el.value;
        else data[el.name] = el.value;
      });
      return data;
    }

    function boxOf(el) {
      return el.type === 'radio' ? el.closest('.swpa-question') : el.closest('label, .swpa-question');
    }

    function label(el) {
      var l = boxOf(el);
      var s = l ? l.querySelector('span') : null;
      return s ? s.textContent.replace(/\s*\*\s*$/, '').trim() : el.name;
    }

    function check() {
      var errs = [], seen = {};
      form.querySelectorAll('.swpa-invalid').forEach(function (el) { el.classList.remove('swpa-invalid'); });
      Array.prototype.forEach.call(form.elements, function (el) {
        if (!el.required || el.disabled || seen[el.name]) return;
        seen[el.name] = true;
        var bad;
        if (el.type === 'radio') bad = !form.querySelector('input[name="' + CSS.escape(el.name) + '"]:checked');
        else if (el.type === 'checkbox') bad = !el.checked;
        else bad = el.value.trim() === '';
        if (!bad && el.type === 'email') bad = !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(el.value.trim());
        if (!bad && el.name === 'hr_id') bad = !/^\d{1,8}$/.test(el.value.trim());
        if (!bad && el.name === 'ec_phone') bad = el.value.replace(/\D/g, '').length < 5;
        if (bad) {
          var box = boxOf(el);
          if (box) box.classList.add('swpa-invalid');
          if (el.type === 'checkbox' && /^consents\[/.test(el.name)) {
            errs.push(T('Bitte die Pflicht-Zustimmung bestätigen: ', 'Please confirm the required consent: ') + label(el).slice(0, 70) + '…');
          } else if (el.name === 'hr_id') {
            errs.push(T('HEMA-Ratings-ID: nur Ziffern, 000 wenn du keine hast.', 'HEMA Ratings ID: digits only, 000 if you have none.'));
          } else if (el.type === 'email') {
            errs.push(T('Bitte eine gültige E-Mail-Adresse angeben.', 'Please enter a valid e-mail address.'));
          } else {
            errs.push(T('Bitte ausfüllen: ', 'Please fill in: ') + label(el));
          }
        }
      });
      var main = items.some(function (cb) {
        return cb.checked && ['tournament', 'workshop', 'other'].indexOf(cb.dataset.group) >= 0;
      });
      if (!main) errs.unshift(T('Bitte mindestens ein Turnier, einen Workshop oder ein Besucherticket wählen.',
                                'Please choose at least one tournament, workshop or spectator ticket.'));
      return errs;
    }

    function showErrors(list) {
      errBox.innerHTML = '';
      if (!list.length) return;
      var ul = document.createElement('ul');
      list.forEach(function (m) { var li = document.createElement('li'); li.textContent = m; ul.appendChild(li); });
      errBox.appendChild(ul);
      errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var errs = check();
      if (errs.length) { showErrors(errs); return; }
      showErrors([]);
      btn.disabled = true;
      var old = btn.textContent;
      btn.textContent = T('Wird gesendet …', 'Sending …');
      var headers = { 'Content-Type': 'application/json' };
      if (form.dataset.nonce) headers['X-WP-Nonce'] = form.dataset.nonce;
      fetch(form.dataset.endpoint, { method: 'POST', headers: headers, body: JSON.stringify(collect()), credentials: 'same-origin' })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
        .then(function (res) {
          if (res && res.ok && res.preview) {
            if (done) {
              done.innerHTML = '';
              var h = document.createElement('p'); h.textContent = res.message;
              var pre = document.createElement('pre'); pre.className = 'swpa-mailpreview'; pre.textContent = res.mail;
              done.appendChild(h); done.appendChild(pre);
              done.hidden = false;
              done.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            return;
          }
          if (res && res.ok) {
            form.hidden = true;
            if (done) {
              done.textContent = res.message;
              done.hidden = false;
              done.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
          }
          var e = res && res.errors ? res.errors : null;
          var list = e ? Object.keys(e).map(function (k) { return e[k]; })
                       : [res && res.message ? res.message : T('Das hat nicht geklappt. Bitte später erneut versuchen.', 'That did not work. Please try again later.')];
          showErrors(list);
        })
        .catch(function () {
          showErrors([T('Keine Verbindung zum Server. Bitte erneut versuchen.', 'No connection to the server. Please try again.')]);
        })
        .then(function () { btn.disabled = false; btn.textContent = old; });
    });
  }

  function start() { document.querySelectorAll('form.swpa-form').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
