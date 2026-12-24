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
    var workshopPrice = form.dataset.workshopPrice ? Number(form.dataset.workshopPrice) : null;
    var workshopCombo = form.dataset.workshopCombo ? Number(form.dataset.workshopCombo) : null;
    var codeEl = form.elements.code;
    var items = Array.prototype.slice.call(form.querySelectorAll('input[name="items[]"]'));
    var ecBox = form.querySelector('.swpa-emergency');
    var totalEl = form.querySelector('[data-total]');
    var errBox = form.querySelector('.swpa-errors');
    var btn = form.querySelector('.swpa-submit');
    var done = form.nextElementSibling && form.nextElementSibling.classList.contains('swpa-done') ? form.nextElementSibling : null;
    var shirts = initShirts();
    var giftBox = form.elements.gift;   // only when the event offers gift tickets
    function isGift() { return !!giftBox && giftBox.checked; }
    function applyGift() {
      var on = isGift();
      form.querySelectorAll('.swpa-gift-only').forEach(function (box) {
        box.hidden = !on;
        box.querySelectorAll('input, textarea').forEach(function (el) { el.disabled = !on; });
      });
      form.querySelectorAll('[data-gift-text]').forEach(function (el) {
        if (el.dataset.plain === undefined) el.dataset.plain = el.textContent;
        el.textContent = on ? el.dataset.giftText : el.dataset.plain;
      });
      // the browser must not fill the gifted person's name with the giver's own
      [['first', 'given-name'], ['last', 'family-name']].forEach(function (f) {
        if (form.elements[f[0]]) form.elements[f[0]].setAttribute('autocomplete', on ? 'off' : f[1]);
      });
    }

    /* Event shirts: rows (cut, size, text) added with a button; the text is shown live on the back mockup. */
    function initShirts() {
      var box = form.querySelector('.swpa-shirts');
      if (!box) return { count: function () { return 0; }, errors: function () { return []; }, sum: function () { return 0; } };
      var cuts = [];
      try { cuts = JSON.parse(box.dataset.cuts || '[]'); } catch (e) { cuts = []; }
      var price = Number(box.dataset.price) || 0, namePrice = Number(box.dataset.namePrice) || 0, max = Number(box.dataset.max) || 1;
      var rows = box.querySelector('.swpa-shirt-rows'), tpl = box.querySelector('.swpa-shirt-tpl'), add = box.querySelector('.swpa-shirt-add');
      var print = box.querySelector('.swpa-print');
      function fill(sel, list, first) {
        sel.innerHTML = '';
        if (first) { var o0 = document.createElement('option'); o0.value = ''; o0.textContent = first; sel.appendChild(o0); }
        list.forEach(function (x) { var o = document.createElement('option'); o.value = x[0]; o.textContent = x[1]; sel.appendChild(o); });
      }
      function sizes(row) {
        var cut = cuts.filter(function (c) { return c.key === row.querySelector('[data-f="cut"]').value; })[0];
        var sel = row.querySelector('[data-f="size"]'), old = sel.value;
        fill(sel, cut ? cut.sizes.map(function (z) { return [z, z]; }) : [], '–');
        if (cut && cut.sizes.indexOf(old) >= 0) sel.value = old;
      }
      function renumber() {
        Array.prototype.forEach.call(rows.children, function (row, i) {
          row.querySelectorAll('[data-f]').forEach(function (el) { el.name = 'shirts[' + i + '][' + el.dataset.f + ']'; });
        });
        add.hidden = rows.children.length >= max;
        if (pre) pre.hidden = rows.children.length > 0;
      }
      function rowPrice(row) { return price + (row.querySelector('[data-f="name"]').value.trim() ? namePrice : 0); }
      function preview(text) {
        if (!print) return;
        print.textContent = text;
        print.classList.toggle('swpa-print-on', text !== '');
      }
      var tds = box.dataset.tds === '1';
      /* TdS configurator preview: try the shirt before adding it; "Add shirt" takes over its choice. Hidden while rows exist. */
      var pre = tds ? box.querySelector('.swpa-tds-preview') : null, preTds = null;
      function mountPreview() {
        if (preTds || !pre || !window.TdsShirt) return;
        preTds = TdsShirt.mount(pre.querySelector('.swpa-tds-premount'), { base: box.dataset.tdsBase, lang: lang, value: { fechter: 1, spruch: 3, name: '' } });
      }
      if (pre) { mountPreview(); if (!preTds) window.addEventListener('load', mountPreview); }
      /* TdS shirt: the module (mockup, fencers, slogan, name) writes its choice into hidden fields of the row */
      function mountTds(row) {
        if (!window.TdsShirt) return;
        var f = function (n) { return row.querySelector('[data-f="' + n + '"]'); };
        var start = preTds ? preTds.get() : { fechter: 1, spruch: 3, name: '' };
        row._tds = TdsShirt.mount(row.querySelector('.swpa-tds-mount'), {
          base: box.dataset.tdsBase, lang: lang, value: { fechter: start.fechter, spruch: start.spruch, name: start.name },
          onChange: function (v) { f('fechter').value = v.fechter; f('spruch').value = v.spruch; f('name').value = v.name; }
        });
        var v = row._tds.get(); f('fechter').value = v.fechter; f('spruch').value = v.spruch; f('name').value = v.name;
      }
      add.addEventListener('click', function () {
        if (rows.children.length >= max) return;
        var row = tpl.content.firstElementChild.cloneNode(true);
        if (!tds) fill(row.querySelector('[data-f="cut"]'), cuts.map(function (c) { return [c.key, c.label]; }), cuts.length > 1 ? '–' : null);
        rows.appendChild(row);
        if (tds) mountTds(row); else sizes(row);
        renumber();
        update();
        row.querySelector('select').focus();
      });
      rows.addEventListener('change', function (ev) { if (!tds && ev.target.dataset.f === 'cut') sizes(ev.target.closest('.swpa-shirt-row')); });
      rows.addEventListener('input', function (ev) { if (ev.target.dataset.f === 'name') { preview(ev.target.value.trim()); update(); } });
      rows.addEventListener('focusin', function (ev) { if (ev.target.dataset.f === 'name') preview(ev.target.value.trim()); });
      rows.addEventListener('click', function (ev) {
        if (!ev.target.classList.contains('swpa-shirt-del')) return;
        var gone = ev.target.closest('.swpa-shirt-row');
        if (gone._tds) gone._tds.destroy();
        gone.remove();
        renumber();
        preview('');
        update();
      });
      return {
        count: function () { return rows.children.length; },
        errors: function () {   // TdS rows: the module's own check (name rules, name required for slogan 3)
          var out = [];
          Array.prototype.forEach.call(rows.children, function (row) {
            var v = row._tds ? row._tds.get() : null;
            if (v && !v.valid) out.push(T('Shirt: ', 'Shirt: ') + v.error);
          });
          return out;
        },
        sum: function () {
          var t = 0;
          Array.prototype.forEach.call(rows.children, function (row) {
            var p = rowPrice(row);
            t += p;
            row.querySelector('.swpa-shirt-price').textContent = money(p, lang);
          });
          return t;
        }
      };
    }

    function update() {
      applyGift();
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
      // consents with a condition (results transfer to DDHF/HEMA Ratings or the TdS league) only with a matching tournament
      var need = { tournament: false, ddhf: false, liga: false };
      items.forEach(function (cb) {
        if (!cb.checked || cb.dataset.group !== 'tournament') return;
        need.tournament = true;
        if (cb.dataset.ddhf === '1') need.ddhf = true;
        if (cb.dataset.liga === '1') need.liga = true;
      });
      form.querySelectorAll('[data-when], [data-nogift]').forEach(function (box) {
        var on = (!box.dataset.when || !!need[box.dataset.when]) && !(isGift() && box.hasAttribute('data-nogift'));
        box.hidden = !on;
        box.querySelectorAll('input').forEach(function (el) { el.disabled = !on; });
      });
      // cash code field: only when cash is chosen and the event rule needs a code (always, or with a shirt order)
      var cashBox = form.querySelector('.swpa-cashcode'), cashRadio = form.querySelector('input[name="payment"][value="cash"]');
      if (cashBox) {
        var needCode = !!cashRadio && cashRadio.checked && (cashBox.dataset.rule === 'code' || (cashBox.dataset.rule === 'noshirt' && shirts.count() > 0));
        cashBox.hidden = !needCode;
        cashBox.querySelectorAll('input').forEach(function (el) { el.disabled = !needCode; });
      }
      var n = Object.keys(days).length;
      if (n > 0 && dayPrices.length) {
        var ticket = Number(dayPrices[Math.min(n, dayPrices.length) - 1]) || 0;
        var wsExtra = Object.keys(days).some(function (d) { return !tourDays[d]; });
        if (!Object.keys(tourDays).length) ticket = workshopPrice !== null ? workshopPrice : Math.round(ticket * workshopPct) / 100;   // workshop only
        else if (workshopCombo !== null && wsExtra) ticket = workshopCombo;   // tournament + workshop on a day without tournament
        sum += ticket;
      }
      items.forEach(function (cb) { if (cb.checked) sum += Number(cb.dataset.price) || 0; });
      sum += shirts.sum();
      var rankFee = Number(form.dataset.rankFee) || 0, rankN = items.filter(function (cb) { return cb.checked && cb.dataset.ddhf === '1'; }).length;
      if (form.dataset.rankMode === 'once') rankN = Math.min(1, rankN);
      sum += rankFee * rankN;
      items.forEach(function (cb) { cb.closest('label').classList.toggle('swpa-on', cb.checked); });
      if (totalEl) totalEl.textContent = money(sum, lang)
        + (codeEl && codeEl.value.trim() ? T(' (vor Rabatt)', ' (before discount)') : '');
    }

    // billing name follows "first last" until the user edits it
    var first = form.elements.first, last = form.elements.last, bill = form.elements.bill_name;
    var billTouched = false;
    if (bill) bill.addEventListener('input', function () { billTouched = bill.value.trim() !== ''; });
    function syncBill() {
      // gift: the invoice goes to the giver, whose name is not the participant's
      if (bill && !billTouched) bill.value = isGift() ? '' : ((first ? first.value : '') + ' ' + (last ? last.value : '')).trim();
    }
    if (giftBox) giftBox.addEventListener('change', syncBill);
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
      var data = { items: [], answers: {}, consents: {}, shirts: [] };
      Array.prototype.forEach.call(form.elements, function (el) {
        if (!el.name || el.disabled) return;
        if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) return;
        var m;
        if (el.name === 'items[]') data.items.push(el.value);
        else if ((m = el.name.match(/^shirts\[(\d+)\]\[(\w+)\]$/))) { (data.shirts[+m[1]] = data.shirts[+m[1]] || {})[m[2]] = el.value; }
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
      if (ecBox && !ecBox.hidden) {   // optional emergency contact: if anything is entered, name and phone are both needed
        var en = form.querySelector('[name="ec_name"]'), ep = form.querySelector('[name="ec_phone"]');
        if (en && ep && !en.required && (en.value.trim() !== '' || ep.value.trim() !== '')) {
          if (en.value.trim() === '' || ep.value.replace(/\D/g, '').length < 5) {
            errs.push(T('Notfallkontakt: bitte Name und gültige Telefonnummer angeben – oder beides leer lassen.', 'Emergency contact: please enter name and a valid phone number – or leave both empty.'));
            if (boxOf(en)) boxOf(en).classList.add('swpa-invalid');
            if (boxOf(ep)) boxOf(ep).classList.add('swpa-invalid');
          }
        }
      }
      shirts.errors().forEach(function (m) { errs.push(m); });
      var main = items.some(function (cb) {
        return cb.checked && ['tournament', 'workshop', 'other'].indexOf(cb.dataset.group) >= 0;
      });
      if (!main) errs.unshift(T('Bitte mindestens ein Turnier, einen Workshop oder ein Besucher*innenticket wählen.',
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

    var waitBox = form.querySelector('.swpa-wait');
    if (waitBox) {
      waitBox.querySelector('.swpa-wait-btn').addEventListener('click', function () {
        var b = this, d = collect(), noteEl = waitBox.querySelector('[name="wait_note"]');
        var miss = [];
        if (!d.first || !d.last) miss.push(T('Bitte Vor- und Nachname oben eintragen.', 'Please enter your first and last name above.'));
        if (!d.email || d.email.indexOf('@') < 1) miss.push(T('Bitte eine gültige E-Mail-Adresse oben eintragen.', 'Please enter a valid e-mail address above.'));
        if (miss.length) { showErrors(miss); return; }
        b.disabled = true;
        fetch(waitBox.dataset.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin',
          body: JSON.stringify({ event: d.event, lang: d.lang, first: d.first, last: d.last, email: d.email, note: noteEl.value, website: d.website || '', gift: d.gift || '', page: location.href.split('#')[0] }) })
          .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
          .then(function (res) {
            if (res && res.ok) {
              form.hidden = true;
              if (done) { done.textContent = res.message; done.hidden = false; done.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
              return;
            }
            var e = res && res.errors ? res.errors : null;
            showErrors(e ? Object.keys(e).map(function (k) { return e[k]; }) : [T('Das hat nicht geklappt. Bitte später erneut versuchen.', 'That did not work. Please try again later.')]);
          })
          .catch(function () { showErrors([T('Keine Verbindung zum Server. Bitte erneut versuchen.', 'No connection to the server. Please try again.')]); })
          .then(function () { b.disabled = false; });
      });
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
              var docs = res.downloads || (res.download ? [{ url: res.download, label: res.download_label }] : []);
              docs.forEach(function (d) {
                var p = document.createElement('p'), a = document.createElement('a');
                a.href = d.url; a.className = 'swpa-download'; a.textContent = '⬇ ' + (d.label || 'PDF');
                p.appendChild(a); done.appendChild(p);
              });
              if (res.girocode) { done.appendChild(girocodeBox(res.girocode)); }
              done.hidden = false;
              done.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
          }
          if (res && res.waitlist && waitBox) { waitBox.hidden = false; }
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

  // GiroCode after submitting (bank transfer): QR code (SVG generated by the plugin) + bank details as text
  function girocodeBox(g) {
    var box = document.createElement('div'); box.className = 'swpa-girocode';
    var img = document.createElement('div'); img.className = 'swpa-girocode-img'; img.innerHTML = g.svg;
    var info = document.createElement('div'); info.className = 'swpa-girocode-info';
    var h = document.createElement('strong'); h.textContent = g.title; info.appendChild(h);
    var p = document.createElement('p'); p.textContent = g.hint; info.appendChild(p);
    var dl = document.createElement('dl');
    (g.lines || []).forEach(function (l) {
      var dt = document.createElement('dt'), dd = document.createElement('dd');
      dt.textContent = l[0]; dd.textContent = l[1]; dl.appendChild(dt); dl.appendChild(dd);
    });
    info.appendChild(dl);
    box.appendChild(img); box.appendChild(info);
    return box;
  }

  function start() { document.querySelectorAll('form.swpa-form').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
