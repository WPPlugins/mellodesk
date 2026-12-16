/*! Mello Desk support form: topics show their own fields, the order picker fills products, order status first, help search, files with drag and drop, clear errors. No dependencies; the form also works without it. */
(function () {
  'use strict';

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

  function init(form) {
    var cfg = {};
    try { cfg = JSON.parse(form.getAttribute('data-mellodesk-form') || '{}'); } catch (e) { cfg = {}; }
    var orders = cfg.orders || [];
    var statusBox = $('.mellodesk-status', form);
    var orderEl = $('[name="f[order]"]', form);
    var productEl = $('select[name="f[product]"]', form);
    var emailEl = $('[name="f[email]"]', form);
    var subjectEl = $('[name="f[subject]"]', form);
    var suggest = $('.mellodesk-suggest', form);
    var hasTopics = !!$('input[name="topic"]', form);

    function topic() { var t = $('input[name="topic"]:checked', form); return t ? t.value : ''; }
    function topicCfg(id) { for (var i = 0; i < (cfg.topics || []).length; i++) if (cfg.topics[i].id === id) return cfg.topics[i]; return null; }

    // Fields for other topics are hidden and switched off, so their "required" does not block sending.
    function applyTopic() {
      var t = topic();
      form.classList.toggle('mellodesk-no-topic', hasTopics && !t);
      showPicked(t);
      $$('[data-topics]', form).forEach(function (box) {
        var list = (box.getAttribute('data-topics') || '').split(' ').filter(Boolean);
        var show = !list.length ? (!hasTopics || !!t) : list.indexOf(t) !== -1;
        if (box.tagName === 'INPUT') { box.disabled = !show; return; }
        box.hidden = !show;
        $$('input, select, textarea', box).forEach(function (i) { i.disabled = !show; });
      });
      $$('.mellodesk-step-details', form).forEach(function (b) { b.hidden = hasTopics && !t; });
      showStatus();
    }

    // After a topic is picked the cards fold into one line with "Change", so the form comes up close.
    var picked = $('.mellodesk-picked', form);
    function showPicked(t) {
      if (!picked) return;
      var input = t ? $('input[name="topic"][value="' + t + '"]', form) : null;
      var card = input ? input.nextElementSibling : null;
      if (!card) { form.classList.remove('mellodesk-collapsed'); picked.hidden = true; return; }
      var ic = $('.mellodesk-topic-ic', card);
      $('.mellodesk-picked-ic', picked).innerHTML = ic ? ic.innerHTML : '';
      $('.mellodesk-picked-txt', picked).textContent = $('.mellodesk-topic-txt strong', card).textContent;
      form.classList.add('mellodesk-collapsed');
      picked.hidden = false;
    }
    if (picked) {
      $('.mellodesk-change', picked).addEventListener('click', function () {
        form.classList.remove('mellodesk-collapsed');
        picked.hidden = true;
        var c = $('input[name="topic"]:checked', form) || $('input[name="topic"]', form);
        if (c) c.focus();
      });
    }

    // Files: a list with sizes and remove buttons, drag and drop, and the limits told up front.
    var fileInput = $('.mellodesk-file-input', form);
    var drop = fileInput ? fileInput.closest('.mellodesk-drop') : null;
    var fileList = $('.mellodesk-file-list', form);
    var kept = [];
    var canSet = typeof DataTransfer !== 'undefined';
    function size(n) { return n < 1048576 ? Math.max(1, Math.round(n / 1024)) + ' KB' : (n / 1048576).toFixed(1) + ' MB'; }
    function syncFiles() {
      if (canSet) { var dt = new DataTransfer(); kept.forEach(function (f) { dt.items.add(f); }); fileInput.files = dt.files; }
      fileList.innerHTML = '';
      fileList.hidden = !kept.length;
      kept.forEach(function (f, i) {
        var li = document.createElement('li');
        li.innerHTML = '<svg class="mellodesk-ic mellodesk-ic-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m20 11.5-8.2 8.2a5 5 0 0 1-7-7l8.6-8.6a3.4 3.4 0 0 1 4.8 4.8l-8.6 8.6a1.7 1.7 0 0 1-2.4-2.4l7.9-7.9"/></svg><span class="mellodesk-file-name"></span><span class="mellodesk-file-size"></span>';
        $('.mellodesk-file-name', li).textContent = f.name;
        $('.mellodesk-file-size', li).textContent = size(f.size);
        if (canSet) {
          var x = document.createElement('button');
          x.type = 'button'; x.className = 'mellodesk-file-x'; x.setAttribute('aria-label', 'Remove ' + f.name);
          x.innerHTML = '<svg class="mellodesk-ic mellodesk-ic-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>';
          x.addEventListener('click', function () { kept.splice(i, 1); syncFiles(); });
          li.appendChild(x);
        }
        fileList.appendChild(li);
      });
    }
    function addFiles(list) {
      var max = cfg.maxFiles || 3, maxSize = cfg.maxSize || 5242880, msg = '';
      Array.prototype.forEach.call(list, function (f) {
        if (f.size > maxSize) { msg = f.name + ' is larger than ' + Math.round(maxSize / 1048576) + ' MB.'; return; }
        if (kept.length >= max) { msg = 'You can add up to ' + max + ' files.'; return; }
        kept.push(f);
      });
      syncFiles();
      showError(msg);
    }
    if (fileInput && fileList) {
      fileInput.addEventListener('change', function () {
        var chosen = Array.prototype.slice.call(fileInput.files || []);
        if (!canSet) { kept = chosen; syncFiles(); return; }
        addFiles(chosen);
      });
      if (drop && canSet) {
        ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
        drop.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files) addFiles(e.dataTransfer.files); });
      }
    }

    var errBox = $('.mellodesk-error', form);
    function showError(msg) { if (!errBox) return; errBox.textContent = msg || ''; errBox.hidden = !msg; }

    // Search the help articles before writing.
    var kbInput = $('.mellodesk-kb-input', form), kbOut = $('.mellodesk-kb-out', form), kbTimer = null, kbLast = '';
    function kbSearch() {
      var q = (kbInput.value || '').trim();
      if (q.length < 3) { kbOut.hidden = true; kbLast = ''; return; }
      if (q === kbLast) return;
      kbLast = q;
      fetch(cfg.rest + '/search?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : { articles: [] }; })
        .then(function (d) {
          if (q !== kbLast) return;
          var list = (d.articles || []).filter(function (a) { return a.url; }).slice(0, 5);
          kbOut.innerHTML = list.length
            ? list.map(function (a) { return '<a href="' + esc(a.url) + '">' + esc(a.title) + (a.excerpt ? '<span>' + esc(a.excerpt) + '</span>' : '') + '</a>'; }).join('')
            : '<p>No articles match. Pick a topic below and we will help you directly.</p>';
          kbOut.hidden = false;
        }).catch(function () {});
    }
    if (kbInput && kbOut) {
      kbInput.addEventListener('input', function () { clearTimeout(kbTimer); kbTimer = setTimeout(kbSearch, 300); });
      kbInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); kbSearch(); } });
    }

    function findOrder(num) { for (var i = 0; i < orders.length; i++) if (orders[i].number === num) return orders[i]; return null; }

    function fillProducts() {
      if (!productEl || !orderEl) return;
      var o = findOrder(orderEl.value);
      var keep = productEl.value;
      productEl.innerHTML = '';
      var first = document.createElement('option');
      first.value = '';
      first.textContent = o ? 'Choose a product' : 'Choose the order first';
      productEl.appendChild(first);
      (o ? o.items : []).forEach(function (it) {
        var op = document.createElement('option');
        op.value = it.name; op.textContent = it.name + (it.qty > 1 ? ' ×' + it.qty : '');
        if (it.name === keep) op.selected = true;
        productEl.appendChild(op);
      });
      if (o && o.items.length === 1) productEl.value = o.items[0].name;
    }

    function statusHtml(o, inner) {
      var steps = (o.steps || []).map(function (s) { return '<li class="' + (s.done ? 'is-done' : '') + '">' + esc(s.label) + (s.date ? ' <small>' + esc(s.date) + '</small>' : '') + '</li>'; }).join('');
      var track = (o.tracking || []).map(function (t) { return '<div>' + esc(t.provider || 'Courier') + ': ' + (t.url ? '<a href="' + esc(t.url) + '" target="_blank" rel="noopener">' + esc(t.number) + '</a>' : esc(t.number)) + '</div>'; }).join('');
      var body = '<strong>Order #' + esc(o.number) + ' · ' + esc(o.status) + '</strong>' + (steps ? '<ol class="mellodesk-steps">' + steps + '</ol>' : '') + track + '<p class="mellodesk-help">Still need help? Tell us more below.</p>';
      return inner ? '<div class="mellodesk-track-result">' + body + '</div>' : '<div class="mellodesk-status-card">' + body + '</div>';
    }

    // "Where is my order?": the answer before the form.
    function showStatus() {
      if (!statusBox) return;
      var tc = topicCfg(topic());
      if (!tc || !tc.status_first) { statusBox.hidden = true; statusBox.innerHTML = ''; return; }
      statusBox.hidden = false;
      if (orders.length) {
        var o = orderEl ? findOrder(orderEl.value) : null;
        statusBox.innerHTML = o ? statusHtml(o) : '<div class="mellodesk-status-card"><p class="mellodesk-help" style="margin:0">Choose your order below to see where it is.</p></div>';
        return;
      }
      if (!orderEl || !emailEl) { statusBox.hidden = true; return; }
      if (!$('.mellodesk-check', statusBox)) {
        statusBox.innerHTML = '<div class="mellodesk-status-card mellodesk-track"><strong>Check your order first</strong><p class="mellodesk-help">Often the status answers it right away.</p>'
          + '<div class="mellodesk-track-row"><input type="text" form="mellodesk-track" class="mellodesk-track-num" inputmode="numeric" placeholder="Order number" aria-label="Order number"><input type="email" form="mellodesk-track" class="mellodesk-track-mail" placeholder="Email used for the order" aria-label="Email used for the order"><button type="button" class="mellodesk-check">Check status</button></div>'
          + '<div class="mellodesk-check-out" aria-live="polite"></div></div>';
        $('.mellodesk-check', statusBox).addEventListener('click', check);
        $$('.mellodesk-track-row input', statusBox).forEach(function (i) { i.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); check(); } }); });
      }
    }

    function check() {
      var out = $('.mellodesk-check-out', statusBox);
      var num = $('.mellodesk-track-num', statusBox).value.trim(), mail = $('.mellodesk-track-mail', statusBox).value.trim();
      if (!num || !mail) { out.innerHTML = '<p class="mellodesk-err">Type the order number and the email used for the order.</p>'; return; }
      // Fill the form too, so they do not type it twice if they still write to us.
      if (orderEl && !orderEl.value) orderEl.value = num;
      if (emailEl && !emailEl.value) emailEl.value = mail;
      out.innerHTML = '<p class="mellodesk-help">Checking…</p>';
      var fd = new FormData();
      fd.append('number', num);
      fd.append('email', mail);
      fetch(cfg.rest + '/order/lookup', { method: 'POST', body: fd, credentials: 'same-origin', headers: cfg.nonce ? { 'X-WP-Nonce': cfg.nonce } : {} })
        .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.message || 'Not found'); return d; }); })
        .then(function (d) { var o = d.order; out.innerHTML = statusHtml({ number: o.number, status: o.status, steps: o.steps, tracking: o.tracking }, true); })
        .catch(function (e) { out.innerHTML = '<p class="mellodesk-err">' + esc(e.message) + '</p>'; });
    }

    // Help articles that may answer the question, while they type the subject.
    var timer = null, lastQ = '';
    function suggestNow() {
      var q = (subjectEl.value || '').trim();
      if (q.length < 4 || q === lastQ) { if (q.length < 4) { suggest.hidden = true; } return; }
      lastQ = q;
      fetch(cfg.rest + '/search?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : { articles: [] }; })
        .then(function (d) {
          var list = (d.articles || []).filter(function (a) { return a.url; }).slice(0, 3);
          if (!list.length) { suggest.hidden = true; return; }
          suggest.innerHTML = '<strong>These may answer it:</strong><ul>' + list.map(function (a) { return '<li><a href="' + esc(a.url) + '" target="_blank" rel="noopener">' + esc(a.title) + '</a></li>'; }).join('') + '</ul>';
          suggest.hidden = false;
        }).catch(function () {});
    }

    // Clicking the topic that is already chosen fires no "change", so fold the cards back here too.
    form.addEventListener('click', function (e) {
      var card = e.target.closest ? e.target.closest('.mellodesk-topic') : null;
      if (card && form.classList.contains('mellodesk-collapsed') === false) setTimeout(applyTopic, 0);
    });
    form.addEventListener('change', function (e) {
      if (e.target.name === 'topic') applyTopic();
      if (e.target === orderEl) { fillProducts(); showStatus(); }
    });
    if (subjectEl && cfg.suggest && suggest) {
      subjectEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(suggestNow, 450); });
    }
    // Our own check (the form is novalidate): mark what is missing and say it once, in plain words.
    form.addEventListener('submit', function (e) {
      var bad = $$('input, select, textarea', form).filter(function (i) { return i.form === form && !i.disabled && i.type !== 'hidden' && i.willValidate && !i.checkValidity(); });
      if (bad.length) {
        e.preventDefault();
        form.classList.add('mellodesk-tried');
        var first = bad[0];
        if (first.name === 'topic') { form.classList.remove('mellodesk-collapsed'); showError('Please choose a topic.'); }
        else if (first.type === 'email' && first.value) showError('Please check the email address.');
        else showError(bad.length === 1 ? 'Please fill in the highlighted field.' : 'Please fill in the highlighted fields.');
        first.focus();
        return;
      }
      showError('');
      var b = $('button[type="submit"]', form);
      if (b) setTimeout(function () { b.disabled = true; b.textContent = 'Sending…'; }, 0);
    });
    fillProducts();
    applyTopic();
  }

  function boot() { $$('form[data-mellodesk-form]').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
