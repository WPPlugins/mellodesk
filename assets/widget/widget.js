/*! Mello help widget — search answers, send a message, or chat live. No dependencies. */
(function () {
  'use strict';
  // A problem inside the widget must never break the store page: remove the bubble and log it (MEL-148).
  try {
    boot();
  } catch (e) {
    var host = document.getElementById('mellodesk-widget-host');
    if (host) host.remove();
    if (window.console) console.warn('MelloDesk help widget stopped:', e);
  }

  function boot() {
    var W = window.MelloDeskWidget;
    if (!W || !W.config || document.getElementById('mellodesk-widget-host')) return;
    var C = W.config;
    var KEY = 'mellodesk_chat_v2';
    var store = {
      get: function () { try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return null; } },
      set: function (v) { try { v ? localStorage.setItem(KEY, JSON.stringify(v)) : localStorage.removeItem(KEY); } catch (e) { /* storage blocked (private mode): the chat still works on this page */ } }
    };

    /* ---------- tiny helpers ---------- */
    function el(tag, attrs, kids) {
      var n = document.createElement(tag);
      if (tag === 'img') n.addEventListener('error', function () { n.style.visibility = 'hidden'; });
      if (attrs) for (var k in attrs) {
        var v = attrs[k];
        if (v == null || v === false) continue;
        if (k === 'class') n.className = v;
        else if (k === 'text') n.textContent = v;
        else if (k === 'html') n.innerHTML = v;
        else if (k.slice(0, 2) === 'on') n.addEventListener(k.slice(2), v);
        else n.setAttribute(k, v === true ? '' : v);
      }
      (kids || []).forEach(function (c) { if (c != null && c !== false) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
      return n;
    }
    function api(method, path, body, isForm) {
      var opts = { method: method, headers: {}, credentials: 'same-origin' };
      if (W.nonce) opts.headers['X-WP-Nonce'] = W.nonce;
      if (body && isForm) opts.body = body;
      else if (body) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
      return fetch(W.root + path, opts).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (!r.ok) throw new Error((d && d.message) || 'Something went wrong. Please try again.');
          return d;
        });
      });
    }
    var I = {
      chat: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
      close: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>',
      back: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>',
      search: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>',
      send: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>',
      doc: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8"/></svg>',
      mail: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>',
      box: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5M12 13v8"/></svg>',
      spark: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v4M12 17v4M3 12h4M17 12h4M5.6 5.6l2.8 2.8M15.6 15.6l2.8 2.8M18.4 5.6l-2.8 2.8M8.4 15.6l-2.8 2.8"/></svg>',
      clip: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>'
    };

    /* ---------- styles (inside Shadow DOM, so the theme cannot break them) ---------- */
    var css = [
      ':host{all:initial}',
      '*{box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}',
      '.launch{position:fixed;bottom:20px;z-index:2147483000;display:flex;align-items:center;gap:8px;height:52px;padding:0 20px 0 16px;border:0;border-radius:999px;background:var(--c);color:#fff;font-size:15px;font-weight:600;cursor:pointer;box-shadow:0 8px 24px rgba(0,0,0,.18);transition:transform .15s}',
      '.launch:hover{transform:translateY(-1px)}.launch:focus-visible{outline:3px solid #fff;outline-offset:2px;box-shadow:0 0 0 6px var(--c)}',
      '.launch.open{width:52px;padding:0;justify-content:center}',
      '.badge{position:absolute;top:-4px;right:-4px;min-width:20px;height:20px;padding:0 6px;border-radius:10px;background:#dc2626;color:#fff;font-size:12px;line-height:20px;text-align:center}',
      '.panel{position:fixed;bottom:84px;z-index:2147483000;width:380px;max-width:calc(100vw - 24px);height:620px;max-height:calc(100vh - 110px);display:flex;flex-direction:column;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 18px 50px rgba(0,0,0,.22);color:#1c1917;font-size:15px;line-height:1.5;animation:pop .18s ease-out}',
      '@keyframes pop{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:none}}',
      '.right{right:20px}.left{left:20px}',
      '.head{background:var(--c);color:#fff;padding:18px 18px 22px;position:relative;flex:none}',
      '.head.small{padding:12px 14px;display:flex;align-items:center;gap:8px}',
      '.head h2{margin:0 0 4px;font-size:20px;font-weight:700}.head p{margin:0;opacity:.9;font-size:14px}',
      '.head .x,.head .bk{background:rgba(255,255,255,.14);border:0;color:#fff;width:32px;height:32px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer}',
      '.head .x{position:absolute;top:12px;right:12px}.head.small .x{position:static;margin-left:auto}',
      '.head .x:hover,.head .bk:hover{background:rgba(255,255,255,.25)}',
      '.head .t{font-weight:600;font-size:15px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
      '.agents{display:flex;align-items:center;gap:10px;margin-top:14px;font-size:13px;opacity:.95}',
      '.agents .av{display:flex}.agents img{width:30px;height:30px;border-radius:50%;border:2px solid var(--c);margin-left:-8px;background:#fff;object-fit:cover}.agents img:first-child{margin-left:0}',
      '.agents .ini{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;border:2px solid var(--c);margin-left:-8px;background:#fff;color:var(--c);font:600 13px/1 inherit;font-style:normal}.agents .ini:first-child{margin-left:0}',
      '.dot{width:8px;height:8px;border-radius:50%;background:#4ade80;display:inline-block;margin-right:6px}.dot.off{background:#d6d3d1}',
      '.body{flex:1;overflow-y:auto;padding:16px;background:#fafaf9}',
      '.card{background:#fff;border:1px solid #e7e5e4;border-radius:12px;padding:14px;margin-bottom:12px}',
      '.search{display:flex;align-items:center;gap:8px;background:#fff;border:1px solid #d6d3d1;border-radius:10px;padding:0 12px;height:44px}',
      '.search:focus-within{border-color:var(--c);box-shadow:0 0 0 3px color-mix(in srgb,var(--c) 18%,transparent)}',
      '.search input{flex:1;border:0;outline:0;font-size:15px;background:transparent;height:100%;color:#1c1917}',
      '.muted{color:#78716c;font-size:13px}.lbl{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#78716c;margin:4px 0 8px}',
      '.list{list-style:none;margin:0;padding:0}.list li{border-top:1px solid #f0eeec}.list li:first-child{border-top:0}',
      '.list button{width:100%;text-align:left;background:none;border:0;padding:10px 4px;cursor:pointer;display:flex;gap:10px;color:#1c1917;border-radius:8px}',
      '.list button:hover{background:#f5f5f4}.list .ic{color:var(--c);flex:none;margin-top:2px}.list b{display:block;font-weight:600;font-size:14px}.list span span{font-size:13px;color:#78716c;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}',
      '.btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;height:46px;border:0;border-radius:10px;background:var(--c);color:#fff;font-size:15px;font-weight:600;cursor:pointer}',
      '.btn:hover{filter:brightness(1.06)}.btn:disabled{opacity:.6;cursor:default}.btn:focus-visible{outline:3px solid color-mix(in srgb,var(--c) 40%,transparent);outline-offset:2px}',
      '.btn.ghost{background:#fff;color:var(--c);border:1px solid #d6d3d1}',
      '.row{display:flex;gap:8px}.row>*{flex:1}',
      'label{display:block;font-size:13px;font-weight:600;margin:0 0 4px;color:#44403c}',
      '.f{margin-bottom:12px}input.i,textarea.i{width:100%;border:1px solid #d6d3d1;border-radius:10px;padding:10px 12px;font-size:15px;color:#1c1917;background:#fff;outline:0}',
      'select.i{width:100%;border:1px solid #d6d3d1;border-radius:10px;padding:10px 12px;font-size:15px;color:#1c1917;background:#fff;outline:0}select.i:focus{border-color:var(--c)}',
      'input.i:focus,textarea.i:focus{border-color:var(--c);box-shadow:0 0 0 3px color-mix(in srgb,var(--c) 18%,transparent)}',
      'textarea.i{resize:vertical;min-height:100px}',
      '.err{background:#fef2f2;color:#991b1b;border-radius:8px;padding:8px 10px;font-size:13px;margin-bottom:10px}',
      '.ok{text-align:center;padding:30px 10px}.ok .big{width:56px;height:56px;border-radius:50%;background:color-mix(in srgb,var(--c) 14%,#fff);color:var(--c);display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:28px}',
      '.art h1{font-size:20px;margin:0 0 10px}.art p{margin:0 0 12px}.art ul,.art ol{padding-left:20px;margin:0 0 12px}.art a{color:var(--c)}.art h2,.art h3{font-size:16px;margin:16px 0 6px}',
      '.vote{display:flex;align-items:center;gap:8px;margin-top:16px;padding-top:12px;border-top:1px solid #e7e5e4;font-size:14px}',
      '.vote button{border:1px solid #d6d3d1;background:#fff;border-radius:999px;padding:4px 14px;cursor:pointer;font-size:14px}.vote button:hover{border-color:var(--c);color:var(--c)}',
      '.msgs{display:flex;flex-direction:column;gap:6px}',
      '.m{max-width:82%;padding:9px 13px;border-radius:16px;font-size:14.5px;word-wrap:break-word;white-space:normal}',
      '.m.me{align-self:flex-end;background:var(--c);color:#fff;border-bottom-right-radius:5px}.m.me a{color:#fff}',
      '.m.them{align-self:flex-start;background:#fff;border:1px solid #e7e5e4;border-bottom-left-radius:5px}.m.them a{color:var(--c)}',
      '.who{display:flex;align-items:center;gap:6px;font-size:12px;color:#78716c;margin:8px 0 2px}.who img{width:20px;height:20px;border-radius:50%}',
      '.sys{align-self:center;font-size:12.5px;color:#78716c;background:#f5f5f4;border-radius:999px;padding:4px 12px;text-align:center;margin:6px 0}',
      '.typing{align-self:flex-start;background:#fff;border:1px solid #e7e5e4;border-radius:16px;padding:10px 14px;display:flex;gap:4px}',
      '.typing i{width:6px;height:6px;border-radius:50%;background:#a8a29e;animation:b 1s infinite}.typing i:nth-child(2){animation-delay:.15s}.typing i:nth-child(3){animation-delay:.3s}',
      '@keyframes b{0%,60%,100%{transform:none;opacity:.5}30%{transform:translateY(-3px);opacity:1}}',
      '.comp{flex:none;display:flex;align-items:flex-end;gap:8px;padding:10px 12px;border-top:1px solid #e7e5e4;background:#fff}',
      '.comp textarea{flex:1;border:0;outline:0;resize:none;font-size:15px;max-height:120px;min-height:24px;padding:8px 4px;color:#1c1917}',
      '.comp button{width:40px;height:40px;border-radius:10px;border:0;background:var(--c);color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;flex:none}',
      '.comp button:disabled{opacity:.45}',
      '.rate{display:flex;gap:8px;justify-content:center;margin:10px 0}.rate button{font-size:26px;background:#fff;border:1px solid #e7e5e4;border-radius:12px;width:56px;height:52px;cursor:pointer}.rate button:hover{border-color:var(--c)}',
      '.foot{flex:none;text-align:center;font-size:11.5px;color:#a8a29e;padding:6px;background:#fff;border-top:1px solid #f5f5f4}',
      '.files{font-size:12px;margin-top:4px}.files a{display:block}',
      '.tl{display:flex;flex-direction:column;gap:6px}.f .tl button,.tl button{display:flex;align-items:center;gap:10px;width:100%;text-align:left;padding:9px 12px;border:1px solid #e5e7eb;border-radius:10px;background:#fff;color:#111827!important;font-size:14px;font-weight:500;font-family:inherit;cursor:pointer}.tl button:hover{border-color:#d1d5db;background:#f9fafb}.tl .ti{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:7px;background:#f3f4f6;color:#374151;flex:none}.tl .ti svg{width:16px;height:16px}.tl button[aria-pressed=true]{border-color:var(--c);box-shadow:0 0 0 1px var(--c)}.tl button[aria-pressed=true] .ti{background:color-mix(in srgb,var(--c) 10%,#fff);color:var(--c)}',
      '.choices{display:flex;flex-wrap:wrap;gap:6px;margin:2px 0 6px;align-self:flex-start;max-width:90%}.choices button{border:1px solid var(--c);background:#fff;color:var(--c);border-radius:999px;padding:7px 12px;font-size:13.5px;font-weight:600;cursor:pointer;font-family:inherit}.choices button:hover{background:var(--c);color:#fff}',
      '.comp .att{flex:none;width:36px;height:36px;border:0;background:transparent;color:#78716c;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center}.comp .att:hover{background:#f5f5f4;color:#1c1917}',
      '.pending-file{font-size:12.5px;color:#57534e;padding:6px 12px 0;display:flex;gap:6px;align-items:center;background:#fff}.pending-file button{border:0;background:transparent;color:#a8a29e;cursor:pointer;font-size:16px;line-height:1}',
      '.banner{background:#fffbeb;border:1px solid #fde68a;color:#78350f;border-radius:12px;padding:10px 12px;margin-bottom:12px;font-size:13.5px;line-height:1.45}',
      '.hp{position:absolute;left:-9999px}',
      '.ans{margin-top:12px;background:#fff;border:1px solid #e7e5e4;border-radius:12px;padding:12px 14px;font-size:14.5px;white-space:pre-wrap}',
      '.ans .src{margin-top:8px;font-size:12.5px;color:#78716c}.ans .src a{color:var(--c);display:block;white-space:normal}',
      '.ans .acts{display:flex;gap:8px;margin-top:10px}.ans .acts button{flex:1;height:36px;border-radius:8px;border:1px solid #d6d3d1;background:#fff;cursor:pointer;font-size:13.5px;color:#1c1917}.ans .acts button.p{background:var(--c);border-color:var(--c);color:#fff}',
      '.thinking{display:flex;gap:4px;padding:6px 0}.thinking i{width:7px;height:7px;border-radius:50%;background:var(--c);opacity:.5;animation:b 1s infinite}.thinking i:nth-child(2){animation-delay:.15s}.thinking i:nth-child(3){animation-delay:.3s}',
      '.steps{display:flex;margin:12px 0 4px}.steps div{flex:1;text-align:center;font-size:11.5px;color:#a8a29e;position:relative;padding-top:22px}',
      '.steps div:before{content:"";position:absolute;top:4px;left:50%;transform:translateX(-50%);width:14px;height:14px;border-radius:50%;background:#e7e5e4;z-index:1}',
      '.steps div:after{content:"";position:absolute;top:10px;left:-50%;width:100%;height:2px;background:#e7e5e4}.steps div:first-child:after{display:none}',
      '.steps div.on{color:#1c1917;font-weight:600}.steps div.on:before,.steps div.on:after{background:var(--c)}',
      '.kv{display:flex;justify-content:space-between;gap:12px;font-size:14px;padding:6px 0;border-top:1px solid #f0eeec}.kv:first-child{border-top:0}.kv span:first-child{color:#78716c}',
      '.pill{display:inline-block;font-size:12px;font-weight:600;padding:2px 10px;border-radius:999px;background:color-mix(in srgb,var(--c) 12%,#fff);color:var(--c)}',
      '.okmsg{background:#f0fdf4;color:#166534;border-radius:8px;padding:8px 10px;font-size:13px;margin-bottom:10px}',
      '@media (max-width:480px){.panel{right:0!important;left:0!important;bottom:0;width:100vw;max-width:100vw;height:100%;max-height:100%;border-radius:0}.launch.open{display:none}}',
      '@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}'
    ].join('');

    /* ---------- state ---------- */
    var S = { open: false, view: 'home', stack: [], chat: store.get(), messages: [], after: 0, state: null, typing: false, agent: null, waiting: false, unread: 0, rated: null, ended: false };
    var host = el('div', { id: 'mellodesk-widget-host' });
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    root.appendChild(el('style', { text: css }));
    var side = C.position === 'left' ? 'left' : 'right';
    var launcher = el('button', { class: 'launch ' + side, type: 'button', 'aria-haspopup': 'dialog', 'aria-expanded': 'false', onclick: toggle });
    var panel = null;
    var pollTimer = null, typingSent = 0;
    host.style.setProperty('--c', C.color || '#1f5c56');
    root.appendChild(launcher);
    document.body.appendChild(host);
    renderLauncher();

    function renderLauncher() {
      launcher.innerHTML = '';
      launcher.className = 'launch ' + side + (S.open ? ' open' : '');
      launcher.setAttribute('aria-label', S.open ? 'Close help' : (C.label || 'Help'));
      launcher.setAttribute('aria-expanded', S.open ? 'true' : 'false');
      var ic = el('span', { html: S.open ? I.close : I.chat, style: 'display:flex' });
      launcher.appendChild(ic);
      if (!S.open) launcher.appendChild(el('span', { text: C.label || 'Help' }));
      if (S.unread && !S.open) launcher.appendChild(el('span', { class: 'badge', text: String(S.unread) }));
    }

    function toggle() { S.open ? close() : open(); }
    function open(view, data) {
      S.open = true;
      S.unread = 0;
      if (view) { S.stack = []; S.view = view; S.data = data; }
      else if (S.chat && S.chat.key) go('chat', true);
      render();
      renderLauncher();
      schedulePoll();
      setTimeout(function () { var f = panel && panel.querySelector('input,textarea,button.btn'); f && f.focus(); }, 60);
    }
    function close() {
      S.open = false;
      if (panel) { panel.remove(); panel = null; }
      renderLauncher();
      schedulePoll();
      launcher.focus();
    }
    function go(view, reset, data) {
      if (view === 'home' || view === 'chat') S.teaser = '';
      if (reset) S.stack = [];
      else S.stack.push({ view: S.view, data: S.data });
      S.view = view;
      S.data = data;
      if (S.open) render();
    }
    function back() {
      var p = S.stack.pop() || { view: 'home' };
      S.view = p.view;
      S.data = p.data;
      render();
    }

    function frame(headNode, bodyNode, footNode) {
      if (panel) panel.remove();
      panel = el('div', { class: 'panel ' + side, role: 'dialog', 'aria-label': C.title || 'Help', 'aria-modal': 'false' }, [headNode, bodyNode, footNode || null]);
      panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
      root.appendChild(panel);
    }
    function smallHead(title) {
      return el('div', { class: 'head small' }, [
        el('button', { class: 'bk', type: 'button', 'aria-label': 'Back', html: I.back, onclick: back }),
        el('span', { class: 't', text: title }),
        el('button', { class: 'x', type: 'button', 'aria-label': 'Close', html: I.close, onclick: close })
      ]);
    }

    function render() {
      if (!S.open) return;
      ({ home: viewHome, article: viewArticle, ask: viewAsk, sent: viewSent, chat: viewChat, track: viewTrack, order: viewOrder })[S.view || 'home']();
    }

    /* ---------- Home: greeting, search, articles, ask ---------- */
    function viewHome() {
      var agents = el('div', { class: 'agents' }, [
        C.agents && C.agents.length ? el('span', { class: 'av' }, C.agents.map(function (a) { return a.avatar ? el('img', { src: a.avatar, alt: a.name, title: a.name }) : el('i', { class: 'ini', title: a.name, text: (a.name || 'S').charAt(0).toUpperCase() }); })) : null,
        el('span', {}, [el('span', { class: 'dot' + (C.chat_open ? '' : ' off') }), C.status_text || ''])
      ]);
      var head = el('div', { class: 'head' }, [
        el('button', { class: 'x', type: 'button', 'aria-label': 'Close', html: I.close, onclick: close }),
        el('h2', { text: C.title || 'Hi there' }),
        el('p', { text: C.greeting || '' }),
        agents
      ]);
      var body = el('div', { class: 'body' });
      if (C.banner) body.appendChild(el('div', { class: 'banner', role: 'status', text: C.banner }));
      var askSlot = el('div');
      body.appendChild(askSlot);
      if (C.track) body.appendChild(el('div', { class: 'card' }, [
        el('div', { class: 'lbl', text: 'Your order' }),
        el('button', { class: 'btn ghost', type: 'button', onclick: function () { go(S.order ? 'order' : 'track'); } }, [el('span', { html: I.box, style: 'display:flex' }), S.order ? 'Order #' + S.order.number : 'Track my order'])
      ]));
      var results = el('ul', { class: 'list' });
      var lbl = el('div', { class: 'lbl', text: 'Popular answers' });
      if (C.docs) {
        var input = el('input', { type: 'search', placeholder: 'Search for answers…', 'aria-label': 'Search help articles' });
        var t = null;
        input.addEventListener('input', function () {
          clearTimeout(t);
          t = setTimeout(function () { loadArticles(input.value.trim()); }, 250);
        });
        body.appendChild(el('div', { class: 'card' }, [el('div', { class: 'search' }, [el('span', { html: I.search, style: 'display:flex;color:#78716c' }), input]), el('div', { style: 'height:10px' }), lbl, results]));
        loadArticles('');
      }
      function loadArticles(q) {
        lbl.textContent = q ? 'Results' : 'Popular answers';
        api('GET', '/search?q=' + encodeURIComponent(q)).then(function (d) {
          results.innerHTML = '';
          if (!d.articles.length) { results.appendChild(el('li', {}, [el('p', { class: 'muted', style: 'margin:6px 4px', text: q ? 'No articles match. Ask us below — we are happy to help.' : 'No articles yet.' })])); return; }
          d.articles.slice(0, q ? 8 : 4).forEach(function (a) {
            results.appendChild(el('li', {}, [el('button', { type: 'button', onclick: function () { go('article', false, a.id); } }, [el('span', { class: 'ic', html: I.doc }), el('span', {}, [el('b', { text: a.title }), el('span', { text: a.excerpt })])])]));
          });
        }).catch(function () {});
      }
      var askCard = el('div', { class: 'card' }, [
        el('div', { class: 'lbl', text: C.docs ? 'Talk to us' : 'How can we help?' }),
        S.chat && S.chat.key
          ? el('button', { class: 'btn', type: 'button', onclick: function () { go('chat'); } }, [el('span', { html: I.chat, style: 'display:flex' }), 'Back to your chat'])
          : (C.chat && C.chat_open
            ? el('button', { class: 'btn', type: 'button', onclick: function () { go('ask', false, 'chat'); } }, [el('span', { html: I.chat, style: 'display:flex' }), 'Chat with us'])
            : el('button', { class: 'btn', type: 'button', onclick: function () { go('ask', false, 'email'); } }, [el('span', { html: I.mail, style: 'display:flex' }), 'Send us a message'])),
        C.chat && C.chat_open && !(S.chat && S.chat.key) ? el('button', { class: 'btn ghost', type: 'button', style: 'margin-top:8px', onclick: function () { go('ask', false, 'email'); } }, [el('span', { html: I.mail, style: 'display:flex' }), 'Email us instead']) : null,
        !C.chat_open && C.next_open ? el('p', { class: 'muted', style: 'margin:8px 0 0;text-align:center', text: 'We are back ' + C.next_open + '.' }) : null
      ]);
      askSlot.appendChild(askCard);
      if (C.docs_url) body.appendChild(el('p', { class: 'muted', style: 'text-align:center;margin:4px 0 0' }, [el('a', { href: C.docs_url, target: '_blank', rel: 'noopener', style: 'color:inherit', text: 'Visit the help center →' })]));
      frame(head, body);
    }

    function viewArticle() {
      var body = el('div', { class: 'body' }, [el('p', { class: 'muted', text: 'Loading…' })]);
      frame(smallHead('Help article'), body);
      api('GET', '/article/' + S.data).then(function (a) {
        body.innerHTML = '';
        var art = el('div', { class: 'card art' }, [el('h1', { text: a.title }), el('div', { html: a.html })]);
        var vote = el('div', { class: 'vote' }, ['Did this help?',
          el('button', { type: 'button', text: '👍 Yes', onclick: function () { voted(true); } }),
          el('button', { type: 'button', text: '👎 No', onclick: function () { voted(false); } })]);
        function voted(y) {
          api('POST', '/article/' + a.id + '/vote', { helpful: y }).catch(function () {});
          vote.innerHTML = '';
          vote.appendChild(el('span', { text: y ? 'Great! Glad it helped.' : 'Sorry about that.' }));
          if (!y) vote.appendChild(el('button', { type: 'button', text: 'Ask us', onclick: function () { go('ask', false, C.chat_open ? 'chat' : 'email'); } }));
        }
        art.appendChild(vote);
        body.appendChild(art);
        if (a.url) body.appendChild(el('p', { class: 'muted', style: 'text-align:center' }, [el('a', { href: a.url, target: '_blank', rel: 'noopener', style: 'color:inherit', text: 'Open in the help center' })]));
      }).catch(function (e) { body.innerHTML = ''; body.appendChild(el('div', { class: 'err', text: e.message })); });
    }

    /* ---------- Ask: start a chat or send a message ---------- */
    function viewAsk() {
      var mode = S.data === 'chat' && C.chat_open ? 'chat' : 'email';
      if (mode === 'email' && C.form && C.form.fields) return viewForm();
      var u = C.user || {};
      var err = el('div');
      var name = el('input', { class: 'i', id: 'mw-n', autocomplete: 'name', value: u.name || '' });
      var email = el('input', { class: 'i', id: 'mw-e', type: 'email', required: true, autocomplete: 'email', value: u.email || '' });
      var msg = el('textarea', { class: 'i', id: 'mw-m', required: true, placeholder: 'Type your question…' });
      if (S.prefill) { msg.value = S.prefill; S.prefill = ''; }
      var hp = el('input', { class: 'hp', name: 'website', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
      var btn = el('button', { class: 'btn', type: 'submit' }, [el('span', { html: I.chat, style: 'display:flex' }), 'Start chat']);
      var form = el('form', { novalidate: true, onsubmit: submit }, [
        S.teaser ? el('div', { class: 'msgs', style: 'margin-bottom:12px' }, [el('div', { class: 'm them', text: S.teaser })]) : null,
        err,
        C.ask_name ? el('div', { class: 'f' }, [el('label', { for: 'mw-n', text: 'Your name' }), name]) : null,
        el('div', { class: 'f' }, [el('label', { for: 'mw-e', text: 'Email' }), email, el('div', { class: 'muted', style: 'margin-top:4px', text: 'If the chat drops, we reply here.' })]),
        el('div', { class: 'f' }, [el('label', { for: 'mw-m', text: 'Message' }), msg]),
        hp, btn
      ]);
      frame(smallHead('Chat with us'), el('div', { class: 'body' }, [el('div', { class: 'card' }, [form])]));
      function submit(e) {
        e.preventDefault();
        err.innerHTML = '';
        if (!/^\S+@\S+\.\S+$/.test(email.value.trim())) { showErr(err, 'Please enter a valid email address.'); email.focus(); return; }
        if (!msg.value.trim()) { showErr(err, 'Please write your message.'); msg.focus(); return; }
        btn.disabled = true;
        api('POST', '/chat/start', { name: name.value, email: email.value, message: msg.value, page: location.href, website: hp.value }).then(function (d) {
          S.chat = { key: d.key };
          store.set(S.chat);
          S.messages = []; S.after = 0; S.ended = false; S.rated = null;
          absorb(d);
          go('chat', true);
          schedulePoll();
        }).catch(function (x) { btn.disabled = false; showErr(err, x.message); });
      }
    }
    function showErr(box, t) { box.innerHTML = ''; box.appendChild(el('div', { class: 'err', role: 'alert', text: t })); box.scrollIntoView && box.scrollIntoView({ block: 'nearest' }); }

    /* ---------- The support form (built in Settings → Support form) ---------- */
    function viewForm() {
      var F = C.form, u = C.user || {}, orders = C.orders || [];
      if (C.user && C.woo && !S.ordersAsked) {
        S.ordersAsked = true;
        api('GET', '/my-orders').then(function (d) { C.orders = d.orders || []; if (C.orders.length && S.view === 'ask') render(); }).catch(function () {});
      }
      var qs = {}; try { new URLSearchParams(location.search).forEach(function (v, k) { qs[k] = v; }); } catch (e) { qs = {}; }
      var topic = S.topic || '';
      var err = el('div');
      var hp = el('input', { class: 'hp', name: 'website', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
      var inputs = {};
      var boxes = [];
      var orderEl = null, productEl = null;
      function findOrder(n) { for (var i = 0; i < orders.length; i++) if (orders[i].number === n) return orders[i]; return null; }
      function fillProducts() {
        if (!productEl || productEl.tagName !== 'SELECT') return;
        var o = orderEl ? findOrder(orderEl.value) : null;
        productEl.innerHTML = '';
        productEl.appendChild(el('option', { value: '', text: o ? 'Choose a product' : 'Choose the order first' }));
        (o ? o.items : []).forEach(function (it) { productEl.appendChild(el('option', { value: it.name, text: it.name + (it.qty > 1 ? ' ×' + it.qty : '') })); });
        if (o && o.items.length === 1) productEl.value = o.items[0].name;
      }
      function control(f) {
        var id = 'mw-' + f.id, pre = f.param && qs[f.param] ? qs[f.param] : '';
        var base = { class: 'i', id: id };
        switch (f.type) {
          case 'name': return el('input', Object.assign(base, { autocomplete: 'name', value: u.name || '' }));
          case 'email': return el('input', Object.assign(base, { type: 'email', autocomplete: 'email', value: u.email || '' }));
          case 'message': var m = el('textarea', Object.assign(base, { placeholder: f.placeholder || 'How can we help?' })); if (S.prefill) { m.value = S.prefill; S.prefill = ''; } return m;
          case 'textarea': return el('textarea', Object.assign(base, { placeholder: f.placeholder || null, style: 'min-height:70px' }));
          case 'order':
            if (orders.length) {
              orderEl = el('select', Object.assign(base, { onchange: fillProducts }), [el('option', { value: '', text: 'Not about an order' })].concat(orders.map(function (o) {
                return el('option', { value: o.number, text: '#' + o.number + ' · ' + o.date + ' · ' + o.items.slice(0, 2).map(function (i) { return i.name; }).join(', ') });
              })));
            } else orderEl = el('input', Object.assign(base, { inputmode: 'numeric', placeholder: f.placeholder || '#1234', value: qs.order || '' }));
            return orderEl;
          case 'product':
            productEl = orders.length ? el('select', base) : el('input', Object.assign(base, { placeholder: f.placeholder || null }));
            return productEl;
          case 'files': return el('input', { type: 'file', id: id, multiple: true, accept: 'image/*,.heic,.pdf,.txt,.log,.csv,.json,.zip,.doc,.docx,.xls,.xlsx,.pptx,.odt,.rtf', style: 'font-size:13px' });
          case 'select': return el('select', base, [el('option', { value: '', text: f.placeholder || 'Choose…' })].concat(f.options.map(function (o) { return el('option', { value: o, text: o, selected: pre === o }); })));
          case 'radio': case 'checkbox':
            return el('div', { id: id }, f.options.map(function (o) { return el('label', { style: 'font-weight:400;display:flex;gap:6px;align-items:center' }, [el('input', { type: f.type, name: id, value: o, checked: pre === o }), o]); }));
          case 'consent': return el('label', { style: 'font-weight:400;display:flex;gap:6px;align-items:flex-start' }, [el('input', { type: 'checkbox', id: id, value: '1' }), f.label]);
          case 'hidden': return el('input', { type: 'hidden', id: id, value: pre || (f.param.charAt(0) === '=' ? f.param.slice(1) : '') });
          default:
            var t = { phone: 'tel', number: 'number', url: 'url', date: 'date' }[f.type] || 'text';
            return el('input', Object.assign(base, { type: t, placeholder: f.placeholder || null, value: pre }));
        }
      }
      var fieldEls = F.fields.map(function (f) {
        var c, box;
        if (f.type === 'heading') box = el('div', { class: 'f' }, [el('div', { style: 'font-weight:700', text: f.label })]);
        else if (f.type === 'paragraph') box = el('div', { class: 'f muted', text: f.label });
        else if (f.type === 'hidden') { c = control(f); box = el('div', { style: 'display:none' }, [c]); }
        else {
          c = control(f);
          box = el('div', { class: 'f' }, [
            f.type === 'consent' ? null : el('label', { for: 'mw-' + f.id, text: f.label + (f.required ? ' *' : '') }),
            c,
            f.help ? el('div', { class: 'muted', style: 'margin-top:3px', text: f.help }) : null
          ]);
        }
        if (c) inputs[f.id] = { f: f, c: c };
        boxes.push({ f: f, box: box });
        return box;
      });
      var topicBox = null;
      if (F.topics && F.topics.length) {
        topicBox = el('div', { class: 'f' }, [
          el('label', { text: F.settings.topics_label || 'What do you need help with?' }),
          el('div', { class: 'tl' }, F.topics.map(function (t) {
            // t.svg is fixed icon markup from the plugin (Icons::svg), never typed by anyone.
            var b = el('button', { type: 'button', 'aria-pressed': topic === t.id ? 'true' : 'false', onclick: function () { topic = t.id; S.topic = t.id; apply(); } },
              (t.svg ? [el('span', { class: 'ti', html: t.svg })] : []).concat([el('span', { class: 'tt', text: t.label })]));
            b._id = t.id;
            return b;
          }))
        ]);
      }
      var btn = el('button', { class: 'btn', type: 'submit' }, [el('span', { html: I.send, style: 'display:flex' }), F.settings.button || 'Send message']);
      var statusBox = el('div');
      function visible(f) { return !f.topics.length ? (!topicBox || !!topic) : f.topics.indexOf(topic) !== -1; }
      function apply() {
        if (topicBox) Array.prototype.forEach.call(topicBox.querySelectorAll('button'), function (b) {
          var on = b._id === topic;
          b.setAttribute('aria-pressed', on ? 'true' : 'false');
          b.style.background = on ? C.color : '#fff'; b.style.color = on ? '#fff' : C.color;
        });
        boxes.forEach(function (x) { x.box.style.display = x.f.type === 'hidden' || !visible(x.f) ? 'none' : ''; });
        btn.style.display = topicBox && !topic ? 'none' : '';
        var tc = null; (F.topics || []).forEach(function (t) { if (t.id === topic) tc = t; });
        statusBox.innerHTML = '';
        if (tc && tc.status_first && C.track) {
          statusBox.appendChild(el('div', { class: 'banner' }, ['Often the order status answers it. ', el('a', { href: '#', style: 'color:inherit;font-weight:600', text: 'Track my order', onclick: function (e) { e.preventDefault(); go('track'); } })]));
        }
      }
      var form = el('form', { novalidate: true, onsubmit: submit }, [err, topicBox, statusBox].concat(fieldEls, [hp, btn]));
      frame(smallHead(F.settings.title || 'Send us a message'), el('div', { class: 'body' }, [el('div', { class: 'card' }, [form])]));
      fillProducts();
      apply();
      function val(x) {
        var f = x.f, c = x.c;
        if (f.type === 'radio') { var r = c.querySelector('input:checked'); return r ? r.value : ''; }
        if (f.type === 'checkbox') return Array.prototype.map.call(c.querySelectorAll('input:checked'), function (i) { return i.value; });
        if (f.type === 'consent') return c.querySelector('input').checked ? '1' : '';
        if (f.type === 'files') return c.files;
        return (c.value || '').trim();
      }
      function submit(e) {
        e.preventDefault();
        err.innerHTML = '';
        if (topicBox && !topic) { showErr(err, 'Please choose what you need help with.'); return; }
        var fd = new FormData();
        for (var k in inputs) {
          var x = inputs[k];
          if (!visible(x.f) && x.f.type !== 'hidden') continue;
          var v = val(x);
          var empty = v === '' || (v && v.length === 0);
          if (x.f.required && empty && x.f.type !== 'files') { showErr(err, 'Please fill in "' + x.f.label + '".'); if (x.c.focus) x.c.focus(); return; }
          if (x.f.type === 'email' && !/^\S+@\S+\.\S+$/.test(v)) { showErr(err, 'Please enter a valid email address.'); x.c.focus(); return; }
          if (x.f.type === 'files') {
            var list = Array.prototype.slice.call(v || [], 0, 3);
            for (var i = 0; i < list.length; i++) { if (list[i].size > 5242880) { showErr(err, 'Files can be up to 5 MB.'); return; } fd.append('files[]', list[i]); }
            continue;
          }
          var sys = ['name', 'email', 'subject', 'message', 'order', 'product'].indexOf(x.f.type) !== -1;
          if (Array.isArray(v)) v.forEach(function (one) { fd.append('f[' + x.f.id + '][]', one); });
          else fd.append(sys ? x.f.type : 'f[' + x.f.id + ']', v);
        }
        fd.append('topic', topic); fd.append('page', location.href); fd.append('website', hp.value);
        btn.disabled = true;
        api('POST', '/contact', fd, true).then(function (d) { S.topic = ''; go('sent', true, d.reference); }).catch(function (x) { btn.disabled = false; showErr(err, x.message); });
      }
    }

    function viewSent() {
      frame(smallHead('Message sent'), el('div', { class: 'body' }, [el('div', { class: 'card ok' }, [
        el('div', { class: 'big', text: '✓' }),
        el('h3', { style: 'margin:0 0 6px', text: 'Thanks! We got your message.' }),
        el('p', { class: 'muted', text: 'We will reply by email' + (C.next_open ? ' when we are back (' + C.next_open + ')' : ' soon') + '. Your reference: ' + (S.data || '') }),
        el('button', { class: 'btn ghost', type: 'button', style: 'margin-top:12px', text: 'Back to start', onclick: function () { go('home', true); } })
      ])]));
    }

    /* ---------- Chat ---------- */
    function absorb(d) {
      (d.messages || []).forEach(function (m) {
        if (m.id > S.after) { S.messages.push(m); S.after = m.id; if (m.from === 'them' && !S.open) S.unread++; }
      });
      S.state = d.state; S.typing = !!d.typing; S.agent = d.agent; S.waiting = !!d.waiting; S.rated = d.rated || S.rated; S.email = d.email;
    }

    var chatBody = null, composer = null;
    function viewChat() {
      var title = S.agent && S.agent.name ? S.agent.name : 'Chat';
      var endBtn = S.state === 'live' ? el('button', { class: 'bk', type: 'button', title: 'End chat', 'aria-label': 'End chat', text: 'End', style: 'width:auto;padding:0 10px;font-size:13px', onclick: endChat }) : null;
      var head = el('div', { class: 'head small' }, [
        el('button', { class: 'bk', type: 'button', 'aria-label': 'Back', html: I.back, onclick: function () { go('home', true); } }),
        S.agent && S.agent.avatar ? el('img', { src: S.agent.avatar, alt: '', style: 'width:28px;height:28px;border-radius:50%' }) : null,
        el('span', { class: 't', text: title }), endBtn,
        el('button', { class: 'x', type: 'button', 'aria-label': 'Close', html: I.close, onclick: close })
      ]);
      chatBody = el('div', { class: 'body', 'aria-live': 'polite' });
      var list = el('div', { class: 'msgs' });
      var lastWho = null;
      S.messages.forEach(function (m) {
        if (m.from === 'them' && m.who && m.who.name !== lastWho) {
          list.appendChild(el('div', { class: 'who' }, [m.who.avatar ? el('img', { src: m.who.avatar, alt: '' }) : null, m.who.name]));
        }
        lastWho = m.from === 'them' && m.who ? m.who.name : null;
        var b = el('div', { class: 'm ' + m.from, html: m.html });
        if (m.files && m.files.length) b.appendChild(el('div', { class: 'files' }, m.files.map(function (f) { return el('a', { href: f.url, target: '_blank', rel: 'noopener', text: '📎 ' + f.name }); })));
        list.appendChild(b);
        if (m.choices && m.choices.length && S.state !== 'ended') list.appendChild(el('div', { class: 'choices', role: 'group', 'aria-label': 'Pick an answer' }, m.choices.map(function (c) {
          return el('button', { type: 'button', text: c, onclick: function () { ta.value = c; doSend(); } });
        })));
      });
      if (S.waiting && S.state === 'live') list.appendChild(el('div', { class: 'sys', text: 'Thanks for waiting. If we miss you here, we will reply to ' + (S.email || 'your email') + '.' }));
      if (S.typing) list.appendChild(el('div', { class: 'typing', 'aria-label': 'Typing' }, [el('i'), el('i'), el('i')]));
      if (S.state === 'ended') {
        list.appendChild(el('div', { class: 'sys', text: 'This chat has ended. We will email you if we reply.' }));
        if (C.csat && !S.rated && !S.closedByTeam) {
          list.appendChild(el('div', { class: 'card', style: 'margin-top:8px;text-align:center' }, [
            el('div', { style: 'font-weight:600', text: 'How was the help?' }),
            el('div', { class: 'rate' }, [['great', '😃', 'Great'], ['okay', '😐', 'Okay'], ['bad', '😞', 'Not good']].map(function (r) {
              return el('button', { type: 'button', 'aria-label': r[2], title: r[2], text: r[1], onclick: function () { rate(r[0]); } });
            }))
          ]));
        } else if (S.rated) list.appendChild(el('div', { class: 'sys', text: 'Thanks for your rating!' }));
        list.appendChild(el('button', { class: 'btn ghost', type: 'button', style: 'margin-top:10px', text: 'Start a new conversation', onclick: function () { store.set(null); S.chat = null; S.messages = []; S.after = 0; go('home', true); } }));
      }
      chatBody.appendChild(list);
      var ta = el('textarea', { rows: '1', placeholder: S.state === 'ended' ? 'Write to reopen the conversation…' : 'Type a message…', 'aria-label': 'Message' });
      var send = el('button', { type: 'button', 'aria-label': 'Send', html: I.send, disabled: true, onclick: doSend });
      ta.addEventListener('input', function () {
        send.disabled = !ta.value.trim();
        ta.style.height = 'auto'; ta.style.height = Math.min(120, ta.scrollHeight) + 'px';
        if (S.chat && Date.now() - typingSent > 4000) { typingSent = Date.now(); api('POST', '/chat/typing', { key: S.chat.key }).catch(function () {}); }
      });
      ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); doSend(); } });
      var pick = el('input', { type: 'file', accept: 'image/*,.heic,.pdf,.txt,.log,.csv,.json,.zip,.doc,.docx,.xls,.xlsx,.pptx,.odt,.ods,.rtf', style: 'display:none', 'aria-hidden': 'true' });
      var att = C.chat_files ? el('button', { class: 'att', type: 'button', title: 'Attach a photo or file', 'aria-label': 'Attach a photo or file', html: I.clip, onclick: function () { pick.click(); } }) : null;
      var fileNote = el('div', { class: 'pending-file', style: 'display:none' });
      pick.addEventListener('change', function () {
        var f = pick.files[0];
        if (!f) return;
        if (f.size > 5242880) { pick.value = ''; chatBody.appendChild(el('div', { class: 'err', text: 'Files can be up to 5 MB.' })); return; }
        S.chatFile = f;
        fileNote.innerHTML = ''; fileNote.style.display = 'flex';
        fileNote.append('📎 ' + f.name, el('button', { type: 'button', 'aria-label': 'Remove file', text: '×', onclick: function () { S.chatFile = null; pick.value = ''; fileNote.style.display = 'none'; send.disabled = !ta.value.trim(); } }));
        send.disabled = false;
      });
      composer = el('div', {}, [fileNote, el('div', { class: 'comp' }, [att, pick, ta, send])]);
      if (S.chatFile) { fileNote.style.display = 'flex'; fileNote.append('📎 ' + S.chatFile.name); send.disabled = false; }
      var keepDraft = panel && panel.querySelector('.comp textarea');
      if (keepDraft) { ta.value = keepDraft.value; send.disabled = !ta.value.trim(); }
      var hadFocus = keepDraft && root.activeElement === keepDraft;
      frame(head, chatBody, composer);
      chatBody.scrollTop = chatBody.scrollHeight;
      if (hadFocus || !keepDraft) ta.focus();
      function doSend() {
        var text = ta.value.trim();
        var f = S.chatFile;
        if ((!text && !f) || !S.chat) return;
        ta.value = ''; send.disabled = true; typingSent = 0; S.chatFile = null;
        S.messages.push({ id: 0, from: 'me', html: escapeHtml(text).replace(/\n/g, '<br>') + (f ? (text ? '<br>' : '') + '📎 ' + escapeHtml(f.name) : '') });
        viewChat();
        var payload = { key: S.chat.key, body: text, after: S.after }, form = false;
        if (f) { form = new FormData(); Object.keys(payload).forEach(function (k) { form.append(k, payload[k]); }); form.append('file', f); payload = form; }
        api('POST', '/chat/send', payload, !!form).then(function (d) {
          S.messages = S.messages.filter(function (m) { return m.id; });
          absorb(d); viewChat(); schedulePoll();
        }).catch(function (e) {
          S.messages = S.messages.filter(function (m) { return m.id; });
          viewChat();
          chatBody.appendChild(el('div', { class: 'err', text: e.message }));
        });
      }
    }
    function escapeHtml(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function endChat() {
      if (!S.chat) return;
      api('POST', '/chat/end', { key: S.chat.key, after: S.after }).then(function (d) { absorb(d); render(); }).catch(function () {});
    }
    function rate(r) {
      S.rated = r;
      api('POST', '/chat/rate', { key: S.chat.key, rating: r }).catch(function () {});
      render();
    }

    function poll() {
      if (!S.chat || !S.chat.key) return;
      api('GET', '/chat/poll?key=' + encodeURIComponent(S.chat.key) + '&after=' + S.after).then(function (d) {
        var before = S.messages.length, typing = S.typing, state = S.state;
        absorb(d);
        if (S.open && S.view === 'chat' && (S.messages.length !== before || typing !== S.typing || state !== S.state)) viewChat();
        if (!S.open) renderLauncher();
        schedulePoll();
      }).catch(function (e) {
        if (/not available/i.test(e.message)) { store.set(null); S.chat = null; return; }
        // The chat was merged with another conversation: it is closed and continues by email. Say so and stop asking.
        if (/has ended/i.test(e.message)) {
          S.state = 'ended'; S.typing = false; S.closedByTeam = true;
          if (S.open && S.view === 'chat') viewChat();
          return;
        }
        schedulePoll(15000);
      });
    }
    function schedulePoll(ms) {
      clearTimeout(pollTimer);
      if (!S.chat || !S.chat.key) return;
      if (S.state === 'ended' && !S.open) return;
      var wait = ms || (S.open && S.view === 'chat' ? (S.state === 'ended' ? 15000 : 3000) : 12000);
      if (document.hidden) wait = Math.max(wait, 30000);
      pollTimer = setTimeout(poll, wait);
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden) schedulePoll(500); });

    /* ---------- Track my order ---------- */
    function viewTrack() {
      var u = C.user || {};
      var err = el('div');
      var email = el('input', { class: 'i', id: 'mw-te', type: 'email', autocomplete: 'email', value: u.email || '' });
      var num = el('input', { class: 'i', id: 'mw-tn', inputmode: 'numeric', placeholder: 'e.g. 1042' });
      var hp = el('input', { class: 'hp', name: 'website', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
      var btn = el('button', { class: 'btn', type: 'submit', text: 'Find my order' });
      var form = el('form', { novalidate: true, onsubmit: function (e) {
        e.preventDefault(); err.innerHTML = '';
        if (!num.value.trim() || !/^\S+@\S+\.\S+$/.test(email.value.trim())) { err.appendChild(el('div', { class: 'err', role: 'alert', text: 'Enter your order number and the email you ordered with.' })); return; }
        btn.disabled = true;
        api('POST', '/order/lookup', { email: email.value.trim(), number: num.value.trim(), website: hp.value }).then(function (d) {
          S.order = d.order; S.orderToken = d.token; go('order', true);
        }).catch(function (x) { btn.disabled = false; err.appendChild(el('div', { class: 'err', role: 'alert', text: x.message })); });
      } }, [err,
        el('div', { class: 'f' }, [el('label', { for: 'mw-tn', text: 'Order number' }), num]),
        el('div', { class: 'f' }, [el('label', { for: 'mw-te', text: 'Email used for the order' }), email]), hp, btn,
        el('p', { class: 'muted', style: 'margin:10px 0 0;text-align:center', text: 'You find the order number in your confirmation email.' })]);
      frame(smallHead('Track my order'), el('div', { class: 'body' }, [el('div', { class: 'card' }, [form])]));
    }

    function viewOrder() {
      var o = S.order;
      if (!o) { go('track', true); return; }
      var body = el('div', { class: 'body' });
      var note = el('div');
      if (S.orderMsg) { note.appendChild(el('div', { class: 'okmsg', role: 'status', text: S.orderMsg })); S.orderMsg = ''; }
      body.appendChild(note);
      var card = el('div', { class: 'card' }, [
        el('div', { style: 'display:flex;justify-content:space-between;align-items:center' }, [el('b', { text: 'Order #' + o.number }), el('span', { class: 'pill', text: o.status })]),
        o.steps && o.steps.length ? el('div', { class: 'steps' }, o.steps.map(function (s) { return el('div', { class: s.done ? 'on' : '', text: s.label }); })) : null,
        el('div', { style: 'margin-top:8px' }, [
          el('div', { class: 'kv' }, [el('span', { text: 'Ordered' }), el('span', { text: o.date })]),
          el('div', { class: 'kv' }, [el('span', { text: 'Total' }), el('span', { text: o.total })]),
          o.refunded ? el('div', { class: 'kv' }, [el('span', { text: 'Refunded' }), el('span', { text: o.refunded })]) : null
        ].concat(o.items.map(function (i) { return el('div', { class: 'kv' }, [el('span', { text: i.name }), el('span', { text: '× ' + i.qty })]); })))
      ]);
      body.appendChild(card);
      if (o.tracking && o.tracking.length) body.appendChild(el('div', { class: 'card' }, [el('div', { class: 'lbl', text: 'Tracking' })].concat(o.tracking.map(function (t) {
        return el('div', { class: 'kv' }, [el('span', { text: t.provider || 'Courier' }), t.url ? el('a', { href: t.url, target: '_blank', rel: 'noopener', style: 'color:var(--c)', text: t.number }) : el('span', { text: t.number })]);
      }))));
      if (o.pay_url) body.appendChild(el('a', { class: 'btn', href: o.pay_url, style: 'text-decoration:none;margin-bottom:12px', text: 'Pay for this order' }));
      if (o.downloads && o.downloads.length) body.appendChild(el('div', { class: 'card' }, [el('div', { class: 'lbl', text: 'Downloads' })].concat(o.downloads.map(function (d) {
        return el('div', { class: 'kv' }, [d.url ? el('a', { href: d.url, style: 'color:var(--c)', text: d.product }) : el('span', { text: d.product }), el('span', { class: 'muted', text: d.expired ? 'expired' : (d.remaining === 'unlimited' ? 'unlimited' : d.remaining + ' left') + (d.expires && d.expires !== 'never' ? ' · until ' + d.expires : '') })]);
      })).concat(o.signed_in ? [] : [el('p', { class: 'muted', style: 'margin:6px 0 0;font-size:13px', text: 'Download links are in your order email, or sign in to your account.' })])));
      if (o.notes && o.notes.length) body.appendChild(el('div', { class: 'card' }, [el('div', { class: 'lbl', text: 'Updates from us' })].concat(o.notes.map(function (n) { return el('p', { style: 'margin:0 0 6px;font-size:14px', text: n }); }))));
      var acts = el('div', { class: 'card' }, [el('div', { class: 'lbl', text: 'Need something?' })]);
      acts.appendChild(el('button', { class: 'btn', type: 'button', onclick: function () { S.prefill = 'About order #' + o.number + ': '; go('ask', false, C.chat_open ? 'chat' : 'email'); } }, [el('span', { html: I.chat, style: 'display:flex' }), 'Ask us about this order']));
      body.appendChild(acts);
      var head = el('div', { class: 'head small' }, [
        el('button', { class: 'bk', type: 'button', 'aria-label': 'Back', html: I.back, onclick: function () { go('home', true); } }),
        el('span', { class: 't', text: 'Your order' }),
        el('button', { class: 'x', type: 'button', 'aria-label': 'Close', html: I.close, onclick: close })
      ]);
      frame(head, body);
    }

    // Resume a chat from an earlier page.
    if (S.chat && S.chat.key) poll();

    // Let the site open the widget: <a href="#mellodesk-help"> or window.MelloDesk.open('chat'|'email')
    window.MelloDesk = { open: function (what) { what === 'chat' || what === 'email' ? open('ask', what) : (what === 'track' ? open('track') : open()); }, close: close };
    document.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[href="#mellodesk-help"],a[href="#mellodesk-chat"],a[href="#mellodesk-track"]');
      if (a) { e.preventDefault(); var h = a.getAttribute('href'); window.MelloDesk.open(h === '#mellodesk-chat' ? 'chat' : (h === '#mellodesk-track' ? 'track' : null)); }
    });
  }
})();
