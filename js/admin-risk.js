/* ==========================================================================
   admin-risk.js — admin only
     · AdminRisk.openMember(id)      full picture of one member (team, levels, income, money, activity, alerts) with actions
     · AdminRisk.watch()             bell + nav badge + POPUP when new suspicious activity / data errors appear
     · AdminRisk.renderAlerts(...)   the list used by the Alerts page
   Everything printed here comes through UI.esc (names, notes and audit details are user-controlled text).
   ========================================================================== */
(function (global) {
  'use strict';

  var esc = function (s) { return UI.esc(s); };
  var money = function (n) { return UI.money(n); };
  var dt = function (ms) { return ms ? new Date(ms).toLocaleString(undefined, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'; };
  var SEEN_KEY = 'net_risk_seen';
  var openModals = 0;
  var timer = null, lastCounts = null;

  // Browsers only let a new AudioContext make sound once the page has had a real user gesture (click/key/touch) —
  // and that permission does NOT carry over to a *fresh* context created later from a timer callback, only to one
  // already running. So one context is created and resumed on the very first gesture anywhere on the page, and
  // playAlertSound() below keeps reusing that same instance for as long as this admin session stays open.
  var alertCtx = null;
  function unlockAudio() {
    if (alertCtx) return;
    var Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return;
    try { alertCtx = new Ctx(); if (alertCtx.state === 'suspended') alertCtx.resume(); } catch (e) { /* ignore */ }
  }
  ['click', 'keydown', 'touchstart'].forEach(function (ev) { document.addEventListener(ev, unlockAudio, { once: true, passive: true }); });

  function sevBadge(s) { return UI.badge(s === 'high' ? 'High' : s === 'medium' ? 'Medium' : 'Low', s === 'high' ? 'red' : s === 'medium' ? 'amber' : 'blue'); }
  function stBadge(s) { return UI.badge(s, s === 'open' ? 'red' : s === 'resolved' ? 'green' : 'gray'); }
  function getSeen() { try { return Number(localStorage.getItem(SEEN_KEY)) || 0; } catch (e) { return 0; } }
  function setSeen(n) { try { localStorage.setItem(SEEN_KEY, String(n)); } catch (e) { /* ignore */ } }

  /* ---------- tiny modal ---------- */
  function modal(html, cls, onClose) {
    var back = document.createElement('div');
    back.className = 'modal-back';
    back.innerHTML = '<div class="modal-box ' + (cls || '') + '" role="dialog" aria-modal="true">' + html + '</div>';
    document.body.appendChild(back);
    openModals++;
    var closed = false;
    function close() {
      if (closed) return; closed = true;
      back.remove(); openModals--; document.removeEventListener('keydown', onKey);
      if (onClose) onClose();
    }
    function onKey(e) { if (e.key === 'Escape') close(); }
    document.addEventListener('keydown', onKey);
    back.addEventListener('mousedown', function (e) { if (e.target === back) close(); });
    back.querySelectorAll('[data-close]').forEach(function (b) { b.onclick = close; });
    return { el: back, box: back.firstChild, close: close };
  }

  /* ---------- alert actions (resolve / dismiss / reopen) with an optional note ---------- */
  function actAlert(id, status, done) {
    var note = null;
    if (status !== 'open') { note = window.prompt(status === 'resolved' ? 'Resolved — what did you do? (optional note)' : 'Dismiss — why is this not a problem? (optional note)', ''); if (note === null) return; }
    Store.riskUpdate(id, status, note).then(function (r) {
      if (!r.ok) return UI.toast(r.error, 'err');
      UI.toast(status === 'open' ? 'Alert reopened' : 'Alert ' + status);
      if (done) done();
      poll();
    });
  }

  function alertCard(a, opts) {
    opts = opts || {};
    var open = a.status === 'open';
    var who = a.userId ? '<a href="#" data-member="' + a.userId + '"><b>' + esc(a.userName || 'Member') + '</b> · ' + esc(a.userCode || '') + '</a>' + (a.blocked ? ' ' + UI.badge('Blocked', 'red') : '') : '';
    return '<div class="alert-card sev-' + esc(a.severity) + (open ? '' : ' done') + '" data-aid="' + a.id + '">' +
      '<h4>' + sevBadge(a.severity) + esc(a.title) + ' ' + (open ? '' : stBadge(a.status)) + '</h4>' +
      (opts.hideWho ? '' : '<div class="small">' + who + '</div>') +
      '<p>' + esc(a.detail) + '</p>' +
      '<div class="small muted">' + dt(a.date) + (a.note ? ' · Note: ' + esc(a.note) : '') + '</div>' +
      '<div class="acts" style="margin-top:.5rem">' +
        (open ? '<button class="btn btn-sm btn-success" data-act="resolved">Resolve</button><button class="btn btn-sm btn-ghost" data-act="dismissed">Not a problem</button>' : '<button class="btn btn-sm btn-ghost" data-act="open">Reopen</button>') +
        (opts.hideWho || !a.userId ? '' : '<button class="btn btn-sm btn-outline" data-member="' + a.userId + '">View member</button>') +
        (opts.hideWho || !a.userId || a.blocked || !open ? '' : '<button class="btn btn-sm btn-danger" data-block="' + a.userId + '">Block member</button>') +
      '</div></div>';
  }

  function wireCards(root, afterChange) {
    root.querySelectorAll('[data-member]').forEach(function (b) { b.onclick = function (e) { e.preventDefault(); openMember(Number(b.dataset.member)); }; });
    root.querySelectorAll('[data-act]').forEach(function (b) {
      b.onclick = function () { var id = Number(b.closest('[data-aid]').dataset.aid); actAlert(id, b.dataset.act, afterChange); };
    });
    root.querySelectorAll('[data-block]').forEach(function (b) {
      b.onclick = function () {
        var uid = Number(b.dataset.block);
        if (!window.confirm('Block this member? They are signed out at once and cannot log in until you unblock them.')) return;
        Store.setBlocked(uid, true).then(function (r) { UI.toast(r.ok ? 'Member blocked' : r.error, r.ok ? 'ok' : 'err'); if (r.ok && afterChange) afterChange(); });
      };
    });
  }

  /* ---------- one member: the whole picture ---------- */
  function openMember(id, tab) {
    var m = modal('<div class="modal-head"><h2>Loading member…</h2><div class="grow"><button class="btn btn-sm btn-ghost" data-close>Close</button></div></div><div class="modal-body"><div class="empty">Loading…</div></div>');
    Store.memberOverview(id).then(function (d) {
      if (!d.ok) { m.box.querySelector('.modal-body').innerHTML = '<div class="banner-bad">' + esc(d.error) + '</div>'; return; }
      renderMember(m, d, tab || 'summary');
    });
  }

  function kv(rows) { return '<div class="kv">' + rows.map(function (r) { return '<div><span>' + r[0] + '</span><b>' + r[1] + '</b></div>'; }).join('') + '</div>'; }
  function tiles(rows) { return '<div class="tiles">' + rows.map(function (r) { return '<div class="tile"><small>' + r[0] + '</small><b>' + r[1] + '</b></div>'; }).join('') + '</div>'; }
  function yn(v, yes, no) { return v ? UI.badge(yes || 'Yes', 'green') : UI.badge(no || 'No', 'amber'); }

  /** TEST TOOL: a days-input + button per package, to instantly credit ROI days instead of waiting for real time. */
  function ffCell(o) {
    if (o.status !== 'running') return '<span class="muted small">—</span>';
    var isComp = o.option === 'Compounding';
    var remaining = o.days ? Math.max(1, o.days - o.paidDays) : 25;
    return '<div class="row" style="gap:.3rem;align-items:center;flex-wrap:nowrap">' +
      '<input type="number" min="1" max="400" value="' + remaining + '" class="ffDays" data-order="' + o.id + '" style="width:60px">' +
      '<button class="btn btn-sm btn-outline ffBtn" data-order="' + o.id + '" data-comp="' + (isComp ? '1' : '0') + '">' + (isComp ? 'Advance acct' : 'Complete') + '</button>' +
    '</div>';
  }

  function renderMember(m, d, tab) {
    var u = d.member, t = d.team, c = d.cap, mo = d.money;
    var openAlerts = d.alerts.filter(function (a) { return a.status === 'open'; });
    var issues = d.checks.length;

    var head = '<div class="modal-head"><h2>' + esc(u.name) + ' <small class="muted">· ' + esc(u.code) + '</small></h2>' +
      (u.blocked ? UI.badge('Blocked', 'red') : u.invested > 0 ? UI.badge('Active', 'green') : UI.badge('Inactive', 'amber')) +
      (openAlerts.length ? UI.badge(openAlerts.length + ' open alert' + (openAlerts.length > 1 ? 's' : ''), 'red') : '') +
      '<div class="grow"><button class="btn btn-sm ' + (u.blocked ? 'btn-success' : 'btn-danger') + '" id="mBlock">' + (u.blocked ? 'Unblock member' : 'Block member') + '</button>' +
      '<button class="btn btn-sm btn-outline" id="mLevelExempt">' + (u.levelUnlockExempt ? 'Remove 12-level exemption' : 'Exempt from 12-level unlock rule') + '</button>' +
      '<button class="btn btn-sm btn-outline" id="mDeduct">Deduct amount</button>' +
      '<button class="btn btn-sm btn-ghost" id="mRevoke">Sign out everywhere (' + u.sessions + ')</button>' +
      '<button class="btn btn-sm btn-ghost" data-close>Close</button></div></div>';

    var banner = issues || openAlerts.length
      ? '<div class="banner-bad"><b>⚠ Needs your attention.</b> ' + (issues ? issues + ' problem' + (issues > 1 ? 's' : '') + ' found right now. ' : '') + 'See the “Alerts” tab to handle them.</div>'
      : '<div class="banner-ok">✓ No data errors or suspicious activity found for this member right now.</div>';

    var tabs = [['summary', 'Summary'], ['team', 'Team &amp; levels'], ['income', 'Income'], ['money', 'Money'], ['activity', 'Activity'], ['alerts', 'Alerts' + (openAlerts.length || issues ? ' ⚠' : '')]];
    var tabBar = '<div class="tabs">' + tabs.map(function (x) { return '<button class="tab' + (x[0] === tab ? ' on' : '') + '" data-tab="' + x[0] + '">' + x[1] + '</button>'; }).join('') + '</div>';

    var pages = {};

    pages.summary =
      tiles([['Invested', money(u.invested)], ['Income wallet', money(u.wallet)], ['Purchase wallet', money(u.purchaseWallet)], ['Total earned', money(d.income.total)],
        ['Team members', t.total], ['Direct referrals', t.directs]]) +
      '<div class="subhead">Profile</div>' +
      kv([['E-mail', esc(u.email) + ' ' + yn(u.emailVerified, 'verified', 'not verified')], ['Phone', esc(u.phone || '—')], ['Country / city', esc([u.country, u.city].filter(Boolean).join(' / ') || '—')],
        ['Transaction PIN', yn(u.hasPin, 'set', 'not set')], ['Payout wallet', esc(u.usdtAddress || '—')],
        ['12-level income rule', u.levelUnlockExempt ? UI.badge('Exempt — all 12 levels pay regardless of their direct count', 'amber') : 'Normal (needs k active directs for level k)'],
        ['Sponsor', u.sponsor ? '<a href="#" data-member="' + u.sponsor.id + '">' + esc(u.sponsor.name) + ' · ' + esc(u.sponsor.code) + '</a>' : '—'],
        ['Joined', dt(u.joined)], ['Last sign-in', dt(u.lastLogin)], ['Last sign-in IP', esc(u.lastLoginIp || '—')], ['Active sessions', u.sessions]]) +
      '<div class="subhead">Earning cap</div>' + capBlock(c, d.income.total) +
      '<div class="subhead">Admin: account &amp; security</div>' + credBlock(u);

    pages.team =
      tiles([['Direct referrals', t.directs], ['Active directs', t.activeDirects], ['Whole team (all levels)', t.total], ['Active in team', t.active], ['Team business', money(t.business)], ['Level-1 business', money(c.directBusiness)]]) +
      '<p class="hint" style="margin-bottom:.8rem">Cap rule: with level-1 business of at least ' + money(c.businessNeeded) + ' (5× own investment) this member is <b>working</b> and earns up to ' + (c.working ? c.mult + 'X' : '5X') + '; otherwise up to 2X. ' +
        'Now: <b>' + (c.working ? 'Working (' + c.mult + 'X)' : 'Non-working (' + c.mult + 'X)') + '</b>. Level k income needs at least k active directs.</p>' +
      '<div class="subhead">Members and level income, level by level</div>' +
      UI.table(['Level', 'Pays', 'Members', 'Active', 'Business', 'Level income earned', 'Unlocked'],
        t.levels.map(function (l) {
          return ['L' + l.level, l.pct + '%', l.members, l.active, money(l.business), money(l.income), l.unlocked ? UI.badge('Yes', 'green') : UI.badge('Needs ' + l.level + ' active directs', 'gray')];
        })) +
      '<p class="hint">Members deeper than level 12 are counted in “Whole team” but earn no level income.</p>';

    pages.income =
      tiles([['ROI income', money(d.income.roi)], ['Direct income', money(d.income.direct)], ['Retopup income', money(d.income.retopup)], ['Level income', money(d.income.level)], ['Total income', money(d.income.total)]]) +
      capBlock(c, d.income.total) +
      '<div class="subhead">Latest income-wallet entries</div>' +
      UI.table(['Date', 'Type', 'Amount', 'Note'], d.ledger.map(function (l) { return [dt(l.date), UI.typeBadge(l.type), '<b style="color:' + (l.amount < 0 ? '#b91c1c' : '#166534') + '">' + money(l.amount) + '</b>', esc(l.note)]; }), 'No entries.');

    pages.money =
      tiles([['Deposits approved', money(mo.depositsApproved)], ['Deposits pending', money(mo.depositsPending)], ['Withdrawn (approved)', money(mo.withdrawnPaid)], ['Withdrawals pending', money(mo.withdrawalsPending)],
        ['P2P sent', money(mo.p2pSent) + ' <small>(' + mo.p2pSentCount + ')</small>'], ['P2P received', money(mo.p2pReceived) + ' <small>(' + mo.p2pReceivedCount + ')</small>']]) +
      '<div class="subhead">Packages</div>' +
      '<p class="hint">“Test: fast-forward” instantly credits ROI days right now, skipping the real wait — for testing only.</p>' +
      UI.table(['Ref', 'Type', 'Option', 'Amount', 'ROI days', 'Status', 'Date', 'Test: fast-forward'], d.orders.map(function (o) { return [esc(o.ref), esc(o.kind), esc(o.option), money(o.amount), o.paidDays + (o.days ? ' / ' + o.days : ''), esc(o.status), dt(o.date), ffCell(o)]; }), 'No packages.') +
      '<div class="subhead">Deposits</div>' +
      UI.table(['Date', 'Amount', 'Status', 'Blockchain check', 'Transaction'], d.deposits.map(function (x) { return [dt(x.date), money(x.amount), esc(x.status), (x.verified ? UI.badge(x.verified, x.verified === 'verified' ? 'green' : x.verified === 'mismatch' ? 'red' : 'amber') : '—') + (x.note ? '<br><small class="muted">' + esc(x.note) + '</small>' : ''), '<small>' + esc(x.txn) + '</small>']; }), 'No deposits.') +
      '<div class="subhead">Withdrawals</div>' +
      UI.table(['Date', 'Ref', 'Amount', 'Fee', 'Net', 'Status', 'To'], d.withdrawals.map(function (w) { return [dt(w.date), esc(w.ref), money(w.amount), money(w.fee), money(w.net), esc(w.status), '<small>' + esc(w.account) + '</small>']; }), 'No withdrawals.') +
      '<div class="subhead">Transfers</div>' +
      UI.table(['Date', 'Kind', 'Direction', 'Other member', 'Amount', 'Fee'], d.transfers.map(function (x) { return [dt(x.date), esc(x.kind === 'self' ? 'Own wallet' : 'P2P'), x.kind === 'self' ? '—' : (x.dir === 'out' ? 'Sent' : 'Received'), esc(x.other || '—'), money(x.amount), money(x.fee)]; }), 'No transfers.');

    pages.activity =
      '<div class="subhead">Recent activity (sign-ins, money requests, security events)</div>' +
      UI.table(['Date', 'Action', 'IP', 'Details'], d.audit.map(function (a) {
        var bad = /failed|wrong|block|reject/.test(a.action);
        return [dt(a.date), (bad ? UI.badge(a.action, 'red') : '<code>' + esc(a.action) + '</code>'), esc(a.ip || '—'), '<small>' + esc(a.meta ? JSON.stringify(a.meta) : '') + '</small>'];
      }), 'No activity recorded.');

    var live = d.checks.map(function (f) {
      return '<div class="alert-card sev-' + esc(f.severity) + '"><h4>' + sevBadge(f.severity) + esc(f.title) + ' ' + UI.badge('detected now', 'red') + '</h4><p>' + esc(f.detail) + '</p></div>';
    }).join('');
    var hist = d.alerts.map(function (a) { return alertCard({ id: a.id, userId: u.id, severity: a.severity, title: a.title, detail: a.detail, status: a.status, note: a.note, date: a.date }, { hideWho: true }); }).join('');
    pages.alerts =
      '<div class="subhead">Found by the live check right now</div>' + (live || '<div class="banner-ok">Nothing wrong found by the live check.</div>') +
      '<div class="subhead">Alert history for this member</div>' + (hist || '<div class="empty">No alerts have been raised for this member.</div>') +
      '<p class="hint">Alerts are raised automatically every 10 minutes. “Resolve” = you dealt with it · “Not a problem” = it is fine, do not raise this same case again.</p>';

    m.box.innerHTML = head + '<div class="modal-body">' + banner + tabBar + '<div id="mPage">' + pages[tab] + '</div></div>';
    m.box.querySelectorAll('[data-close]').forEach(function (b) { b.onclick = m.close; });

    function show(name) {
      tab = name;
      m.box.querySelectorAll('.tab').forEach(function (b) { b.classList.toggle('on', b.dataset.tab === name); });
      var page = m.box.querySelector('#mPage');
      page.innerHTML = pages[name];
      wire(page);
    }
    function reload() { Store.memberOverview(u.id).then(function (n) { if (n.ok) renderMember(m, n, tab); }); }
    function wire(root) {
      wireCards(root, reload);
      root.querySelectorAll('[data-member]').forEach(function (b) { b.onclick = function (e) { e.preventDefault(); m.close(); openMember(Number(b.dataset.member)); }; });
      wireCredBlock(root, u, reload);
      root.querySelectorAll('.ffBtn').forEach(function (b) {
        b.onclick = function () {
          var orderId = Number(b.dataset.order);
          var isComp = b.dataset.comp === '1';
          var input = root.querySelector('.ffDays[data-order="' + orderId + '"]');
          var days = Math.max(1, Math.min(400, Number(input.value) || 1));
          if (!window.confirm((isComp ? 'Advance ' + u.name + '’s whole compounding balance by ' : 'Instantly complete ') + days + ' trading day(s) for this package? TEST tool — it credits real ROI right now, skipping the wait.')) return;
          b.disabled = true;
          var call = isComp ? Store.fastForwardCompound(u.id, days) : Store.fastForwardOrder(orderId, days);
          call.then(function (r) {
            b.disabled = false;
            if (!r.ok) return UI.toast(r.error, 'err');
            UI.toast(isComp ? 'Advanced ' + r.processedDays + ' day(s), balance ' + money(r.balance) : 'Credited through day ' + r.paidDays + (r.days ? ' / ' + r.days : ''), 'ok');
            reload();
          });
        };
      });
    }
    m.box.querySelectorAll('.tab').forEach(function (b) { b.onclick = function () { show(b.dataset.tab); }; });
    wire(m.box.querySelector('#mPage'));

    m.box.querySelector('#mBlock').onclick = function () {
      var nb = !u.blocked;
      if (nb && !window.confirm('Block ' + u.name + '? They are signed out at once and cannot log in until you unblock them.')) return;
      Store.setBlocked(u.id, nb).then(function (r) { UI.toast(r.ok ? u.name + (nb ? ' blocked' : ' unblocked') : r.error, r.ok ? 'ok' : 'err'); if (r.ok) { reload(); if (global.__membersRedraw) global.__membersRedraw(); } });
    };
    m.box.querySelector('#mLevelExempt').onclick = function () {
      var ne = !u.levelUnlockExempt;
      if (ne && !window.confirm('Exempt ' + u.name + ' from the 12-level unlock rule? All 12 levels will pay this account regardless of their own direct-referral count.')) return;
      Store.setLevelExempt(u.id, ne).then(function (r) { UI.toast(r.ok ? (ne ? 'Exemption granted' : 'Exemption removed') : r.error, r.ok ? 'ok' : 'err'); if (r.ok) reload(); });
    };
    m.box.querySelector('#mDeduct').onclick = function () {
      var src = window.confirm('Deduct from the INCOME wallet (' + money(u.wallet) + ')? Cancel to deduct from the purchase wallet (' + money(u.purchaseWallet) + ') instead.') ? 'income' : 'purchase';
      var raw = window.prompt('Deduct how much from ' + u.name + '’s ' + src + ' wallet?', '');
      if (raw === null) return;
      var amount = parseFloat(raw);
      if (!(amount > 0)) return UI.toast('Enter an amount greater than 0', 'err');
      var note = window.prompt('Reason for this deduction (required, shown in Company Wallet and the audit log):', '');
      if (!note) return UI.toast('A reason is required', 'err');
      if (!window.confirm('Deduct ' + money(amount) + ' from ' + u.name + '’s ' + src + ' wallet? This cannot be undone automatically.')) return;
      Store.deductWallet(u.id, amount, note, src).then(function (r) {
        UI.toast(r.ok ? 'Deducted ' + money(amount) : r.error, r.ok ? 'ok' : 'err');
        if (r.ok) { reload(); if (global.__membersRedraw) global.__membersRedraw(); }
      });
    };
    m.box.querySelector('#mRevoke').onclick = function () {
      if (!window.confirm('Sign ' + u.name + ' out of every device? They can log in again with their password.')) return;
      Store.revokeSessions(u.id).then(function (r) { UI.toast(r.ok ? 'Signed out of ' + r.revoked + ' session(s)' : r.error, r.ok ? 'ok' : 'err'); if (r.ok) reload(); });
    };
  }

  /* ---------- Summary tab: admin can change a member's profile, password, PIN and sponsor ---------- */
  function credBlock(u) {
    return '<div class="alert-card" style="border-left-color:var(--primary)">' +
      '<form id="acctForm" class="row" style="gap:.6rem;flex-wrap:wrap;align-items:end">' +
        '<div><label class="small muted">E-mail</label><br><input id="acctEmail" type="email" value="' + esc(u.email) + '" style="width:220px"></div>' +
        '<div><label class="small muted">Phone</label><br><input id="acctPhone" type="text" inputmode="numeric" maxlength="10" value="' + esc(u.phone || '') + '" style="width:140px" oninput="this.value=this.value.replace(/\\D/g,\'\').slice(0,10)"></div>' +
        '<div><label class="small muted">Country</label><br><input id="acctCountry" type="text" value="' + esc(u.country || '') + '" style="width:110px"></div>' +
        '<div><label class="small muted">City</label><br><input id="acctCity" type="text" value="' + esc(u.city || '') + '" style="width:110px"></div>' +
        '<div><label class="small muted">Payout wallet (USDT)</label><br><input id="acctWallet" type="text" value="' + esc(u.usdtAddress || '') + '" style="width:220px;font-family:monospace"></div>' +
        '<button class="btn btn-sm btn-primary" type="submit">Update profile</button>' +
      '</form>' +
      '<p class="hint">Changing the e-mail marks it unverified again — the member must verify it before withdrawing.</p>' +
      '<hr style="border:none;border-top:1px dashed var(--line);margin:.7rem 0">' +
      '<form id="pwForm" class="row" style="gap:.6rem;flex-wrap:wrap;align-items:end">' +
        '<div><label class="small muted">New password (leave blank to auto-generate)</label><br><input id="pwNew" type="text" placeholder="8+ chars, letters + numbers" style="min-width:240px" autocomplete="off"></div>' +
        '<button class="btn btn-sm btn-danger" type="submit">Reset password</button>' +
      '</form>' +
      '<p class="hint">Resetting signs the member out of every device; they sign in again with the new password.</p>' +
      '<hr style="border:none;border-top:1px dashed var(--line);margin:.7rem 0">' +
      '<form id="pinForm" class="row" style="gap:.6rem;flex-wrap:wrap;align-items:end">' +
        '<div><label class="small muted">New transaction PIN (leave blank to auto-generate)</label><br><input id="pinNew" type="text" placeholder="4–6 digits" style="width:160px" autocomplete="off"></div>' +
        '<button class="btn btn-sm btn-danger" type="submit">Reset PIN</button>' +
      '</form>' +
      '<p class="hint">The PIN guards withdrawals and transfers. Resetting it also clears any wrong-PIN lockout.</p>' +
      '<hr style="border:none;border-top:1px dashed var(--line);margin:.7rem 0">' +
      '<form id="sponsorForm" class="row" style="gap:.6rem;flex-wrap:wrap;align-items:end">' +
        '<div><label class="small muted">Change sponsor (current: ' + (u.sponsor ? esc(u.sponsor.code) : 'none') + ')</label><br><input id="sponsorCode" type="text" placeholder="e.g. NET1001" style="width:160px;text-transform:uppercase"></div>' +
        '<button class="btn btn-sm btn-outline" type="submit">Change sponsor</button>' +
      '</form>' +
      '<p class="hint">Only future investments follow the new sponsor — commissions already paid under the old one are not rewritten, and this does not move the member in the Binary Tree.</p>' +
      '<hr style="border:none;border-top:1px dashed var(--line);margin:.7rem 0">' +
      '<div class="row" style="gap:.6rem;align-items:center;flex-wrap:wrap">' +
        '<button class="btn btn-sm btn-outline" id="impersonateBtn" type="button"' + (u.blocked ? ' disabled' : '') + '>Login as this member</button>' +
        '<span class="hint" style="margin:0">Opens their dashboard in this tab, without ever seeing their password — you\'ll need to sign back in as admin afterward.' + (u.blocked ? ' (unblock them first.)' : '') + '</span>' +
      '</div>' +
    '</div>';
  }

  function showGeneratedSecret(title, label, value) {
    var m = modal('<div class="modal-head"><h2>' + esc(title) + '</h2><div class="grow"><button class="btn btn-sm btn-ghost" data-close>Close</button></div></div>' +
      '<div class="modal-body"><p class="hint">Shown once — copy ' + esc(label) + ' now and share it with the member yourself. It will not be shown again.</p>' +
      '<div class="row" style="gap:.5rem"><input readonly value="' + esc(value) + '" id="genSecretBox" style="font-family:monospace;min-width:220px;flex:1">' +
      '<button class="btn btn-sm btn-outline" id="genSecretCopy">Copy</button></div></div>', 'sm');
    m.box.querySelector('#genSecretCopy').onclick = function () { UI.copy(value); };
  }

  function wireCredBlock(root, u, reload) {
    if (!root) return;
    var acctForm = root.querySelector('#acctForm');
    if (acctForm) acctForm.onsubmit = function (e) {
      e.preventDefault();
      var email = root.querySelector('#acctEmail').value.trim();
      var phone = root.querySelector('#acctPhone').value.trim();
      var country = root.querySelector('#acctCountry').value.trim();
      var city = root.querySelector('#acctCity').value.trim();
      var wallet = root.querySelector('#acctWallet').value.trim();
      var patch = {};
      if (email && email.toLowerCase() !== (u.email || '').toLowerCase()) patch.email = email;
      if (phone && phone !== (u.phone || '')) patch.phone = phone;
      if (country !== (u.country || '')) patch.country = country;
      if (city !== (u.city || '')) patch.city = city;
      if (wallet !== (u.usdtAddress || '')) patch.usdtAddress = wallet;
      if (! Object.keys(patch).length) return UI.toast('Change something first', 'err');
      var btn = acctForm.querySelector('button'); btn.disabled = true;
      Store.updateMemberContact(u.id, patch).then(function (r) {
        btn.disabled = false;
        if (!r.ok) return UI.toast(r.error, 'err');
        UI.toast('Profile updated'); reload();
      });
    };
    var pwForm = root.querySelector('#pwForm');
    if (pwForm) pwForm.onsubmit = function (e) {
      e.preventDefault();
      var pw = root.querySelector('#pwNew').value;
      if (!window.confirm('Reset ' + u.name + '’s password? They will be signed out of every device.')) return;
      var btn = pwForm.querySelector('button'); btn.disabled = true;
      Store.resetMemberPassword(u.id, pw || null).then(function (r) {
        btn.disabled = false;
        if (!r.ok) return UI.toast(r.error, 'err');
        root.querySelector('#pwNew').value = '';
        if (r.password) showGeneratedSecret('New password for ' + u.name, 'it', r.password);
        else UI.toast('Password updated. Signed out of ' + r.sessionsRevoked + ' session(s).');
        reload();
      });
    };
    var pinForm = root.querySelector('#pinForm');
    if (pinForm) pinForm.onsubmit = function (e) {
      e.preventDefault();
      var pin = root.querySelector('#pinNew').value.trim();
      if (pin && !/^\d{4,6}$/.test(pin)) return UI.toast('PIN must be 4 to 6 digits', 'err');
      if (!window.confirm('Reset ' + u.name + '’s transaction PIN?')) return;
      var btn = pinForm.querySelector('button'); btn.disabled = true;
      Store.resetMemberPin(u.id, pin || null).then(function (r) {
        btn.disabled = false;
        if (!r.ok) return UI.toast(r.error, 'err');
        root.querySelector('#pinNew').value = '';
        if (r.pin) showGeneratedSecret('New PIN for ' + u.name, 'it', r.pin);
        else UI.toast('PIN updated.');
        reload();
      });
    };
    var sponsorForm = root.querySelector('#sponsorForm');
    if (sponsorForm) sponsorForm.onsubmit = function (e) {
      e.preventDefault();
      var code = root.querySelector('#sponsorCode').value.trim();
      if (!code) return UI.toast('Enter the new sponsor’s code', 'err');
      if (!window.confirm('Change ' + u.name + '’s sponsor to ' + code.toUpperCase() + '? Only future investments will follow the new sponsor — past commissions are not rewritten.')) return;
      var btn = sponsorForm.querySelector('button'); btn.disabled = true;
      Store.updateMemberSponsor(u.id, code).then(function (r) {
        btn.disabled = false;
        if (!r.ok) return UI.toast(r.error, 'err');
        root.querySelector('#sponsorCode').value = '';
        UI.toast('Sponsor changed to ' + r.sponsor.code);
        reload();
      });
    };
    var impBtn = root.querySelector('#impersonateBtn');
    if (impBtn) impBtn.onclick = function () {
      if (!window.confirm('Log in as ' + u.name + '? This replaces your current admin session in this browser tab — you will need to sign back in as admin afterward.')) return;
      impBtn.disabled = true;
      Store.impersonateMember(u.id).then(function (r) {
        if (!r.ok) { impBtn.disabled = false; return UI.toast(r.error, 'err'); }
        location.href = '../user/dashboard.html';
      });
    };
  }

  function capBlock(c, total) {
    if (c.unlimited) return '<p class="hint">No earning cap is set.</p>';
    var over = Number(total) > Number(c.cap) + 0.009;
    return '<div><b>' + money(c.used) + '</b> earned of <b>' + money(c.cap) + '</b> cap (' + c.mult + 'X' + (c.working ? ', working' : ', non-working') + ') — ' + money(c.left) + ' left' +
      (over ? ' ' + UI.badge('OVER THE CAP', 'red') : '') + '</div>' +
      '<div class="meter' + (over ? ' warn' : '') + '"><i style="width:' + Math.min(100, c.pct) + '%"></i></div>';
  }

  /* ---------- alerts list (Alerts page) ---------- */
  function renderAlerts(root, params, after) {
    root.innerHTML = '<div class="empty">Loading…</div>';
    return Store.riskAlerts(params).then(function (r) {
      if (!r.ok) { root.innerHTML = '<div class="banner-bad">' + esc(r.error) + '</div>'; return r; }
      root.innerHTML = r.items.length ? r.items.map(function (a) { return alertCard(a); }).join('') : '<div class="empty">Nothing here. ✓</div>';
      wireCards(root, function () { renderAlerts(root, params, after); });
      if (after) after(r);
      return r;
    });
  }

  /* ---------- watcher: bell, nav badge, popup ---------- */
  function paintBadges(counts) {
    var bell = document.getElementById('riskBell');
    if (bell) {
      var dot = bell.querySelector('.dot');
      dot.hidden = !counts.open; dot.textContent = counts.open > 99 ? '99+' : counts.open;
      bell.classList.toggle('hot', counts.high > 0);
      bell.title = counts.open ? counts.open + ' open alert(s): ' + counts.high + ' high, ' + counts.medium + ' medium, ' + counts.low + ' low' : 'No open alerts';
    }
    var link = document.querySelector('.nav a[href="alerts.html"]');
    if (link) {
      var nb = link.querySelector('.nav-badge');
      if (counts.open) { if (!nb) { nb = document.createElement('b'); nb.className = 'nav-badge'; link.appendChild(nb); } nb.textContent = counts.open; }
      else if (nb) nb.remove();
    }
  }

  function popup(items, counts) {
    var shown = items.slice(0, 5), maxId = Math.max.apply(null, items.map(function (a) { return a.id; }));
    var m = modal('<div class="modal-head"><h2 class="pop-title">🚨 Security alert — ' + items.length + ' new</h2><div class="grow"><button class="btn btn-sm btn-ghost" data-close>Remind me later</button></div></div>' +
      '<div class="modal-body"><p class="small muted">The system found ' + (items.length > 1 ? 'these problems' : 'this problem') + ' on member accounts. Open ' + (items.length > 1 ? 'each' : 'it') + ' to see everything and decide: resolve, ignore, block or sign the member out.</p>' +
      '<div id="popList">' + shown.map(function (a) { return alertCard(a); }).join('') + '</div>' +
      (items.length > shown.length ? '<p class="hint">+ ' + (items.length - shown.length) + ' more on the Alerts page.</p>' : '') +
      '<div class="row" style="margin-top:.8rem"><a class="btn btn-primary" href="' + (document.body.dataset.page === 'alerts' ? '#' : 'alerts.html') + '">Open Alerts page (' + counts.open + ' open)</a></div></div>', 'sm', function () { setSeen(maxId); });
    wireCards(m.box, function () { m.close(); });
    m.box.querySelectorAll('[data-member]').forEach(function (b) { b.addEventListener('click', function () { m.close(); }); });
  }

  function poll() {
    return Store.riskAlerts({ status: 'open', limit: 60 }).then(function (r) {
      if (!r.ok) { if (r.status === 401 && timer) { clearInterval(timer); timer = null; } return; }
      lastCounts = r.counts;
      paintBadges(r.counts);
      var seen = getSeen();
      var fresh = r.items.filter(function (a) { return a.id > seen && (a.severity === 'high' || a.severity === 'medium'); });
      if (!fresh.length) { var onlyLow = r.items.filter(function (a) { return a.id > seen; }); if (onlyLow.length) setSeen(Math.max.apply(null, onlyLow.map(function (a) { return a.id; }))); return; }
      if (openModals === 0 && document.body.dataset.page !== 'alerts') popup(fresh, r.counts);
    });
  }

  /* ---------- watcher: pending withdrawals / open tickets popup — visually separate from the security alerts above,
     and keeps reappearing every 30 minutes for as long as something is still waiting, not just once when it's new ---------- */
  var ACTION_SEEN_KEY = 'net_action_seen', ACTION_LAST_KEY = 'net_action_last_popup', REMIND_MS = 30 * 60 * 1000;
  var LOGIN_POPUP_KEY = 'net_action_show_on_login';   // set by login.html right before redirecting in; read (and cleared) once, here
  var actionTimer = null;
  function getActionSeen() { try { return JSON.parse(localStorage.getItem(ACTION_SEEN_KEY) || '{}'); } catch (e) { return {}; } }
  function setActionSeen(s) { try { localStorage.setItem(ACTION_SEEN_KEY, JSON.stringify(s)); } catch (e) { /* ignore */ } }
  function getActionLast() { try { return Number(localStorage.getItem(ACTION_LAST_KEY)) || 0; } catch (e) { return 0; } }
  function setActionLast(n) { try { localStorage.setItem(ACTION_LAST_KEY, String(n)); } catch (e) { /* ignore */ } }

  function actionCard(kind, a) {
    var who = '<b>' + esc(a.name || 'Member') + '</b> · ' + esc(a.code || '');
    if (kind === 'withdrawal') return '<div class="action-card kind-withdrawal"><h4>💸 Withdrawal pending <span class="muted small">' + esc(a.ref) + '</span></h4><p>' + who + ' requested <b>' + money(a.amount) + '</b> · ' + dt(a.date) + '</p></div>';
    if (kind === 'deposit') return '<div class="action-card kind-deposit"><h4>💰 Deposit pending <span class="muted small">' + esc(a.ref) + '</span></h4><p>' + who + ' sent <b>' + money(a.amount) + '</b> · ' + dt(a.date) + '</p></div>';
    return '<div class="action-card kind-ticket"><h4>🎫 Ticket open <span class="muted small">' + esc(a.ref) + '</span></h4><p>' + who + ' — ' + esc(a.subject) + ' · ' + dt(a.date) + '</p></div>';
  }

  // a loud, attention-grabbing double-beep "ring" — synthesized, no audio file needed, so it never depends on
  // a network fetch or a missing asset. Needs at least one click/key/touch on this page first (browser rule,
  // see unlockAudio above); if that hasn't happened yet, sound is skipped but the popup still shows regardless.
  function playAlertSound() {
    try {
      if (!alertCtx) return;
      if (alertCtx.state === 'suspended') alertCtx.resume();
      var now = alertCtx.currentTime;
      [0, 0.32, 0.9, 1.22].forEach(function (t, i) {
        var osc = alertCtx.createOscillator(), gain = alertCtx.createGain();
        osc.type = 'sine';
        osc.frequency.value = i % 2 === 0 ? 880 : 1046.5;
        gain.gain.setValueAtTime(0, now + t);
        gain.gain.linearRampToValueAtTime(0.9, now + t + 0.02);
        gain.gain.linearRampToValueAtTime(0, now + t + 0.26);
        osc.connect(gain).connect(alertCtx.destination);
        osc.start(now + t); osc.stop(now + t + 0.27);
      });
    } catch (e) { /* sound is a nice-to-have — never block the popup over it */ }
  }

  function actionPopup(withdrawals, deposits, tickets) {
    var items = withdrawals.map(function (w) { return actionCard('withdrawal', w); })
      .concat(deposits.map(function (d) { return actionCard('deposit', d); }))
      .concat(tickets.map(function (t) { return actionCard('ticket', t); }));
    var total = items.length, shown = items.slice(0, 8);
    var parts = [];
    if (withdrawals.length) parts.push(withdrawals.length + ' withdrawal(s) waiting');
    if (deposits.length) parts.push(deposits.length + ' deposit(s) waiting');
    if (tickets.length) parts.push(tickets.length + ' ticket(s) open');
    var links = (withdrawals.length ? '<a class="btn btn-primary" href="payouts.html">Open Payouts (' + withdrawals.length + ')</a>' : '') +
      (deposits.length ? ' <a class="btn btn-primary" href="deposits.html">Open Deposits (' + deposits.length + ')</a>' : '') +
      (tickets.length ? ' <a class="btn btn-primary" href="tickets.html">Open Tickets (' + tickets.length + ')</a>' : '');
    playAlertSound();
    modal('<div class="modal-head"><h2 class="pop-title action">⏰ Action needed — ' + total + '</h2><div class="grow"><button class="btn btn-sm btn-ghost" data-close>Remind me in 30 min</button></div></div>' +
      '<div class="modal-body"><p class="small muted">' + parts.join(' and ') + '. This keeps reminding every 30 minutes until each one is closed.</p>' +
      '<div>' + shown.join('') + '</div>' +
      (total > shown.length ? '<p class="hint">+ ' + (total - shown.length) + ' more.</p>' : '') +
      '<div class="row" style="margin-top:.8rem">' + links + '</div></div>', 'sm');
  }

  function actionPoll() {
    return Store.pendingActions().then(function (r) {
      if (!r.ok) { if (r.status === 401 && actionTimer) { clearInterval(actionTimer); actionTimer = null; } return; }
      var notHidden = function (x) { return !UI.isHidden(x); };
      r = { withdrawals: r.withdrawals.filter(notHidden), deposits: r.deposits.filter(notHidden), tickets: r.tickets.filter(notHidden) };
      var seen = getActionSeen();
      var maxW = r.withdrawals.length ? Math.max.apply(null, r.withdrawals.map(function (w) { return w.id; })) : 0;
      var maxD = r.deposits.length ? Math.max.apply(null, r.deposits.map(function (d) { return d.id; })) : 0;
      var maxT = r.tickets.length ? Math.max.apply(null, r.tickets.map(function (t) { return t.id; })) : 0;
      var hasNew = maxW > (seen.w || 0) || maxD > (seen.d || 0) || maxT > (seen.t || 0);
      var dueForReminder = (r.withdrawals.length || r.deposits.length || r.tickets.length) && (Date.now() - getActionLast() >= REMIND_MS);
      var onPage = ['payouts', 'deposits', 'tickets'].indexOf(document.body.dataset.page) !== -1;
      var justLoggedIn = false;
      try { justLoggedIn = sessionStorage.getItem(LOGIN_POPUP_KEY) === '1'; sessionStorage.removeItem(LOGIN_POPUP_KEY); } catch (e) { /* ignore */ }
      if (justLoggedIn && (r.withdrawals.length || r.deposits.length || r.tickets.length) && openModals === 0) {
        // fresh login: show what's pending every single time, even if already seen/reminded before or sitting on that page
        actionPopup(r.withdrawals, r.deposits, r.tickets);
        setActionLast(Date.now());
      } else if (hasNew && onPage) {
        // already looking at the relevant list (row shows up there on its own) — ring, but don't cover the page with a popup
        playAlertSound();
      } else if ((hasNew || dueForReminder) && openModals === 0 && !onPage) {
        actionPopup(r.withdrawals, r.deposits, r.tickets);
        setActionLast(Date.now());
      }
      setActionSeen({ w: maxW, d: maxD, t: maxT });
    });
  }

  var started = false;
  function watch() {
    if (started) return; started = true;
    var right = document.querySelector('.topbar-right');
    if (right && !document.getElementById('riskBell')) {
      var b = document.createElement('button');
      b.className = 'icon-btn bell'; b.id = 'riskBell'; b.type = 'button'; b.setAttribute('aria-label', 'Security alerts');
      b.innerHTML = '🔔<span class="dot" hidden></span>';
      b.onclick = function () { location.href = 'alerts.html'; };
      right.insertBefore(b, right.firstChild);
    }
    poll();
    timer = setInterval(poll, 45000);
    actionPoll();
    actionTimer = setInterval(actionPoll, 45000);
  }

  global.AdminRisk = { openMember: openMember, watch: watch, renderAlerts: renderAlerts, refresh: poll, counts: function () { return lastCounts; } };
})(window);
