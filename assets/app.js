/* BillSwipe client. One page, hash routes, JSON API. No libraries. */
(function () {
  'use strict';

  var root = document.getElementById('app');
  var BASE = root.getAttribute('data-base') || '';
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  var S = {
    me: null, csrf: '', cfg: { currency: 'USD', joinTiers: [], topupTiers: [], membershipFee: 2500, serviceRate: 0.025, provider: 'demo' },
    balance: 0, deck: [], counts: {}, group: '', skipped: 0, busy: false, boredom: 62, installEvt: null, route: '', stack: [], renderId: 0, offline: !navigator.onLine, installDismissed: false
  };
  var el = {};

  /* ---------- tiny helpers ---------- */
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  var moneyFmt = null, moneyCur = '';
  function money(cents) {
    if (!moneyFmt || moneyCur !== S.cfg.currency) {
      moneyCur = S.cfg.currency;
      try { moneyFmt = new Intl.NumberFormat('en-US', { style: 'currency', currency: moneyCur }); }
      catch (e) { moneyFmt = { format: function (n) { return moneyCur + ' ' + n.toFixed(2); } }; }
    }
    return moneyFmt.format(cents / 100);
  }
  function feeFor(c) { return Math.round(c * S.cfg.serviceRate); }
  function utcDate(str) { return new Date(String(str).replace(' ', 'T') + (String(str).length > 10 ? 'Z' : 'T00:00:00Z')); }
  function shortDate(str) { return utcDate(str).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }); }
  function daysLeft(due) {
    var n = new Date();
    var today = Date.UTC(n.getUTCFullYear(), n.getUTCMonth(), n.getUTCDate());
    return Math.round((utcDate(due).getTime() - today) / 86400000);
  }
  function dueText(d) { return d < 0 ? 'Past due' : d === 0 ? 'Due today' : d === 1 ? 'Due tomorrow' : 'Due in ' + d + ' days'; }
  function dueClass(d) { return d <= 2 ? 'urgent' : d <= 5 ? 'soon' : ''; }
  function vibrate(ms) { try { if (navigator.vibrate) navigator.vibrate(ms); } catch (e) {} }
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  var toastTimer;
  function toast(msg, bad) {
    var t = el.toast;
    if (!t) return;
    t.textContent = msg;
    t.className = 'toast on' + (bad ? ' bad' : '');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove('on'); }, 3600);
  }

  async function api(path, opts) {
    opts = opts || {};
    var init = { method: opts.method || 'GET', headers: { 'Accept': 'application/json', 'X-CSRF-Token': S.csrf }, credentials: 'same-origin' };
    if (opts.json !== undefined) {
      init.method = opts.method || 'POST';
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(opts.json);
    }
    if (opts.form) { init.method = 'POST'; init.body = opts.form; }
    var res;
    try { res = await fetch(BASE + '/api/' + path, init); }
    catch (e) { var oe = new Error('You are offline or the server cannot be reached.'); oe.offline = true; throw oe; }
    var data;
    try { data = await res.json(); } catch (e) { data = { ok: false, error: 'The server sent an unexpected reply.' }; }
    if (!data.ok) {
      if (res.status === 401 && S.me) { S.me = null; buildShell(); go('login'); }
      if (data.code === 'csrf') { try { var m = await fetch(BASE + '/api/me', { credentials: 'same-origin' }); var mj = await m.json(); if (mj.csrf) S.csrf = mj.csrf; } catch (e) {} }
      var err = new Error(data.error || 'Something went wrong.');
      err.status = res.status; err.data = data;
      throw err;
    }
    return data;
  }

  function setBusy(btn, on, label) {
    if (!btn) return;
    if (on) { btn.dataset.label = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spin" aria-hidden="true"></span>' + esc(label || 'Working'); }
    else { btn.disabled = false; if (btn.dataset.label) btn.innerHTML = btn.dataset.label; }
  }

  /* ---------- icons ---------- */
  var ICON = {
    swipe: '<path d="M12 3l9 5-9 5-9-5 9-5z"/><path d="M3 13l9 5 9-5"/>',
    receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
    wallet: '<rect x="3" y="6" width="18" height="14" rx="3"/><path d="M16 14h2M3 10h18"/>',
    user: '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/>',
    plus: '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>',
    list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
    shield: '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
    cash: '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="3"/>',
    join: '<path d="M12 3l2.6 5.6 6.1.7-4.5 4.2 1.2 6L12 16.5 6.6 19.5l1.2-6L3.3 9.3l6.1-.7z"/>',
    back: '<path d="M15 5l-7 7 7 7"/>',
    gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>'
  };
  function icon(n) { return '<svg viewBox="0 0 24 24" aria-hidden="true">' + ICON[n] + '</svg>'; }

  /* ---------- routing ---------- */
  var AUTH = ['login', 'register', 'register-poster', 'register-billionaire'];
  var ROLE_ROUTES = {
    billionaire: ['join', 'deck', 'receipts', 'wallet', 'account'],
    poster: ['post', 'mybills', 'account'],
    admin: ['review', 'payouts', 'account']
  };
  function home() {
    if (!S.me) return 'login';
    if (S.me.role === 'billionaire') return S.me.joined ? 'deck' : 'join';
    if (S.me.role === 'poster') return 'post';
    return 'review';
  }
  function go(name) {
    if (location.hash === '#' + name) route(); else location.hash = name;
  }
  function currentName() { return (location.hash || '').replace('#', '').split('?')[0]; }

  function route() {
    var name = currentName();
    if (!S.me) {
      if (AUTH.indexOf(name) === -1 && name !== 'settings') { return go('login'); }
    } else {
      if (name === 'settings') { return go('account'); }
      var allowed = ROLE_ROUTES[S.me.role] || [];
      if (name === 'home' || allowed.indexOf(name) === -1) { return go(home()); }
      if (S.me.role === 'billionaire' && !S.me.joined && name !== 'join' && name !== 'account') { return go('join'); }
      if (S.me.role === 'billionaire' && S.me.joined && name === 'join') { return go('deck'); }
    }
    S.route = name;
    var st = S.stack;
    if (st.length > 1 && st[st.length - 2] === name) st.pop(); else if (st[st.length - 1] !== name) st.push(name);
    if (st.length > 12) st.shift();
    S.renderId++;
    renderNav();
    var rid = S.renderId;
    el.view.scrollTop = 0;
    var fn = VIEWS[name] || VIEWS[AUTH.indexOf(name) > -1 ? 'auth' : 'login'];
    Promise.resolve(fn(name, rid)).catch(function (e) {
      if (rid !== S.renderId) return;
      el.view.innerHTML = '<div class="emptybox"><b>' + esc(e.offline ? 'You are offline' : 'That did not load') + '</b><span>' + esc(e.message) + '</span><button class="btn small" id="retry" type="button">Try again</button></div>';
      var r = document.getElementById('retry');
      if (r) r.addEventListener('click', route);
    });
  }
  window.addEventListener('hashchange', route);

  /* ---------- shell ---------- */
  function buildShell() {
    root.innerHTML =
      '<header class="apptop"><div class="topl" id="topLeft"></div><div class="topr" id="topRight"></div></header>' +
      '<div class="banners" id="banners"></div>' +
      '<main class="view" id="view" tabindex="-1"></main>' +
      '<nav class="bnav" id="nav" aria-label="Main" hidden></nav>' +
      '<div class="toast" id="toast" role="status" aria-live="polite"></div>' +
      '<canvas class="confetti" id="confetti" hidden aria-hidden="true"></canvas>';
    el.view = document.getElementById('view');
    el.nav = document.getElementById('nav');
    el.toast = document.getElementById('toast');
    el.top = document.getElementById('topRight');
    el.topl = document.getElementById('topLeft');
    el.banners = document.getElementById('banners');
    el.canvas = document.getElementById('confetti');
    renderTop(); renderBanners();
  }

  function goBack() {
    if (!S.me && S.route === 'login') { location.href = BASE + '/'; return; }
    if (S.stack.length > 1) history.back(); else go(home());
  }
  function renderTop() {
    if (!el.top || !el.topl) return;
    var showBack = !S.me ? true : (S.route && S.route !== home());
    el.topl.innerHTML = (showBack ? '<button class="iconbtn" id="backBtn" type="button" aria-label="Go back">' + icon('back') + '</button>' : '') +
      '<a class="logo" href="#home" aria-label="BillSwipe home">Bill<b>Swipe</b></a>';
    var right = '';
    if (S.me && S.me.role === 'billionaire' && S.me.joined) {
      right += '<button class="chipbtn" id="walletChip" type="button" aria-label="Wallet balance, open wallet"><small>Wallet</small>' + esc(money(S.balance)) + '</button>';
    }
    right += '<button class="iconbtn" id="settingsBtn" type="button" aria-label="Settings">' + icon('gear') + '</button>';
    el.top.innerHTML = right;
    var bb = document.getElementById('backBtn'); if (bb) bb.addEventListener('click', goBack);
    var wc = document.getElementById('walletChip'); if (wc) wc.addEventListener('click', function () { go('wallet'); });
    document.getElementById('settingsBtn').addEventListener('click', function () { go(S.me ? 'account' : 'settings'); });
  }

  function renderNav() {
    if (!el.nav) return;
    var items = [];
    if (S.me) {
      if (S.me.role === 'billionaire') items = S.me.joined
        ? [['deck', 'Swipe', 'swipe'], ['receipts', 'Receipts', 'receipt'], ['wallet', 'Wallet', 'wallet'], ['account', 'Settings', 'gear']]
        : [['join', 'Join', 'join'], ['account', 'Settings', 'gear']];
      else if (S.me.role === 'poster') items = [['post', 'Post a bill', 'plus'], ['mybills', 'My bills', 'list'], ['account', 'Settings', 'gear']];
      else items = [['review', 'Review', 'shield'], ['payouts', 'Payouts', 'cash'], ['account', 'Settings', 'gear']];
    }
    el.nav.hidden = !items.length;
    el.nav.innerHTML = items.map(function (i) {
      return '<a href="#' + i[0] + '"' + (S.route === i[0] ? ' aria-current="page"' : '') + '>' + icon(i[2]) + '<span>' + i[1] + '</span></a>';
    }).join('');
    renderTop();
  }

  function renderBanners() {
    if (!el.banners) return;
    var h = '';
    if (S.offline) h += '<div class="banner warn"><span>You are offline. Reconnect to swipe or pay.</span></div>';
    if (S.cfg.provider === 'demo' && S.me) h += '<div class="banner"><span>Demo mode: payments are simulated.</span></div>';
    if (S.installEvt && !S.installDismissed && S.me) h += '<div class="banner"><span>Install BillSwipe on your phone</span><span><button id="bnInstall" type="button">Install</button><button id="bnClose" type="button" aria-label="Dismiss">Later</button></span></div>';
    el.banners.innerHTML = h;
    var i = document.getElementById('bnInstall'), c = document.getElementById('bnClose');
    if (i) i.addEventListener('click', doInstall);
    if (c) c.addEventListener('click', function () { S.installDismissed = true; lsSet('bs_install_dismissed', '1'); renderBanners(); });
  }
  window.addEventListener('online', function () { S.offline = false; renderBanners(); toast('Back online.'); });
  window.addEventListener('offline', function () { S.offline = true; renderBanners(); });

  /* ---------- install (PWA) ---------- */
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); S.installEvt = e; renderBanners(); if (S.route === 'account') route(); });
  window.addEventListener('appinstalled', function () { S.installEvt = null; renderBanners(); toast('BillSwipe is installed.'); });
  async function doInstall() {
    if (!S.installEvt) return;
    S.installEvt.prompt();
    try { await S.installEvt.userChoice; } catch (e) {}
    S.installEvt = null; renderBanners();
  }
  function isStandalone() { return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true; }
  function isIos() { return /iphone|ipad|ipod/i.test(navigator.userAgent); }

  /* ---------- confetti ---------- */
  function confetti() {
    if (reduceMotion || !el.canvas) return;
    var c = el.canvas, ctx = c.getContext('2d');
    c.hidden = false;
    var dpr = window.devicePixelRatio || 1;
    c.width = c.clientWidth * dpr; c.height = c.clientHeight * dpr;
    var colors = ['#ff7a1a', '#f5f6f8', '#2fd08a', '#ffb066'];
    var ps = [];
    for (var i = 0; i < 70; i++) {
      ps.push({ x: c.width / 2, y: c.height * 0.68, vx: (Math.random() - 0.5) * 16 * dpr, vy: (-9 - Math.random() * 11) * dpr, s: (5 + Math.random() * 6) * dpr, r: Math.random() * 6, vr: (Math.random() - 0.5) * 0.4, c: colors[i % colors.length] });
    }
    var start = performance.now();
    (function tick(now) {
      var t = now - start;
      ctx.clearRect(0, 0, c.width, c.height);
      ps.forEach(function (p) {
        p.vy += 0.45 * dpr; p.x += p.vx; p.y += p.vy; p.r += p.vr;
        ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.r); ctx.globalAlpha = Math.max(0, 1 - t / 1400);
        ctx.fillStyle = p.c; ctx.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2); ctx.restore();
      });
      if (t < 1400) requestAnimationFrame(tick); else { ctx.clearRect(0, 0, c.width, c.height); c.hidden = true; }
    })(start);
  }

  function countUp(node, to, ms) {
    if (!node) return;
    if (reduceMotion) { node.textContent = money(to); return; }
    var from = 0, t0 = performance.now();
    (function step(now) {
      var p = Math.min(1, (now - t0) / ms), e = 1 - Math.pow(1 - p, 3);
      node.textContent = money(Math.round(from + (to - from) * e));
      if (p < 1) requestAnimationFrame(step);
    })(t0);
  }

  function skeleton(n, tall) {
    var h = '<div class="stack">';
    for (var i = 0; i < n; i++) h += '<div class="skel' + (tall ? ' tall' : '') + '"></div>';
    return h + '</div>';
  }

  /* ================= VIEWS ================= */
  var VIEWS = {};

  /* ----- auth ----- */
  VIEWS.login = VIEWS.register = VIEWS['register-poster'] = VIEWS['register-billionaire'] = VIEWS.auth = function (name) {
    var reg = name.indexOf('register') === 0;
    var pre = name === 'register-billionaire' ? 'billionaire' : name === 'register-poster' ? 'poster' : '';
    el.view.innerHTML =
      '<div class="stack">' +
      '<div><p class="eyebrow">' + (reg ? 'Join BillSwipe' : 'Welcome back') + '</p>' +
      '<h2 class="h">' + (reg ? 'Create your account' : 'Log in') + '</h2>' +
      '<p class="sub">' + (reg ? 'Free to join. Billionaires add a joining deposit next.' : 'Pick up where you left off.') + '</p></div>' +
      '<div class="seg" role="tablist" aria-label="Log in or create an account">' +
      '<button type="button" role="tab" id="tabLogin" aria-selected="' + (!reg) + '">Log in</button>' +
      '<button type="button" role="tab" id="tabReg" aria-selected="' + reg + '">Create account</button></div>' +
      '<form id="authForm" class="stack" novalidate>' +
      (reg ? '<fieldset class="rolepick" aria-label="What brings you here"><legend class="lbl">What brings you here?</legend>' +
        '<label class="role"><input type="radio" name="role" value="poster"' + (pre !== 'billionaire' ? ' checked' : '') + '><b>I have a bill</b><span>Post it and wait for a swipe.</span></label>' +
        '<label class="role"><input type="radio" name="role" value="billionaire"' + (pre === 'billionaire' ? ' checked' : '') + '><b>I want to pay bills</b><span>Join as a billionaire and swipe right.</span></label></fieldset>' +
        '<div class="field"><label for="f-name">Your name</label><input id="f-name" name="name" type="text" autocomplete="name" maxlength="60" required></div>' : '') +
      '<div class="field"><label for="f-email">Email</label><input id="f-email" name="email" type="email" autocomplete="email" inputmode="email" required></div>' +
      '<div class="field"><label for="f-pw">Password</label><input id="f-pw" name="password" type="password" autocomplete="' + (reg ? 'new-password' : 'current-password') + '" minlength="8" required>' +
      (reg ? '<span class="help">At least 8 characters.</span>' : '') + '</div>' +
      '<p class="err" id="authErr" role="alert"></p>' +
      '<button class="btn block" type="submit">' + (reg ? 'Create account' : 'Log in') + '</button></form></div>';

    document.getElementById('tabLogin').addEventListener('click', function () { go('login'); });
    document.getElementById('tabReg').addEventListener('click', function () { go('register'); });
    var form = document.getElementById('authForm');
    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      var err = document.getElementById('authErr'), btn = form.querySelector('button[type=submit]');
      err.textContent = '';
      var fd = new FormData(form), payload = {};
      fd.forEach(function (v, k) { payload[k] = v; });
      setBusy(btn, true, reg ? 'Creating account' : 'Logging in');
      try {
        var r = await api(reg ? 'register' : 'login', { json: payload });
        applyMe(r);
        buildShell();
        toast(reg ? 'Welcome to BillSwipe.' : 'Welcome back.');
        go(home());
      } catch (ex) { err.textContent = ex.message; setBusy(btn, false); }
    });
  };

  /* ----- billionaire: join ----- */
  VIEWS.join = function () {
    var tiers = S.cfg.joinTiers, fee = S.cfg.membershipFee, sel = tiers[1] || tiers[0];
    el.view.innerHTML =
      '<div class="stack"><div><p class="eyebrow">Members only</p><h2 class="h">Join the billionaires</h2>' +
      '<p class="sub">Make a joining deposit. A one-time ' + esc(money(fee)) + ' membership fee comes out of it. The rest becomes your wallet balance, ready to swipe.</p></div>' +
      '<fieldset class="opts" aria-label="Joining deposit">' + tiers.map(function (t) {
        return '<label class="opt"><input type="radio" name="tier" value="' + t + '"' + (t === sel ? ' checked' : '') + '>' + esc(money(t).replace(/\.00$/, '')) + '</label>';
      }).join('') + '</fieldset>' +
      '<div class="breakdown" id="joinBreak"></div>' +
      '<p class="err" id="joinErr" role="alert"></p>' +
      '<button class="btn block" id="joinGo" type="button">Continue to payment</button>' +
      '<p class="sub">' + (S.cfg.provider === 'demo' ? 'Demo mode: the next screen is a simulated checkout. Nothing is charged.' : 'You will pay on our payment partner\'s secure page. We never see your card, bank or phone details.') + '</p></div>';
    function draw() {
      var t = Number(document.querySelector('input[name=tier]:checked').value);
      document.getElementById('joinBreak').innerHTML =
        '<div class="ln"><span>Joining deposit</span><span>' + esc(money(t)) + '</span></div>' +
        '<div class="ln"><span>One-time membership fee</span><span>-' + esc(money(Math.min(fee, t))) + '</span></div>' +
        '<div class="ln total"><span>Wallet starts at</span><span>' + esc(money(t - Math.min(fee, t))) + '</span></div>';
    }
    draw();
    el.view.querySelectorAll('input[name=tier]').forEach(function (r) { r.addEventListener('change', draw); });
    document.getElementById('joinGo').addEventListener('click', function () { startCheckout('join', Number(document.querySelector('input[name=tier]:checked').value), this, document.getElementById('joinErr')); });
  };

  async function startCheckout(purpose, amount, btn, errNode) {
    setBusy(btn, true, 'Opening checkout');
    try {
      var r = await api('wallet/checkout', { json: { purpose: purpose, amount_cents: amount } });
      location.href = r.checkout_url;
    } catch (ex) { if (errNode) errNode.textContent = ex.message; else toast(ex.message, true); setBusy(btn, false); }
  }

  /* ----- billionaire: deck ----- */
  var drag = { top: null };
  VIEWS.deck = async function (name, rid) {
    el.view.innerHTML = skeleton(1, true);
    var r;
    try { r = await api('deck' + (S.group ? '?group=' + encodeURIComponent(S.group) : '')); }
    catch (e) { if (S.group && e.status === 400) { S.group = ''; lsSet('bs_group', ''); return route(); } throw e; }
    if (rid !== S.renderId) return;
    S.deck = r.bills; S.skipped = r.skipped; S.balance = r.balance; S.counts = r.counts || {}; renderTop();
    var totalCount = 0, groupNames = Object.keys(S.cfg.groups || {});
    groupNames.forEach(function (g) { totalCount += S.counts[g] || 0; });
    var chips = '<div class="chipbar" role="group" aria-label="Filter bills by category"><button type="button" class="fchip" data-g="" aria-pressed="' + (S.group === '') + '">All <i>' + totalCount + '</i></button>' +
      groupNames.map(function (g) { return '<button type="button" class="fchip" data-g="' + esc(g) + '" aria-pressed="' + (S.group === g) + '">' + esc(g) + ' <i>' + (S.counts[g] || 0) + '</i></button>'; }).join('') + '</div>';
    el.view.innerHTML =
      '<div class="stack">' + chips + '<div class="meter"><div class="meter-top"><span>Your boredom level</span><strong id="bLabel"></strong></div>' +
      '<div class="bar" role="progressbar" aria-label="Boredom level" aria-valuemin="0" aria-valuemax="100" id="bBar"><i id="bFill"></i></div></div>' +
      '<div class="stage" id="stage"></div>' +
      '<div class="controls"><div class="ctl"><button class="round no" id="btnPass" type="button" aria-label="Pass on this bill"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5l14 14M19 5L5 19"/></svg></button>Pass</div>' +
      '<div class="ctl"><button class="round yes" id="btnPay" type="button" aria-label="Pay this bill"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12.5l5 5L20 6.5"/></svg></button>Pay it</div></div>' +
      '<p class="hint">Drag the card, tap a button, or use the arrow keys. A ' + esc((S.cfg.serviceRate * 100).toFixed(1).replace(/\.0$/, '')) + '% service fee is added to each payment.</p></div>';
    document.getElementById('btnPay').addEventListener('click', function () { decide('pay'); });
    document.getElementById('btnPass').addEventListener('click', function () { decide('pass'); });
    el.view.querySelectorAll('.fchip').forEach(function (b) {
      b.addEventListener('click', function () { S.group = b.getAttribute('data-g'); lsSet('bs_group', S.group); route(); });
    });
    var active = el.view.querySelector('.fchip[aria-pressed="true"]');
    if (active && active.scrollIntoView) { try { active.scrollIntoView({ inline: 'center', block: 'nearest' }); } catch (e) {} }
    renderStage(); renderMeter();
  };

  function renderMeter() {
    var b = S.boredom, f = document.getElementById('bFill');
    if (!f) return;
    var label = b < 25 ? 'Mildly entertained' : b < 50 ? 'Restless' : b < 75 ? 'Bored' : 'Critically bored';
    document.getElementById('bLabel').textContent = label + ' (' + Math.round(b) + '%)';
    f.style.width = b + '%';
    document.getElementById('bBar').setAttribute('aria-valuenow', String(Math.round(b)));
  }
  setInterval(function () { if (S.route === 'deck') { S.boredom = Math.min(100, S.boredom + 1); renderMeter(); } }, 4000);

  function receiptHTML(b) {
    if (b.image) return '<img src="' + BASE + '/media/' + b.id + '" alt="Photo of the bill from ' + esc(b.biller) + '" loading="lazy" draggable="false"><div class="badge">' + esc(money(b.amount)) + '</div>';
    var rows = b.items.map(function (i) { return '<div class="rc-row"><span>' + esc(i[0]) + '</span><span>' + esc(money(i[1])) + '</span></div>'; }).join('');
    return '<div class="rc"><div class="rc-head"><strong>' + esc(b.biller) + '</strong><span>BILL #' + String(1000 + b.id * 37 % 9000) + '</span></div>' + rows +
      '<div class="rc-total"><span>AMOUNT DUE</span><b>' + esc(money(b.amount)) + '</b></div></div>';
  }
  function groupSlug(g) { return String(g || 'personal').toLowerCase().replace(/[^a-z]+/g, '-').replace(/^-|-$/g, ''); }
  function cardHTML(b, pos) {
    var d = daysLeft(b.due);
    return '<article class="card ' + (pos === 0 ? 'top' : 'pos' + pos) + '" aria-label="' + esc(b.biller) + ' bill for ' + esc(money(b.amount)) + '">' +
      '<div class="receipt">' + receiptHTML(b) + '</div>' +
      '<div class="meta"><div class="chips"><span class="chip g-' + groupSlug(b.group) + '">' + esc(b.group) + '</span><span class="chip">' + esc(b.category) + '</span><span class="chip ' + dueClass(d) + '">' + dueText(d) + '</span>' + (b.sample ? '<span class="chip sample">Sample</span>' : '') + '</div>' +
      '<p class="story">' + esc(b.story || 'No story. Just a bill.') + '</p>' +
      '<div class="who"><span>' + esc(b.name) + '</span><span>+' + esc(money(b.fee)) + ' fee</span></div></div>' +
      (pos === 0 ? '<div class="stamp pay">PAID</div><div class="stamp pass">PASS</div>' : '') + '</article>';
  }
  function renderStage() {
    var stage = document.getElementById('stage');
    if (!stage) return;
    var q = S.deck, pay = document.getElementById('btnPay'), pass = document.getElementById('btnPass');
    if (!q.length) {
      var can = S.skipped > 0;
      var inGroup = S.group !== '';
      stage.innerHTML = '<div class="empty"><h2>' + (inGroup ? 'Nothing in ' + esc(S.group) : 'Deck cleared') + '</h2><p>' + (can ? 'Every bill here got a decision. Bring back the ones you passed on? Your boredom level says yes.' : (inGroup ? 'No ' + esc(S.group.toLowerCase()) + ' bills are waiting. Try another category.' : 'No bills are waiting right now. Check back soon.')) + '</p>' +
        (inGroup ? '<button class="btn ghost" id="showAll" type="button">Show all bills</button>' : '') +
        (can ? '<button class="btn" id="reshuffle" type="button">Bring back ' + S.skipped + ' passed bill' + (S.skipped === 1 ? '' : 's') + '</button>' : '') + '</div>';
      var sa = document.getElementById('showAll');
      if (sa) sa.addEventListener('click', function () { S.group = ''; lsSet('bs_group', ''); route(); });
      var rs = document.getElementById('reshuffle');
      if (rs) rs.addEventListener('click', async function () {
        setBusy(rs, true, 'Shuffling');
        try { await api('deck/reset', { json: { group: S.group } }); route(); } catch (e) { toast(e.message, true); setBusy(rs, false); }
      });
      pay.disabled = true; pass.disabled = true;
      return;
    }
    pay.disabled = false; pass.disabled = false;
    var html = '';
    for (var i = Math.min(2, q.length - 1); i >= 0; i--) html += cardHTML(q[i], i);
    stage.innerHTML = html;
    bindDrag(stage.querySelector('.card.top'));
  }
  function resetCard(card) {
    if (!card) return;
    card.style.transition = reduceMotion ? 'none' : 'transform .25s ease';
    card.style.transform = '';
    card.querySelectorAll('.stamp').forEach(function (s) { s.style.opacity = 0; });
  }
  function bindDrag(card) {
    if (!card) return;
    var sx = 0, sy = 0, dx = 0, on = false;
    var payTag = card.querySelector('.stamp.pay'), passTag = card.querySelector('.stamp.pass');
    card.addEventListener('pointerdown', function (e) {
      if (S.busy) return;
      on = true; sx = e.clientX; sy = e.clientY; dx = 0;
      card.style.transition = 'none';
      try { card.setPointerCapture(e.pointerId); } catch (x) {}
    });
    card.addEventListener('pointermove', function (e) {
      if (!on) return;
      dx = e.clientX - sx;
      var dy = e.clientY - sy;
      card.style.transform = 'translate(' + dx + 'px,' + (dy * 0.25) + 'px) rotate(' + (dx / 18) + 'deg)';
      payTag.style.opacity = Math.max(0, Math.min(1, dx / 100));
      passTag.style.opacity = Math.max(0, Math.min(1, -dx / 100));
    });
    function end() {
      if (!on) return;
      on = false;
      if (dx > 100) decide('pay'); else if (dx < -100) decide('pass'); else resetCard(card);
    }
    card.addEventListener('pointerup', end);
    card.addEventListener('pointercancel', end);
  }

  async function decide(dir) {
    if (S.busy || !S.deck.length || S.route !== 'deck') return;
    var bill = S.deck[0], card = document.querySelector('#stage .card.top');
    if (dir === 'pay') {
      var need = bill.amount + bill.fee;
      if (S.balance < need) {
        resetCard(card);
        toast('Your wallet is short by ' + money(need - S.balance) + '. Add funds to pay this bill.', true);
        go('wallet');
        return;
      }
    }
    S.busy = true;
    vibrate(dir === 'pay' ? [12, 40, 12] : 8);
    var dur = reduceMotion ? 0 : 320;
    card.querySelector(dir === 'pay' ? '.stamp.pay' : '.stamp.pass').style.opacity = 1;
    card.style.transition = dur ? 'transform ' + dur + 'ms ease-in, opacity ' + dur + 'ms ease-in' : 'none';
    card.style.transform = 'translate(' + (dir === 'pay' ? 700 : -700) + 'px,-40px) rotate(' + (dir === 'pay' ? 28 : -28) + 'deg)';
    card.style.opacity = 0;

    var result;
    var req = api('bills/' + bill.id + '/' + dir, { json: {} }).then(function (r) { return { r: r }; }, function (e) { return { e: e }; });
    var wait = new Promise(function (res) { setTimeout(res, dur); });
    result = (await Promise.all([req, wait]))[0];
    S.busy = false;
    if (S.route !== 'deck') return;

    if (result.e) {
      var e = result.e;
      if (e.status === 409) { S.deck.shift(); toast(e.message, true); }
      else if (e.status === 402) { toast(e.message, true); renderStage(); go('wallet'); return; }
      else toast(e.message, true);
      renderStage();
      return;
    }
    S.deck.shift();
    if (dir === 'pay') {
      S.balance = result.r.balance;
      S.boredom = Math.max(0, S.boredom - 18);
      confetti(); vibrate([20, 30, 20]);
      toast('Paid ' + money(result.r.amount) + ' to ' + bill.biller + '. Ref ' + result.r.ref + '.');
    } else { S.skipped++; S.boredom = Math.min(100, S.boredom + 6); }
    renderTop(); renderStage(); renderMeter();
  }
  document.addEventListener('keydown', function (e) {
    if (S.route !== 'deck' || /INPUT|TEXTAREA|SELECT/.test((e.target && e.target.tagName) || '')) return;
    if (e.key === 'ArrowRight') decide('pay'); else if (e.key === 'ArrowLeft') decide('pass');
  });

  /* ----- billionaire: receipts ----- */
  VIEWS.receipts = async function (name, rid) {
    el.view.innerHTML = skeleton(4);
    var r = await api('receipts');
    if (rid !== S.renderId) return;
    var list = r.receipts.length ? r.receipts.map(function (x) {
      var status = x.is_sample == 1 ? '<span class="pill open">Sample</span>' : (x.status === 'settled' ? '<span class="pill settled">Delivered to biller</span>' : '<span class="pill paid">Paid</span> on its way to the biller');
      return '<li class="item"><div class="item-top"><strong>' + esc(x.biller) + '</strong><span class="amt">' + esc(money(Number(x.amount_cents))) + '</span></div>' +
        '<p>' + status + '</p><p><span class="ref">' + esc(x.ref) + '</span> &middot; ' + esc(shortDate(x.created_at)) + ' &middot; fee ' + esc(money(Number(x.fee_cents))) + '</p>' +
        (x.thanks ? '<p><q>' + esc(x.thanks) + '</q> ' + esc(x.first_name) + '</p>' : '<p>' + esc(x.first_name) + ' has not written back yet.</p>') + '</li>';
    }).join('') : '<li class="emptybox"><b>No receipts yet</b><span>Swipe right on a bill and it shows up here.</span><a class="btn small" href="#deck">Go to the deck</a></li>';
    el.view.innerHTML = '<div class="stack"><div><h2 class="h">Receipts</h2><p class="sub">Every bill you paid, with a note from the person you helped.</p></div>' +
      '<div class="totals"><div class="tile"><small>Total paid</small><b class="g">' + esc(money(r.total)) + '</b></div><div class="tile"><small>Bills cleared</small><b>' + r.receipts.length + '</b></div></div>' +
      '<ul class="list">' + list + '</ul></div>';
  };

  /* ----- billionaire: wallet ----- */
  VIEWS.wallet = async function (name, rid) {
    el.view.innerHTML = skeleton(3);
    var r = await api('wallet');
    if (rid !== S.renderId) return;
    S.balance = r.balance; renderTop();
    var tiers = S.cfg.topupTiers;
    el.view.innerHTML =
      '<div class="stack"><div class="balance"><small>Wallet balance</small><b id="balBig">' + esc(money(0)) + '</b></div>' +
      '<div class="field"><span class="lbl" id="topLbl">Add funds</span><fieldset class="opts four" aria-labelledby="topLbl">' + tiers.map(function (t, i) {
        return '<label class="opt"><input type="radio" name="top" value="' + t + '"' + (i === 1 || (tiers.length === 1) ? ' checked' : '') + '>' + esc(money(t).replace(/\.00$/, '')) + '</label>';
      }).join('') + '</fieldset></div>' +
      '<button class="btn block" id="topGo" type="button">Add funds</button><p class="err" id="topErr" role="alert"></p>' +
      '<div><h2 class="h sm">Transactions</h2><ul class="list" id="txns"></ul></div></div>';
    countUp(document.getElementById('balBig'), r.balance, 700);
    document.getElementById('txns').innerHTML = r.entries.length ? r.entries.map(function (t) {
      var n = Number(t.amount_cents);
      return '<li class="item"><div class="item-top"><strong>' + esc(t.label) + '</strong><span class="amt' + (n > 0 ? ' pos' : '') + '">' + (n > 0 ? '+' : '-') + esc(money(Math.abs(n))) + '</span></div>' +
        '<p><span class="ref">' + esc(t.ref) + '</span> &middot; ' + esc(shortDate(t.created_at)) + '</p></li>';
    }).join('') : '<li class="item"><p>No transactions yet.</p></li>';
    document.getElementById('topGo').addEventListener('click', function () {
      var c = document.querySelector('input[name=top]:checked');
      startCheckout('topup', Number(c ? c.value : tiers[0]), this, document.getElementById('topErr'));
    });
  };

  /* ----- poster: post a bill ----- */
  function resizeImage(file) {
    return new Promise(function (resolve) {
      if (!file || !/^image\/(jpeg|png|webp)$/.test(file.type)) return resolve(file);
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () {
        var max = 1600, w = img.naturalWidth, h = img.naturalHeight, s = Math.min(1, max / Math.max(w, h));
        var c = document.createElement('canvas'); c.width = Math.round(w * s); c.height = Math.round(h * s);
        var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob(function (b) { resolve(b || file); }, 'image/jpeg', 0.82);
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }
  VIEWS.post = function () {
    var firstName = S.me.name.split(' ')[0];
    el.view.innerHTML =
      '<div class="stack"><div><p class="eyebrow">Free to post</p><h2 class="h">Post a bill</h2>' +
      '<p class="sub">If a billionaire pays it, the money goes straight to your biller and you get a reference number. Black out account numbers in your photo first.' + (S.cfg.autoApprove ? '' : ' Bills go live after a quick review.') + '</p></div>' +
      '<form id="postForm" class="stack" novalidate>' +
      '<div class="field"><span class="lbl">Photo of the bill (optional)</span><div class="drop"><input type="file" id="file" accept="image/*" aria-label="Choose a photo of your bill"><div id="dropText"><strong>Tap to take or choose a photo</strong><br><span>JPG, PNG or WebP</span></div></div></div>' +
      '<div class="row2"><div class="field"><label for="biller">Who is it from?</label><input type="text" id="biller" name="biller" maxlength="60" placeholder="City Water Dept." required></div>' +
      '<div class="field"><label for="category">Type</label><select id="category" name="category">' + Object.keys(S.cfg.groups || {}).map(function (g) { return '<optgroup label="' + esc(g) + '">' + S.cfg.groups[g].map(function (c) { return '<option>' + esc(c) + '</option>'; }).join('') + '</optgroup>'; }).join('') + '</select></div></div>' +
      '<div class="row2"><div class="field"><label for="amount">Amount (' + esc(S.cfg.currency) + ')</label><input type="number" id="amount" name="amount" min="1" step="0.01" inputmode="decimal" placeholder="180.00" required></div>' +
      '<div class="field"><label for="due">Due in (days)</label><input type="number" id="due" name="due_days" min="0" max="90" step="1" inputmode="numeric" value="7"></div></div>' +
      '<div class="field"><label for="first">First name shown on the card</label><input type="text" id="first" name="first_name" maxlength="20" value="' + esc(firstName) + '"></div>' +
      '<div class="field"><label for="story">Your story in one line</label><textarea id="story" name="story" maxlength="160" placeholder="Hours got cut this month and this one slipped through."></textarea><div class="count"><span id="storyCount">0</span>/160</div></div>' +
      '<div class="field"><label for="acct">Account or reference number at the biller (optional)</label><input type="text" id="acct" name="biller_account" maxlength="80" autocomplete="off"><span class="help">Only our team sees this. It is used to send the payment to your biller, never shown to billionaires.</span></div>' +
      '<p class="err" id="postErr" role="alert"></p>' +
      '<button class="btn block" type="submit">Put my bill in the deck</button></form></div>';
    var chosen = null;
    document.getElementById('file').addEventListener('change', function () {
      var f = this.files && this.files[0];
      var dt = document.getElementById('dropText');
      if (!f) { chosen = null; dt.innerHTML = '<strong>Tap to take or choose a photo</strong><br><span>JPG, PNG or WebP</span>'; return; }
      chosen = f;
      var u = URL.createObjectURL(f);
      dt.innerHTML = '<img src="' + u + '" alt="Preview of your bill"><span>' + esc(f.name) + '. Tap to replace.</span>';
    });
    document.getElementById('story').addEventListener('input', function () { document.getElementById('storyCount').textContent = this.value.length; });
    var form = document.getElementById('postForm');
    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      var err = document.getElementById('postErr'), btn = form.querySelector('button[type=submit]');
      err.textContent = '';
      if (!form.biller.value.trim()) { err.textContent = 'Add who the bill is from.'; form.biller.focus(); return; }
      if (!(parseFloat(form.amount.value) > 0)) { err.textContent = 'Enter an amount greater than zero.'; form.amount.focus(); return; }
      setBusy(btn, true, 'Posting');
      try {
        var fd = new FormData(form);
        fd.delete('image');
        if (chosen) { var blob = await resizeImage(chosen); fd.append('image', blob, 'bill.jpg'); }
        var r = await api('bills', { form: fd });
        toast(r.status === 'open' ? 'Your bill is in the deck.' : 'Your bill was sent for a quick review.');
        go('mybills');
      } catch (ex) { err.textContent = ex.message; setBusy(btn, false); }
    });
  };

  /* ----- poster: my bills ----- */
  var STATUS = {
    pending: ['pending', 'Under review'], open: ['open', 'In the deck'], paid: ['paid', 'Paid'], settled: ['settled', 'Paid to biller'], rejected: ['rejected', 'Not approved']
  };
  VIEWS.mybills = async function (name, rid) {
    el.view.innerHTML = skeleton(3);
    var r = await api('bills/mine');
    if (rid !== S.renderId) return;
    var list = r.bills.length ? r.bills.map(function (b) {
      var st = STATUS[b.status] || STATUS.open;
      var extra = '';
      if (b.status === 'paid' || b.status === 'settled') {
        extra = '<p>Paid by ' + esc(b.payer) + (b.paidAt ? ' on ' + esc(shortDate(b.paidAt)) : '') + '. <span class="ref">' + esc(b.ref || '') + '</span></p>' +
          '<p>' + (b.status === 'settled' ? 'We sent the money to ' + esc(b.biller) + '.' : 'We are sending the money to ' + esc(b.biller) + '.') + '</p>' +
          (b.thanks ? '<p>Your note: <q>' + esc(b.thanks) + '</q></p>' :
            '<form class="inline-form thanks" data-id="' + b.id + '"><input type="text" maxlength="140" placeholder="Write a thank you note" aria-label="Thank you note for ' + esc(b.biller) + '"><button class="btn small" type="submit">Send</button></form>');
      } else if (b.status === 'rejected') { extra = '<p>' + esc(b.reason || 'This bill could not be verified.') + '</p>'; }
      else if (b.status === 'pending') { extra = '<p>We check each bill before it goes live. This usually takes a short while.</p>'; }
      return '<li class="item"><div class="item-top"><strong>' + esc(b.biller) + '</strong><span class="amt">' + esc(money(b.amount)) + '</span></div>' +
        '<p><span class="pill ' + st[0] + '">' + st[1] + '</span> &middot; ' + esc(dueText(daysLeft(b.due))) + '</p>' + extra + '</li>';
    }).join('') : '<li class="emptybox"><b>No bills yet</b><span>Post one and a billionaire might get bored enough to pay it.</span><a class="btn small" href="#post">Post a bill</a></li>';
    el.view.innerHTML = '<div class="stack"><div><h2 class="h">My bills</h2><p class="sub">Track every bill you posted.</p></div><ul class="list" id="mine">' + list + '</ul></div>';
    el.view.querySelectorAll('form.thanks').forEach(function (f) {
      f.addEventListener('submit', async function (e) {
        e.preventDefault();
        var inp = f.querySelector('input'), btn = f.querySelector('button');
        if (!inp.value.trim()) { inp.focus(); return; }
        setBusy(btn, true, 'Sending');
        try { await api('bills/' + f.getAttribute('data-id') + '/thanks', { json: { note: inp.value } }); toast('Thank you note sent.'); route(); }
        catch (ex) { toast(ex.message, true); setBusy(btn, false); }
      });
    });
  };

  /* ----- admin ----- */
  function adminCard(b, kind) {
    var img = b.image ? '<img class="thumb" src="' + BASE + '/media/' + b.id + '" alt="Photo of bill from ' + esc(b.biller) + '" loading="lazy">' : '';
    var head = '<div class="item-top"><strong>' + esc(b.biller) + ' &middot; ' + esc(b.category) + '</strong><span class="amt">' + esc(money(b.amount)) + '</span></div>';
    var info = '<p>' + esc(b.name) + (b.poster ? ' (account: ' + esc(b.poster) + (b.posterEmail ? ', ' + esc(b.posterEmail) : '') + ')' : '') + ' &middot; ' + esc(dueText(daysLeft(b.due))) + '</p>' +
      (b.story ? '<p><q>' + esc(b.story) + '</q></p>' : '') + '<p>Biller account: <span class="ref">' + esc(b.account || 'not given') + '</span></p>';
    if (kind === 'pending') {
      return '<li class="item" data-id="' + b.id + '">' + head + info + img +
        '<div class="inline-form"><input type="text" class="why" maxlength="120" placeholder="Reason, if rejecting" aria-label="Reason for rejecting"><button class="btn danger small" data-act="reject" type="button">Reject</button></div>' +
        '<button class="btn small" data-act="approve" type="button">Approve and publish</button></li>';
    }
    return '<li class="item" data-id="' + b.id + '">' + head + info + '<p>Paid by ' + esc(b.payer || 'a member') + ' on ' + esc(b.paidAt ? shortDate(b.paidAt) : '') + ' &middot; <span class="ref">' + esc(b.ref || '') + '</span></p>' +
      '<div class="inline-form"><input type="text" class="settle" maxlength="80" placeholder="Reference of your payment to the biller" aria-label="Payout reference"><button class="btn small" data-act="settle" type="button">Mark settled</button></div></li>';
  }
  async function adminAction(li, act) {
    var id = li.getAttribute('data-id'), btn = li.querySelector('[data-act=' + act + ']');
    setBusy(btn, true, 'Saving');
    try {
      if (act === 'settle') await api('admin/bills/' + id + '/settle', { json: { reference: li.querySelector('.settle').value } });
      else if (act === 'reject') await api('admin/bills/' + id + '/reject', { json: { reason: li.querySelector('.why').value } });
      else await api('admin/bills/' + id + '/approve', { json: {} });
      toast('Saved.'); route();
    } catch (ex) { toast(ex.message, true); setBusy(btn, false); }
  }
  function bindAdmin() {
    el.view.querySelectorAll('li[data-id] [data-act]').forEach(function (b) {
      b.addEventListener('click', function () { adminAction(b.closest('li'), b.getAttribute('data-act')); });
    });
  }
  VIEWS.review = async function (name, rid) {
    el.view.innerHTML = skeleton(4);
    var r = await api('admin/overview');
    if (rid !== S.renderId) return;
    var s = r.stats;
    el.view.innerHTML = '<div class="stack"><div><h2 class="h">Review</h2><p class="sub">Approve bills before they reach billionaires. Provider: ' + esc(r.provider) + '.</p></div>' +
      '<div class="totals"><div class="tile"><small>Members</small><b>' + s.members + '</b></div><div class="tile"><small>Accounts</small><b>' + s.users + '</b></div>' +
      '<div class="tile"><small>Deposits</small><b>' + esc(money(s.deposits)) + '</b></div><div class="tile"><small>Fees earned</small><b class="g">' + esc(money(s.fees)) + '</b></div></div>' +
      '<h2 class="h sm">Waiting for review (' + r.pending.length + ')</h2><ul class="list">' +
      (r.pending.length ? r.pending.map(function (b) { return adminCard(b, 'pending'); }).join('') : '<li class="emptybox"><b>All clear</b><span>No bills are waiting.</span></li>') + '</ul></div>';
    bindAdmin();
  };
  VIEWS.payouts = async function (name, rid) {
    el.view.innerHTML = skeleton(3);
    var r = await api('admin/overview');
    if (rid !== S.renderId) return;
    var s = r.stats;
    el.view.innerHTML = '<div class="stack"><div><h2 class="h">Payouts</h2><p class="sub">Billionaires have paid these bills. Send each amount to the biller, then mark it settled with your payment reference.</p></div>' +
      '<div class="totals"><div class="tile"><small>Owed to billers</small><b class="g">' + esc(money(s.owed)) + '</b></div><div class="tile"><small>Bills paid</small><b>' + s.paidBills + '</b></div></div>' +
      '<ul class="list">' + (r.payouts.length ? r.payouts.map(function (b) { return adminCard(b, 'payout'); }).join('') : '<li class="emptybox"><b>Nothing to send</b><span>Paid bills appear here until you settle them.</span></li>') + '</ul></div>';
    bindAdmin();
  };

  /* ----- settings ----- */
  function installBlock() {
    if (isStandalone()) return '<p class="sub">BillSwipe is installed on this device.</p>';
    if (S.installEvt) return '<button class="btn block" id="accInstall" type="button">Install BillSwipe</button>';
    if (isIos()) return '<p class="sub">To install on iPhone or iPad: tap the Share button in Safari, then Add to Home Screen.</p>';
    return '<p class="sub">To install: open your browser menu and choose Install app or Add to Home screen.</p>';
  }
  function appBlock() {
    return '<div class="stack"><h2 class="h sm">App</h2>' + installBlock() +
      '<button class="btn ghost block" id="reloadApp" type="button">Reload app</button>' +
      '<a class="btn ghost block" href="' + BASE + '/">About BillSwipe</a>' +
      '<p class="sub">Version ' + esc(root.getAttribute('data-v') || '') + (S.cfg.provider === 'demo' ? ' &middot; Demo mode, payments are simulated' : '') + '</p></div>';
  }
  function helpBlock() {
    return '<div class="stack"><h2 class="h sm">How it works</h2><ol class="steps">' +
      '<li><span><b>Post a bill.</b> Photo, amount, due date and a short story.</span></li>' +
      '<li><span><b>A billionaire swipes right.</b> Members fund a wallet first, so every swipe is backed by real balance.</span></li>' +
      '<li><span><b>The biller gets paid.</b> You get a reference number and never handle the money.</span></li></ol></div>';
  }
  function bindApp() {
    var i = document.getElementById('accInstall');
    if (i) i.addEventListener('click', doInstall);
    var r = document.getElementById('reloadApp');
    if (r) r.addEventListener('click', function () { location.reload(); });
  }
  VIEWS.account = function () {
    var u = S.me;
    var roleLabel = { billionaire: 'Billionaire', poster: 'Bill poster', admin: 'Admin' }[u.role];
    el.view.innerHTML = '<div class="stack"><div><h2 class="h">Settings</h2></div>' +
      '<div class="stack"><h2 class="h sm">Account</h2><div class="breakdown"><div class="ln"><span>Name</span><span>' + esc(u.name) + '</span></div><div class="ln"><span>Email</span><span>' + esc(u.email) + '</span></div><div class="ln"><span>Account type</span><span>' + roleLabel + '</span></div></div></div>' +
      appBlock() + helpBlock() +
      '<button class="btn danger block" id="logout" type="button">Log out</button></div>';
    bindApp();
    document.getElementById('logout').addEventListener('click', async function () {
      setBusy(this, true, 'Logging out');
      try { var r = await api('logout', { json: {} }); S.csrf = r.csrf; } catch (e) {}
      S.me = null; S.balance = 0; S.stack = []; buildShell(); go('login');
    });
  };
  VIEWS.settings = function () {
    el.view.innerHTML = '<div class="stack"><div><h2 class="h">Settings</h2></div>' + appBlock() + helpBlock() +
      '<a class="btn block" href="#login">Log in or create an account</a></div>';
    bindApp();
  };

  /* ---------- boot ---------- */
  function applyMe(r) {
    S.me = r.user || null;
    if (r.csrf) S.csrf = r.csrf;
    if (r.config) S.cfg = r.config;
    S.balance = r.balance || 0;
  }

  async function start() {
    S.installDismissed = lsGet('bs_install_dismissed') === '1';
    S.group = lsGet('bs_group') || '';
    var boot = document.getElementById('boot');
    buildShell();
    try {
      var res = await fetch(BASE + '/api/me', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      var data = await res.json();
      applyMe(data);
      buildShell();
      if (data.flash) { toast(data.flash.text); if (data.flash.joined) { S.me.joined = true; confetti(); } }
    } catch (e) {
      el.view.innerHTML = '<div class="emptybox"><b>' + (navigator.onLine ? 'Cannot reach BillSwipe' : 'You are offline') + '</b><span>Check your connection and try again.</span><button class="btn small" id="retry" type="button">Try again</button></div>';
      document.getElementById('retry').addEventListener('click', function () { location.reload(); });
      if (boot) boot.classList.add('gone');
      return;
    }
    if (!location.hash) location.replace('#' + home());
    route();
    if (boot) { boot.classList.add('gone'); setTimeout(function () { boot.remove(); }, 400); }
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register(BASE + '/sw.js', { scope: BASE + '/' }).catch(function () {});
    }
  }
  start();
})();
