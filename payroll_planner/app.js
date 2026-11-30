(function () {
  'use strict';

  var C = window.PayrollCalc;
  var API = window.PAYROLL_API || '/CVwebapp/api/payroll_planner.php';
  var root = document.getElementById('app');
  var GROUPS = C.GROUPS;
  var GLABEL = { Leaders: 'Leaders', Managers: 'Managers', ICs: 'Individual contributors' };

  var st = { meta: { id: null, name: '' }, data: null, list: [], dirty: false, r: null, income: null };

  /* ---------- helpers ---------- */
  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  function num(v) { v = Number(v); return isFinite(v) ? v : 0; }
  function uid() { return 'p' + Math.random().toString(36).slice(2, 8); }
  function getp(o, p) { return String(p).split('.').reduce(function (a, k) { return a == null ? a : a[k]; }, o); }
  function setp(o, p, v) {
    var ks = String(p).split('.'), last = ks.pop();
    ks.reduce(function (a, k) { return a[k]; }, o)[last] = v;
  }
  function inr(n) {
    n = Math.round(num(n));
    return (n < 0 ? '−' : '') + '₹' + Math.abs(n).toLocaleString('en-IN');
  }
  function lakh(n) { return String(parseFloat((num(n) / 100000).toFixed(2))); }
  function rupeeL(n) { return '₹' + lakh(n) + 'L'; }
  function inputK(r) { return String(Math.round(num(r)) / 1000); }
  function kfmt(n) { return (num(n) / 1000).toLocaleString('en-IN', { maximumFractionDigits: 1 }); }
  function fmt(v, f) {
    if (f === 'k') return kfmt(v);
    if (f === 'k1') return (num(v) / 1000).toLocaleString('en-IN', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    if (f === 'rs') return inr(v);
    if (f === 'pct') return Math.round(num(v) * 100) + '%';
    return String(v);
  }

  /* ---------- plan data ---------- */
  function blank() {
    return {
      version: 1,
      settings: { revenue: 1950000, r0: 1810000, r1: 1950000, r2: 2080000, r3: 2250000, overhead: 600000, keepPct: 30 },
      people: []
    };
  }
  function normalize(d) {
    var b = blank();
    d = d || {};
    d.settings = d.settings || {};
    if (d.settings.r2 == null && d.settings.r1 != null) d.settings.r2 = d.settings.r1;
    if (d.settings.r3 == null && d.settings.r2 != null) d.settings.r3 = num(d.settings.r2) + 200000;
    Object.keys(b.settings).forEach(function (k) {
      d.settings[k] = d.settings[k] == null ? b.settings[k] : num(d.settings[k]);
    });
    d.people = (d.people || []).map(function (p) {
      // Older plans had one variable target and a pool choice per person.
      var legacy = p.variable1 == null && p.variable2 == null;
      var v1 = legacy ? (p.pool === 2 ? 0 : num(p.variable)) : num(p.variable1);
      var v2 = legacy ? (p.pool === 2 ? num(p.variable) : 0) : num(p.variable2);
      return {
        id: p.id || uid(), name: String(p.name || ''),
        group: GROUPS.indexOf(p.group) >= 0 ? p.group : 'ICs',
        email: String(p.email || '').trim(),
        fixed: num(p.fixed), fromClient: Math.max(0, num(p.fromClient)),
        variable1: Math.max(0, v1), variable2: Math.max(0, v2), variable3: Math.max(0, num(p.variable3))
      };
    });
    return d;
  }

  /* ---------- api ---------- */
  function apiErr(r, j) {
    if (r.status === 401 || (j && j.error === 'session_expired')) {
      var e = new Error('Your session expired. Sign in again to continue.');
      e.expired = true;
      return e;
    }
    return new Error((j && j.error) || ('HTTP ' + r.status));
  }
  function post(body) {
    return fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) {
        return r.json().catch(function () { return null; }).then(function (j) {
          if (!r.ok || (j && j.error)) throw apiErr(r, j);
          return j;
        });
      });
  }
  function getList() {
    return fetch(API, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (j) {
        if (!Array.isArray(j)) throw apiErr(r, j);
        return j;
      });
    });
  }
  function showError(e) {
    root.innerHTML = '<div class="card"><h2>Something went wrong</h2><p class="hint">' + esc(e.message || e) + '</p>' +
      (e.expired ? '<a class="btn primary" href="/CVwebapp/login.php">Sign in</a>' : '') + '</div>';
  }

  /* ---------- tooltips ---------- */
  var TIPS = {
    sim: 'Try different revenue figures to see the pool payouts, total payroll and profit. Nothing here is saved until you press Save. Each person\'s pay in the People table uses the current month estimate instead.',
    income: 'Your best estimate of this month\'s service revenue before GST, on the same basis as the scale. It drives Variable earned and Pay this month in the People table. It is saved on its own, with the time of the last update, so it can be changed even when the plan is locked.',
    revenue: 'The month\'s service invoices before GST. Leave out reimbursements and pass-through costs.',
    payout1: 'The share of each Pool 1 variable target that is paid. It is 0% at or below R0 and rises in a straight line to 100% at R1.',
    payout2: 'The share of each Pool 2 variable target that is paid. Pool 2 pays nothing until Pool 1 is full at R1, then rises in a straight line to 100% at R2.',
    payout3: 'The share of each Pool 3 variable target that is paid. Pool 3 pays nothing until Pool 2 is full at R2, then rises in a straight line to 100% at R3.',
    varpaid: 'Variable pay across everyone at this revenue.',
    payroll: 'What CV pays: fixed pay (which can be negative) plus the variable pay earned at this revenue. Pay a client makes directly is not included.',
    profit: 'Revenue minus total payroll minus overhead. This is what the company keeps after paying everyone.',
    scale: 'Three pools on one revenue line. Pool 1 is paid first, from R0 to R1. Pool 2 starts only once Pool 1 is full, from R1 to R2. Pool 3 starts only once Pool 2 is full, from R2 to R3. Each person\'s variable target in a pool is paid at that pool\'s percentage.',
    r0: 'The revenue where variable pay starts. Below it nobody earns any. A sound starting point is fixed payroll plus overhead.',
    r1: 'The revenue where Pool 1 reaches 100% of its variable targets. Pool 2 starts paying from here. Keep the gap from R0 at least as large as the Pool 1 targets.',
    r2: 'The revenue where Pool 2 reaches 100% of its variable targets. Keep the gap from R1 at least as large as the Pool 2 targets.',
    r3: 'The revenue where Pool 3 reaches 100% of its variable targets. Keep the gap from R2 at least as large as the Pool 3 targets.',
    overhead: 'Monthly costs other than payroll, such as rent, software and consultants, before GST. Used for the profit figure and the suggested R0.',
    keep: 'The share of the revenue above R0 that the company keeps while pay is being restored. At 30%, 70% of that surplus can go to variable pay. Used for the suggested R1.',
    people: 'One row per person. Fixed pay is guaranteed. Each pool\'s variable target is paid in full only when that pool reaches 100%.',
    fixed: 'Guaranteed monthly pay from CV in ₹ thousands. Can be negative, for example when a client pays more than the person\'s full income and the excess is offset here.',
    client: 'Income a client pays the person directly, in ₹ thousands a month. It counts toward their pay but is not CV payroll.',
    variable1: 'Monthly variable pay in ₹ thousands from Pool 1, which is paid first. Earned in full only when Pool 1 reaches 100% at R1.',
    variable2: 'Monthly variable pay in ₹ thousands from Pool 2, which only starts once Pool 1 is full. Earned in full only when Pool 2 reaches 100% at R2.',
    variable3: 'Monthly variable pay in ₹ thousands from Pool 3, which only starts once Pool 2 is full. Earned in full only when Pool 3 reaches 100% at R3.',
    share: 'Variable target as a share of full pay (fixed plus from client plus all variable targets).',
    earned: 'The variable pay this person earns at the current month estimate: each pool\'s target times that pool\'s payout percentage.',
    paymonth: 'Fixed plus from client plus the variable pay earned at the current month estimate.'
  };
  function tip(text) {
    return '<span class="q" tabindex="0" role="note" aria-label="' + esc(text) + '" data-tip="' + esc(text) + '">?</span>';
  }

  /* ---------- html builders ---------- */
  // Header: which plan on the left, the actions on the right. A locked plan only offers
  // Save as, Unlock and New, so there are no greyed-out buttons.
  function topBar() {
    var opts = '', locked = !!st.meta.locked;
    if (!st.meta.id) opts += '<option value="">' + esc(st.meta.name || 'Unsaved plan') + '</option>';
    st.list.forEach(function (s) {
      opts += '<option value="' + s.id + '"' + (String(s.id) === String(st.meta.id) ? ' selected' : '') + '>' + esc(s.name) + (+s.locked && String(s.id) !== String(st.meta.id) ? '  ·  locked' : '') + '</option>';
    });
    var meta = locked
      ? '<span class="ph-lock">&#128274; Locked</span><span class="ph-note">Only the current month estimate and the Simulate box can change. Use Save as for an editable copy.</span>'
      : (st.meta.id ? '<span class="ph-note">Lock the plan once it&#39;s agreed, so nobody changes it by accident.</span>' : '<span class="ph-note">Not saved yet.</span>');
    return '<header class="phead"><div class="ph-main">' +
      '<div class="ph-eyebrow">Payroll planner</div>' +
      '<div class="ph-title"><select id="planSel" class="ph-sel" aria-label="Plan">' + opts + '</select>' +
      '<span class="ph-dirty" id="dirty" style="display:none">Unsaved changes</span></div>' +
      '<div class="ph-meta">' + meta + '</div></div>' +
      '<div class="ph-acts">' +
      (locked ? '<button class="btn primary" data-act="saveas">Save as</button>' +
                '<div class="seg"><button data-act="lock">Unlock</button><button data-act="new">New</button></div>'
              : '<button class="btn primary" data-act="save">Save</button>' +
                '<div class="seg"><button data-act="saveas">Save as</button><button data-act="rename">Rename</button><button data-act="lock">&#128274; Lock</button><button data-act="new">New</button></div>' +
                '<button class="btn ghost danger" data-act="delete" title="Delete this plan">Delete</button>') +
      '</div></header>';
  }

  function field(id, label, path, unit, value, tipText) {
    return '<div class="fld"><label for="' + id + '">' + label + tip(tipText) + '</label>' +
      '<input type="text" id="' + id + '" inputmode="decimal" data-path="' + path + '" data-unit="' + unit + '" value="' + esc(value) + '"></div>';
  }

  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function monthLabel(m) { var p = String(m).split('-'); return MONTHS[+p[1] - 1] + ' ' + p[0]; }
  // "2026-11-06 15:42:10" (Indian time, as saved) becomes "6 Nov 2026, 3:42 pm".
  function stampLabel(t) {
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(String(t));
    if (!m) return String(t);
    var h = +m[4], ap = h >= 12 ? 'pm' : 'am';
    return (+m[3]) + ' ' + MON[+m[2] - 1] + ' ' + m[1] + ', ' + (h % 12 || 12) + ':' + m[5] + ' ' + ap;
  }
  function thisMonth() { var n = new Date(); return n.getFullYear() + '-' + ('0' + (n.getMonth() + 1)).slice(-2); }

  function incomePanel() {
    var inc = st.income, now = thisMonth();
    var status = inc
      ? 'Last updated ' + esc(stampLabel(inc.updated_at)) + ' by ' + esc(inc.updated_by)
      : 'Not set yet. The People table shows no earned or pay figures until you add an estimate.';
    var stale = inc && inc.month !== now
      ? '<div class="warn">This estimate is for ' + esc(monthLabel(inc.month)) + '. Update it for ' + esc(monthLabel(now)) + '.</div>' : '';
    return '<div class="card"><h2>Current month estimate' + tip(TIPS.income) + '</h2>' +
      '<div class="hint">Your best estimate of this month&#39;s service revenue before GST. It is saved on its own, so you can update it even when the plan is locked.</div>' +
      '<div class="simrow"><label for="curinc">Estimated income' + (inc ? ' for ' + esc(monthLabel(inc.month)) : '') + '</label>&#8377; ' +
      '<input type="text" id="curinc" inputmode="decimal" value="' + (inc ? esc(lakh(inc.amount)) : '') + '" placeholder="e.g. 19.5">' +
      '<span class="unit">lakh</span><button class="btn primary" data-act="setincome">Update estimate</button></div>' +
      '<p class="status" id="curStatus">' + status + '</p><p class="status" id="curPct"></p>' + stale + '</div>';
  }

  var POOL_COLOR = { 1: '#1a1a2e', 2: '#0F6E56', 3: '#B4482F' };

  function simPanel() {
    var s = st.data.settings;
    return '<div class="card"><h2>Simulate a month' + tip(TIPS.sim) + '</h2>' +
      '<div class="hint">Try a revenue figure to see how much of each pool is paid and what the company keeps. Nothing here is saved, and the People table keeps using the current month estimate.</div>' +
      '<div class="simrow"><label for="rev">If revenue is</label><span class="money">&#8377;<input type="text" id="rev" inputmode="decimal" data-path="settings.revenue" data-unit="lakh" value="' + esc(lakh(s.revenue)) + '"><span class="unit">lakh</span></span>' +
      tip(TIPS.revenue) + '<input type="range" id="revr" data-path="settings.revenue" data-unit="rs" aria-label="Revenue"></div>' +
      '<div class="seclabel">Pools</div><div class="pools" id="pools"></div>' +
      '<div class="seclabel">Company</div><div class="cards three" id="cards"></div></div>';
  }

  // Thresholds R0 to R3 read left to right as a ladder; each shows the suggested value and how
  // it is worked out. Overhead and the company's share sit apart as the assumptions behind them.
  var RUNGS = [
    { k: 'r0', label: 'R0', what: 'Pool 1 starts', sub: 'Variable pay begins' },
    { k: 'r1', label: 'R1', what: 'Pool 1 full', sub: 'Pool 2 starts' },
    { k: 'r2', label: 'R2', what: 'Pool 2 full', sub: 'Pool 3 starts' },
    { k: 'r3', label: 'R3', what: 'Pool 3 full', sub: 'Everyone at 100%' }
  ];
  function scalePanel() {
    var s = st.data.settings;
    var rungs = RUNGS.map(function (g, i) {
      return '<div class="rung" style="--pc:' + POOL_COLOR[Math.min(3, Math.max(1, i))] + '">' +
        '<label for="' + g.k + '"><span class="rk">' + g.label + '</span><span class="rw">' + g.what + '</span>' + tip(TIPS[g.k]) + '</label>' +
        '<div class="rs">' + g.sub + '</div>' +
        '<span class="money">&#8377;<input type="text" id="' + g.k + '" inputmode="decimal" data-path="settings.' + g.k + '" data-unit="lakh" value="' + esc(lakh(s[g.k])) + '"><span class="unit">lakh</span></span>' +
        '<div class="sg" id="sg-' + g.k + '"></div></div>';
    }).join('<div class="rarrow" aria-hidden="true">&rarr;</div>');
    return '<div class="card"><h2>Payout scale' + tip(TIPS.scale) + '</h2>' +
      '<div class="hint">Four revenue thresholds, in &#8377; lakh a month. Each pool rises from 0% to 100% between two of them, and a pool only starts once the one before it is full.</div>' +
      '<div class="seclabel row"><span>Revenue thresholds</span><button class="btn small" data-act="usesuggest">Use all suggested</button></div>' +
      '<div class="ladder">' + rungs + '</div>' +
      '<div class="seclabel">Assumptions behind the suggestions</div>' +
      '<div class="assume">' +
      '<div class="as"><label for="ovh">Overhead' + tip(TIPS.overhead) + '</label><span class="money">&#8377;<input type="text" id="ovh" inputmode="decimal" data-path="settings.overhead" data-unit="lakh" value="' + esc(lakh(s.overhead)) + '"><span class="unit">lakh a month</span></span></div>' +
      '<div class="as"><label for="keep">Company keeps' + tip(TIPS.keep) + '</label><span class="money"><input type="text" id="keep" inputmode="decimal" data-path="settings.keepPct" data-unit="n" value="' + esc(String(s.keepPct)) + '"><span class="unit">% of revenue above R0</span></span></div>' +
      '</div>' +
      '<div id="scaleWarn"></div><div class="chart" id="chart"></div></div>';
  }

  // One row per person, grouped by level. Columns fall into four labelled groups, all in
  // ₹ thousands a month: what is guaranteed, the variable targets per pool, the total at full
  // payout, and what the person gets this month at the current month estimate.
  function numCell(path, unit, value, label, cls) {
    return '<td class="' + (cls || '') + '"><input class="cell' + (num(value) === 0 ? ' z' : '') + '" inputmode="decimal" data-path="' + path + '" data-unit="' + unit + '" value="' + esc(inputK(value)) + '" aria-label="' + label + '"></td>';
  }
  function peoplePanel() {
    var d = st.data, inc = st.income;
    var monthHead = inc ? 'This month at ' + rupeeL(inc.amount) : 'This month';
    var h = '<div class="card"><h2>People' + tip(TIPS.people) + '</h2>' +
      '<div class="hint">All amounts are &#8377; thousands a month. Shaded cells are yours to edit. Pool 1 is paid first, Pool 2 once Pool 1 is full, and Pool 3 once Pool 2 is full. ' +
      'The last two columns use the current month estimate' + (inc ? '' : ', which is not set yet') + '.</div>' +
      '<div class="wrap"><table class="g ppl">' +
      '<colgroup><col class="c-name"><col><col><col><col><col><col><col><col><col></colgroup>' +
      '<thead><tr class="bands"><th></th>' +
      '<th colspan="2" class="b1">Guaranteed</th>' +
      '<th colspan="3" class="b2">Variable target' + tip(TIPS.scale) + '</th>' +
      '<th colspan="2" class="b3">At full payout</th>' +
      '<th colspan="2" class="b4">' + esc(monthHead) + tip(TIPS.paymonth) + '</th></tr>' +
      '<tr><th>Person</th>' +
      '<th class="gs">From CV' + tip(TIPS.fixed) + '</th><th>From client' + tip(TIPS.client) + '</th>' +
      '<th class="gs">Pool 1' + tip(TIPS.variable1) + '</th><th>Pool 2' + tip(TIPS.variable2) + '</th><th>Pool 3' + tip(TIPS.variable3) + '</th>' +
      '<th class="gs">Full pay</th><th>Variable %' + tip(TIPS.share) + '</th>' +
      '<th class="gs now">Variable earned' + tip(TIPS.earned) + '</th><th class="now">Pay</th></tr></thead><tbody>';
    GROUPS.forEach(function (g) {
      var members = d.people.filter(function (p) { return p.group === g; }).length;
      h += '<tr class="grp"><td>' + GLABEL[g] + ' <span class="cnt">' + members + '</span></td>' +
        '<td class="gs" data-v="groups.' + g + '.fixed" data-f="k"></td><td data-v="groups.' + g + '.client" data-f="k"></td>' +
        '<td class="gs" data-v="groups.' + g + '.variable1" data-f="k"></td><td data-v="groups.' + g + '.variable2" data-f="k"></td><td data-v="groups.' + g + '.variable3" data-f="k"></td>' +
        '<td class="gs" data-v="groups.' + g + '.full" data-f="k"></td><td></td>' +
        '<td class="gs now" data-v="cur.groups.' + g + '.earned" data-f="k1"></td><td class="now" data-v="cur.groups.' + g + '.pay" data-f="k1"></td></tr>';
      d.people.forEach(function (p, i) {
        if (p.group !== g) return;
        var path = 'people.' + i;
        h += '<tr class="person"><td><div class="lblrow">' +
          '<input class="txt nm" data-path="' + path + '.name" data-unit="str" value="' + esc(p.name) + '" aria-label="Name">' +
          '<select class="kind" data-path="' + path + '.group" data-unit="str" data-rebuild="1" aria-label="Level" title="Level">' +
          GROUPS.map(function (o) { return '<option value="' + o + '"' + (o === p.group ? ' selected' : '') + '>' + o + '</option>'; }).join('') + '</select>' +
          '<button class="xbtn" data-del="' + i + '" title="Remove" aria-label="Remove person">&times;</button></div>' +
          '<input class="txt email" data-path="' + path + '.email" data-unit="str" value="' + esc(p.email) + '" placeholder="+ email for the employee tool" aria-label="Email"></td>' +
          numCell(path + '.fixed', 'ks', p.fixed, 'Fixed from CV', 'gs') +
          numCell(path + '.fromClient', 'k', p.fromClient, 'From client') +
          numCell(path + '.variable1', 'k', p.variable1, 'Variable, Pool 1', 'gs') +
          numCell(path + '.variable2', 'k', p.variable2, 'Variable, Pool 2') +
          numCell(path + '.variable3', 'k', p.variable3, 'Variable, Pool 3') +
          '<td class="gs" data-v="rows.' + i + '.full" data-f="k"></td><td class="dim" data-v="rows.' + i + '.share" data-f="pct"></td>' +
          '<td class="gs now" data-v="cur.rows.' + i + '.earned" data-f="k1"></td><td class="now pay" data-v="cur.rows.' + i + '.pay" data-f="k1"></td></tr>';
      });
    });
    h += '<tr class="addrow"><td colspan="10"><button data-add="1">+ Add person</button></td></tr>' +
      '<tr class="tot"><td>Total <span class="cnt">' + d.people.length + '</span></td>' +
      '<td class="gs" data-v="total.fixed" data-f="k"></td><td data-v="total.client" data-f="k"></td>' +
      '<td class="gs" data-v="total.variable1" data-f="k"></td><td data-v="total.variable2" data-f="k"></td><td data-v="total.variable3" data-f="k"></td>' +
      '<td class="gs" data-v="total.full" data-f="k"></td><td></td>' +
      '<td class="gs now" data-v="cur.total.earned" data-f="k1"></td><td class="now pay" data-v="cur.total.pay" data-f="k1"></td></tr></tbody></table></div>';
    if (!d.people.length) h += '<div class="empty">No people yet. Add the first person to start planning.</div>';
    return h + '</div>';
  }

  // A native select is as wide as its longest option; size the header one to the chosen name.
  function fitSelect(el) {
    if (!el || !el.options.length) return;
    var c = fitSelect.ctx || (fitSelect.ctx = document.createElement('canvas').getContext('2d'));
    var cs = getComputedStyle(el), o = el.options[el.selectedIndex];
    c.font = cs.fontWeight + ' ' + cs.fontSize + ' ' + cs.fontFamily;
    el.style.width = Math.ceil(c.measureText(o ? o.text : '').width + parseFloat(cs.paddingLeft) + parseFloat(cs.paddingRight) + 6) + 'px';
  }

  function buildAll() {
    root.innerHTML = topBar() + incomePanel() + scalePanel() + simPanel() + peoplePanel();
    if (st.meta.locked) applyLock();
    paint();
    fitSelect(root.querySelector('.ph-sel'));
    setDirty(st.dirty);
  }

  function lockBanner() {
    return '<div class="lockbar">&#128274; This plan is locked. It can\'t be edited, renamed or deleted. The revenue box and the current month estimate still work. Use Save as to make an editable copy, or Unlock to change it.</div>';
  }
  // Everything except the revenue what-if controls becomes read-only.
  function applyLock() {
    root.querySelectorAll('input[data-path],select[data-path]').forEach(function (el) {
      if (el.getAttribute('data-path') !== 'settings.revenue') el.disabled = true;
    });
    ['save', 'rename', 'delete', 'usesuggest'].forEach(function (a) {
      var b = root.querySelector('[data-act="' + a + '"]');
      if (b) b.disabled = true;
    });
    root.querySelectorAll('[data-add],[data-del]').forEach(function (b) { b.disabled = true; });
  }

  /* ---------- painting ---------- */
  function card(cls, label, value, sub, tipText, exact) {
    return '<div class="mc ' + cls + '"><div class="l">' + label + tip(tipText) + '</div><div class="v"' + (exact ? ' title="' + esc(exact) + '"' : '') + '>' + value + '</div><div class="s">' + sub + '</div></div>';
  }

  function paint() {
    var r = C.compute(st.data), s = st.data.settings;
    st.r = r;
    // Per-person pay is worked out at the saved current month estimate, not the simulator.
    var rc = st.income ? C.compute({ people: st.data.people, settings: Object.assign({}, s, { revenue: num(st.income.amount) }) }) : null;
    root.querySelectorAll('[data-v]').forEach(function (el) {
      var path = el.getAttribute('data-v'), f = el.getAttribute('data-f');
      var val = path.indexOf('cur.') === 0 ? (rc ? getp({ cur: rc }, path) : null) : getp(r, path);
      el.textContent = val == null ? '\u2014' : fmt(val, f);
      el.classList.toggle('zero', val != null && Math.round(num(val)) === 0);
      if (f === 'k' || f === 'k1') { if (val == null) el.removeAttribute('title'); else el.title = inr(val); }
    });
    var cp = root.querySelector('#curPct');
    if (cp) cp.textContent = rc ? 'At this income: Pool 1 ' + Math.round(rc.payout1 * 100) + '%, Pool 2 ' + Math.round(rc.payout2 * 100) + '%, Pool 3 ' + Math.round(rc.payout3 * 100) + '%. Profit after payroll ' + inr(rc.profit) + '.' : '';

    var rev = num(s.revenue);
    var rin = root.querySelector('#rev');
    if (rin && document.activeElement !== rin) rin.value = lakh(rev);
    var sl = root.querySelector('#revr');
    if (sl) {
      var top = Math.max(num(s.r1), num(s.r2), r.pools[3].count ? num(s.r3) : 0);
      var span = Math.max(top - num(s.r0), 200000);
      var lo = Math.max(0, Math.min(Math.floor((num(s.r0) - span) / 100000) * 100000, Math.floor(rev / 100000) * 100000));
      var hi = Math.max(Math.ceil((top + span) / 100000) * 100000, Math.ceil(rev / 100000) * 100000);
      sl.min = lo; sl.max = hi; sl.step = 10000; sl.value = rev;
    }

    var pools = root.querySelector('#pools');
    if (pools) {
      var bounds = { 1: ['R0', s.r0, 'R1', s.r1], 2: ['R1', s.r1, 'R2', s.r2], 3: ['R2', s.r2, 'R3', s.r3] };
      pools.innerHTML = [1, 2, 3].map(function (k) {
        var pct = r['payout' + k], n = r.pools[k].count, bd = bounds[k];
        var state = !n ? 'Nobody has a Pool ' + k + ' target' :
          pct >= 1 ? 'Paid in full' :
          rev <= num(bd[1]) ? 'Starts at ' + bd[0] + ' (' + rupeeL(bd[1]) + ')' :
          'Full at ' + bd[2] + ' (' + rupeeL(bd[3]) + ')';
        return '<div class="pool' + (n ? '' : ' off') + '" style="--pc:' + POOL_COLOR[k] + '">' +
          '<div class="ph"><span class="pn">Pool ' + k + '</span>' + tip(TIPS['payout' + k]) + '<span class="pp">' + n + (n === 1 ? ' person' : ' people') + '</span></div>' +
          '<div class="pv">' + Math.round(pct * 100) + '%</div>' +
          '<div class="pbar"><i style="width:' + (pct * 100).toFixed(1) + '%"></i></div>' +
          '<div class="ps">' + state + (n ? ' &middot; ' + rupeeL(r.pools[k].earned) + ' of ' + rupeeL(r.pools[k].variable) : '') + '</div></div>';
      }).join('');
    }

    var cards = root.querySelector('#cards');
    if (cards) {
      cards.innerHTML =
        card('', 'Variable paid', rupeeL(r.total.earned), 'of ' + rupeeL(r.total.variable) + ' at full payout', TIPS.varpaid, inr(r.total.earned)) +
        card('', 'Total payroll', rupeeL(r.total.cv), 'fixed ' + rupeeL(r.total.fixed) + ' + variable ' + rupeeL(r.total.earned) + (r.total.client > 0 ? '<br>plus ' + rupeeL(r.total.client) + ' paid by clients' : ''), TIPS.payroll, inr(r.total.cv)) +
        card(r.profit < 0 ? 'bad' : 'good', 'Profit after payroll', rupeeL(r.profit), 'revenue &minus; payroll &minus; ' + rupeeL(s.overhead) + ' overhead', TIPS.profit, inr(r.profit));
    }

    // Suggested threshold under each rung, amber when the current value is below it
    var kp = Math.round(num(s.keepPct)), sh = 100 - kp;
    var why = {
      r0: 'fixed ' + rupeeL(r.total.fixed) + ' + overhead ' + rupeeL(s.overhead),
      r1: 'R0 + Pool 1 targets ' + rupeeL(r.pools[1].variable) + ' &divide; ' + sh + '%',
      r2: 'R1 + Pool 2 targets ' + rupeeL(r.pools[2].variable) + ' &divide; ' + sh + '%',
      r3: 'R2 + Pool 3 targets ' + rupeeL(r.pools[3].variable) + ' &divide; ' + sh + '%'
    };
    RUNGS.forEach(function (g) {
      var el = root.querySelector('#sg-' + g.k);
      if (!el) return;
      var sv = r.suggested[g.k], cur = num(s[g.k]);
      var same = Math.abs(sv - cur) < 5000;
      el.className = 'sg' + (same ? ' ok' : (cur < sv ? ' low' : ''));
      el.innerHTML = (same ? '&#10003; Matches suggested' : 'Suggested <b>' + rupeeL(sv) + '</b>') + '<span class="why">= ' + why[g.k] + '</span>';
    });

    var warn = root.querySelector('#scaleWarn');
    if (warn) {
      var msgs = [];
      if (r.broken1) msgs.push('R1 needs to be higher than R0 for Pool 1 to work.');
      else if (r.underfunded1) msgs.push('The gap between R0 and R1 (' + rupeeL(num(s.r1) - num(s.r0)) + ') is smaller than the Pool 1 targets (' + rupeeL(r.pools[1].variable) +
        '), so near R1 variable pay can exceed the revenue above R0. Widen the gap or use the suggested values.');
      if (r.broken2) msgs.push('R2 needs to be higher than R1 for Pool 2 to work.');
      else if (r.underfunded2) msgs.push('The gap between R1 and R2 (' + rupeeL(num(s.r2) - num(s.r1)) + ') is smaller than the Pool 2 targets (' + rupeeL(r.pools[2].variable) +
        '), so near R2 variable pay can exceed the revenue above R0. Widen the gap or use the suggested values.');
      if (r.broken3) msgs.push('R3 needs to be higher than R2 for Pool 3 to work.');
      else if (r.underfunded3) msgs.push('The gap between R2 and R3 (' + rupeeL(num(s.r3) - num(s.r2)) + ') is smaller than the Pool 3 targets (' + rupeeL(r.pools[3].variable) +
        '), so near R3 variable pay can exceed the revenue above R0. Widen the gap or use the suggested values.');
      if (num(s.r0) < r.total.fixed + num(s.overhead) - 1) msgs.push('R0 is below fixed payroll plus overhead (' + rupeeL(r.total.fixed + num(s.overhead)) +
        '), so variable pay can start while the company is still making a loss.');
      warn.innerHTML = msgs.map(function (m) { return '<div class="warn">' + esc(m) + '</div>'; }).join('');
    }

    paintChart(r);
  }

  function paintChart(r) {
    var el = root.querySelector('#chart');
    if (!el) return;
    var s = st.data.settings, r0 = num(s.r0), r1 = num(s.r1), r2 = num(s.r2), r3 = num(s.r3), rev = num(s.revenue);
    var has1 = r.pools[1].count > 0, has2 = r.pools[2].count > 0, has3 = r.pools[3].count > 0;
    var top = Math.max(r1, has2 ? r2 : r1, has3 ? r3 : r1);
    var span = Math.max(top - r0, 100000);
    var xmin = Math.max(0, Math.min(r0 - span * 0.25, rev - span * 0.1));
    var xmax = Math.max(top + span * 0.25, rev + span * 0.1);
    var L = 46, R = 18, T = 34, B = 56, W = 1000, H = 280;
    var pw = W - L - R, ph = H - T - B;
    function X(v) { return L + (v - xmin) / (xmax - xmin) * pw; }
    function Y(p) { return T + (1 - p) * ph; }
    function clampX(v) { return Math.max(xmin, Math.min(v, xmax)); }
    function poly(a, b, color, dash) {
      a = clampX(a); b = clampX(Math.max(b, a));
      var pts = [[xmin, 0], [a, 0], [b, 1], [xmax, 1]];
      return '<polyline fill="none" stroke="' + color + '" stroke-width="2.5" stroke-linejoin="round"' + (dash ? ' stroke-dasharray="' + (dash === 'dot' ? '2 4' : '7 4') + '"' : '') + ' points="' +
        pts.map(function (p) { return X(p[0]).toFixed(1) + ',' + Y(p[1]).toFixed(1); }).join(' ') + '"/>';
    }
    var out = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Payout percentage by revenue for each pool">';
    [0, 0.5, 1].forEach(function (p) {
      out += '<line x1="' + L + '" y1="' + Y(p) + '" x2="' + (W - R) + '" y2="' + Y(p) + '" stroke="#e5e7ef" stroke-width="1"/>' +
        '<text x="' + (L - 8) + '" y="' + (Y(p) + 4) + '" font-size="12" fill="#6b7280" text-anchor="end">' + Math.round(p * 100) + '%</text>';
    });
    if (has1) out += poly(r0, r1, '#1a1a2e', false);
    if (has2) out += poly(r1, r2, '#0F6E56', true);
    if (has3) out += poly(r2, r3, '#B4482F', 'dot');
    [['R0', r0, 19], ['R1', r1, 32], ['R2', r2, 19]].concat(has3 ? [['R3', r3, 32]] : []).forEach(function (m) {
      if (m[1] < xmin || m[1] > xmax) return;
      out += '<line x1="' + X(m[1]) + '" y1="' + Y(0) + '" x2="' + X(m[1]) + '" y2="' + (Y(0) + 5) + '" stroke="#6b7280" stroke-width="1"/>' +
        '<text x="' + X(m[1]) + '" y="' + (Y(0) + m[2]) + '" font-size="12" fill="#4b5563" text-anchor="middle">' + m[0] + ' ' + rupeeL(m[1]) + '</text>';
    });
    var mx = X(rev);
    var label = 'Simulated ' + rupeeL(rev) + (has1 ? ': Pool 1 ' + Math.round(r.payout1 * 100) + '%' : '') + (has2 ? (has1 ? ', ' : ': ') + 'Pool 2 ' + Math.round(r.payout2 * 100) + '%' : '') + (has3 ? (has1 || has2 ? ', ' : ': ') + 'Pool 3 ' + Math.round(r.payout3 * 100) + '%' : '');
    var anchor = mx > W - 230 ? 'end' : (mx < L + 230 ? 'start' : 'middle');
    out += '<line x1="' + mx + '" y1="' + Y(1) + '" x2="' + mx + '" y2="' + Y(0) + '" stroke="#C9972A" stroke-width="1.5" stroke-dasharray="4 3"/>';
    if (has1) out += '<circle cx="' + mx + '" cy="' + Y(r.payout1) + '" r="5" fill="#1a1a2e" stroke="#ffffff" stroke-width="1.5"/>';
    if (has2) out += '<circle cx="' + mx + '" cy="' + Y(r.payout2) + '" r="4" fill="#0F6E56" stroke="#ffffff" stroke-width="1.5"/>';
    if (has3) out += '<circle cx="' + mx + '" cy="' + Y(r.payout3) + '" r="3.5" fill="#B4482F" stroke="#ffffff" stroke-width="1.5"/>';
    out += '<text x="' + mx + '" y="' + (T - 12) + '" font-size="12" font-weight="600" fill="#1a1a2e" text-anchor="' + anchor + '">' + label + '</text>';
    var lx = L;
    if (has1) { out += '<line x1="' + lx + '" y1="' + (H - 8) + '" x2="' + (lx + 22) + '" y2="' + (H - 8) + '" stroke="#1a1a2e" stroke-width="2.5"/><text x="' + (lx + 28) + '" y="' + (H - 4) + '" font-size="12" fill="#4b5563">Pool 1, paid first</text>'; lx += 160; }
    if (has2) { out += '<line x1="' + lx + '" y1="' + (H - 8) + '" x2="' + (lx + 22) + '" y2="' + (H - 8) + '" stroke="#0F6E56" stroke-width="2.5" stroke-dasharray="7 4"/><text x="' + (lx + 28) + '" y="' + (H - 4) + '" font-size="12" fill="#4b5563">Pool 2, paid after Pool 1</text>'; lx += 200; }
    if (has3) out += '<line x1="' + lx + '" y1="' + (H - 8) + '" x2="' + (lx + 22) + '" y2="' + (H - 8) + '" stroke="#B4482F" stroke-width="2.5" stroke-dasharray="2 4"/><text x="' + (lx + 28) + '" y="' + (H - 4) + '" font-size="12" fill="#4b5563">Pool 3, paid after Pool 2</text>';
    el.innerHTML = out + '</svg>';
  }

  /* ---------- state changes ---------- */
  function setDirty(v) {
    st.dirty = v;
    var el = root.querySelector('#dirty');
    if (el) el.style.display = v ? '' : 'none';
  }

  function onEdit(e) {
    var t = e.target;
    var p = t.getAttribute && t.getAttribute('data-path');
    if (!p) return;
    var isRev = p === 'settings.revenue';
    if (st.meta.locked && !isRev) return;
    var u = t.getAttribute('data-unit'), val;
    if (u === 'lakh') val = Math.max(0, Math.round(num(t.value.replace(/[,\s]/g, '')) * 100000));
    else if (u === 'rs') val = Math.max(0, Math.round(num(t.value)));
    else if (u === 'ks') val = Math.round(num(t.value.replace(/[,\s]/g, '')) * 1000);
    else if (u === 'k') val = Math.max(0, Math.round(num(t.value.replace(/[,\s]/g, '')) * 1000));
    else if (u === 'n') val = Math.max(0, num(t.value.replace(/[,\s]/g, '')));
    else val = t.value;
    setp(st.data, p, val);
    if ((u === 'k' || u === 'ks') && t.classList.contains('cell')) t.classList.toggle('z', !num(val));
    if (!(st.meta.locked && isRev)) setDirty(true);
    if (t.hasAttribute('data-rebuild') && e.type === 'change') { buildAll(); return; }
    paint();
  }

  function save(asNew) {
    var name = st.meta.name;
    if (asNew || !st.meta.id || !name) {
      name = window.prompt('Plan name', name || '');
      if (!name || !name.trim()) return;
      name = name.trim();
    }
    post({ action: 'save', id: asNew ? null : st.meta.id, name: name, data: st.data }).then(function (j) {
      st.meta = { id: j.id, name: j.name, locked: false };
      return getList();
    }).then(function (list) {
      st.list = list;
      st.dirty = false;
      buildAll();
    }).catch(function (e) { window.alert('Save failed: ' + e.message); });
  }

  function openPlan(id) {
    return post({ action: 'load', id: id }).then(function (j) {
      st.meta = { id: j.plan.id, name: j.plan.name, locked: !!(+j.plan.locked) };
      st.data = normalize(j.plan.data);
      st.dirty = false;
      buildAll();
    });
  }

  function newBlank(name) {
    st.meta = { id: null, name: name || '' };
    st.data = blank();
    st.dirty = true;
    buildAll();
  }

  function confirmDiscard() { return !st.dirty || window.confirm('You have unsaved changes. Discard them?'); }

  function onClick(e) {
    var t = e.target.closest('[data-del],[data-add],[data-act]');
    if (!t) return;
    if (t.disabled) return;
    if (t.hasAttribute('data-add')) {
      st.data.people.push({ id: uid(), name: 'New person', email: '', group: 'ICs', fixed: 0, fromClient: 0, variable1: 0, variable2: 0, variable3: 0 });
      setDirty(true); buildAll(); return;
    }
    if (t.hasAttribute('data-del')) {
      st.data.people.splice(+t.getAttribute('data-del'), 1);
      setDirty(true); buildAll(); return;
    }
    var act = t.getAttribute('data-act');
    if (act === 'save') save(false);
    else if (act === 'saveas') save(true);
    else if (act === 'usesuggest') {
      st.data.settings.r0 = st.r.suggested.r0;
      st.data.settings.r1 = st.r.suggested.r1;
      st.data.settings.r2 = st.r.suggested.r2;
      st.data.settings.r3 = st.r.suggested.r3;
      setDirty(true); buildAll();
    } else if (act === 'setincome') {
      var inp = root.querySelector('#curinc');
      var txt = inp ? inp.value.replace(/[,\s]/g, '') : '';
      if (txt === '' || !isFinite(Number(txt)) || Number(txt) < 0) { window.alert('Enter the estimate in lakh, for example 19.5'); return; }
      post({ action: 'setincome', amount: Math.round(Number(txt) * 100000) }).then(function (j) {
        st.income = j.income;
        buildAll();
      }).catch(function (err) { window.alert('Could not save the estimate: ' + err.message); });
    } else if (act === 'lock') {
      if (!st.meta.id) { window.alert('Save this plan first, then lock it.'); return; }
      var lockIt = !st.meta.locked;
      if (lockIt && st.dirty) { window.alert('Save your changes before locking, so the lock covers what you want to keep.'); return; }
      if (!lockIt && !window.confirm('Unlock "' + st.meta.name + '"? Anyone with access will be able to change it.')) return;
      post({ action: 'lock', id: st.meta.id, locked: lockIt }).then(getList).then(function (list) {
        st.list = list; st.meta.locked = lockIt; buildAll();
      }).catch(function (err) { window.alert((lockIt ? 'Lock' : 'Unlock') + ' failed: ' + err.message); });
    } else if (act === 'rename') {
      var nn = window.prompt('Plan name', st.meta.name || '');
      if (nn && nn.trim()) { st.meta.name = nn.trim(); setDirty(true); if (st.meta.id) save(false); else buildAll(); }
    } else if (act === 'new') {
      if (!confirmDiscard()) return;
      newBlank('');
    } else if (act === 'delete') {
      if (!st.meta.id) { window.alert('This plan has not been saved yet.'); return; }
      if (!window.confirm('Delete "' + st.meta.name + '"? This cannot be undone.')) return;
      post({ action: 'delete', id: st.meta.id }).then(getList).then(function (list) {
        st.list = list;
        if (list.length) return openPlan(list[0].id);
        newBlank('');
      }).catch(function (err) { window.alert('Delete failed: ' + err.message); });
    }
  }

  function onSelect(e) {
    var t = e.target;
    if (t.id !== 'planSel' || !t.value) return;
    if (!confirmDiscard()) { buildAll(); return; }
    openPlan(t.value).catch(function (err) { window.alert('Could not open: ' + err.message); buildAll(); });
  }

  /* ---------- tooltip behaviour ---------- */
  var tipEl = document.createElement('div');
  tipEl.className = 'tip';
  tipEl.style.display = 'none';
  document.body.appendChild(tipEl);
  function showTip(t) {
    tipEl.textContent = t.getAttribute('data-tip');
    tipEl.style.display = 'block';
    var r = t.getBoundingClientRect(), w = tipEl.offsetWidth, h = tipEl.offsetHeight;
    var left = Math.min(Math.max(8, r.left + r.width / 2 - w / 2), window.innerWidth - w - 8);
    var top = r.top - h - 8;
    if (top < 8) top = r.bottom + 8;
    tipEl.style.left = left + 'px';
    tipEl.style.top = top + 'px';
  }
  function hideTip() { tipEl.style.display = 'none'; }
  function qOf(e) { return e.target.closest ? e.target.closest('.q') : null; }
  root.addEventListener('mouseover', function (e) { var t = qOf(e); if (t) showTip(t); });
  root.addEventListener('mouseout', function (e) { if (qOf(e)) hideTip(); });
  root.addEventListener('focusin', function (e) { var t = qOf(e); if (t) showTip(t); });
  root.addEventListener('click', function (e) { var t = qOf(e); if (t) { if (tipEl.style.display === 'block') hideTip(); else showTip(t); } });
  window.addEventListener('scroll', hideTip, true);

  root.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && e.target.id === 'curinc') { e.preventDefault(); var b = root.querySelector('[data-act="setincome"]'); if (b) b.click(); }
  });
  root.addEventListener('input', onEdit);
  root.addEventListener('change', function (e) { onEdit(e); onSelect(e); });
  root.addEventListener('click', onClick);
  root.addEventListener('focusout', function (e) {
    var t = e.target;
    if (qOf(e)) hideTip();
    if (t.getAttribute && t.getAttribute('data-unit') === 'lakh') t.value = lakh(getp(st.data, t.getAttribute('data-path')));
  });
  window.addEventListener('beforeunload', function (e) {
    if (st.dirty) { e.preventDefault(); e.returnValue = ''; }
  });

  /* ---------- boot ---------- */
  // The estimate is a nice-to-have on first paint: a failure here must not block the plans.
  var incomeLoad = post({ action: 'income' }).then(function (j) { st.income = j.income || null; }).catch(function () { st.income = null; });
  Promise.all([getList(), incomeLoad]).then(function (res) {
    var list = res[0];
    st.list = list;
    if (list.length) return openPlan(list[0].id);
    newBlank('');
  }).catch(showError);
})();
