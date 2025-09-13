<?php
defined('ABSPATH') || exit;

use OtslrGf\Includes\OtslrFormBean;

if (!function_exists('otslr_logger')) {
  function otslr_logger($m,$c=[],$f='otslr.log'){
    error_log('[OTSLR] '.$m.' | '.(function_exists('wp_json_encode')?wp_json_encode($c):json_encode($c)));
  }
}

$bean_loaded        = class_exists('\OtslrGf\Includes\OtslrFormBean');
$calendar_shortcode = $bean_loaded ? OtslrFormBean::$calendar_shortcode : '[gravitycalendar id="4" secret="8a0c169ded92"]';

// membership gate
$user_id = get_current_user_id();
$has_active_subscription = false;
if ($user_id && class_exists('MeprUser')) {
  $mepr_user       = new MeprUser($user_id);
  $active_sub_ids  = (array) $mepr_user->active_product_subscriptions('ids');
  $has_active_subscription = !empty($active_sub_ids);
}

// view tabs
$view            = (isset($_GET['view']) && $_GET['view'] === 'list') ? 'list' : 'calendar';
$calendar_active = $view === 'calendar' ? 'active' : '';
$list_active     = $view === 'list' ? 'active' : '';

// zip terms (best effort)
$zip_terms = [];
if ($bean_loaded) {
  $terms = get_terms(['taxonomy' => OtslrFormBean::$zip_tax, 'hide_empty' => false]);
  $zip_terms = is_wp_error($terms) ? [] : $terms;
}

// fallbacks if the runtime localization isn’t there for any reason
$fallback_entries_rel = wp_make_link_relative( rest_url('otslr/v1/entries') );
$fallback_members_rel = wp_make_link_relative( rest_url('otslr/v1/members') );

// admin calendar block (optional)
$admin_calendar = current_user_can('manage_options') ? do_shortcode($calendar_shortcode) : '';
?>
<style>
:root{--otslr-bg:#0C2F1A;--otslr-surface:#ECFBEA;--otslr-accent:#44D62C;--otslr-text:#0C2F1A;--otslr-muted:#6d6d6d;--otslr-border:rgba(12,47,26,.15)}
.otslr-calendar-template{background:var(--otslr-surface);border:1px solid var(--otslr-border);border-radius:16px;padding:20px}
.otslr-admin-calendar{margin-bottom:16px}
.otslr-notice{background:#fff3cd;border:1px solid #ffe69c;border-radius:12px;padding:14px 16px;color:#664d03}
.otslr-account-navigation ul{display:flex;gap:8px;list-style:none;margin:0 0 16px 0;padding:0;border-bottom:1px solid var(--otslr-border)}
.otslr-account-navigation li{margin:0}
.otslr-account-navigation a{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;border:1px solid transparent;border-radius:10px 10px 0 0;text-decoration:none;color:var(--otslr-muted);font-weight:600}
.otslr-account-navigation li.active a{color:var(--otslr-text);border-color:var(--otslr-border);border-bottom-color:var(--otslr-surface);background:#fff}
.otslr-calendar-template__views{position:relative}
.otslr-pane{display:none;animation:otslrFade .18s linear}
.otslr-pane.active{display:block}
@keyframes otslrFade{from{opacity:.5;transform:translateY(2px)}to{opacity:1;transform:none}}
.otslr-toolbar{display:flex;justify-content:space-between;align-items:center;margin:0 0 12px 0}
.otslr-toolbar__right{display:flex;gap:8px}
.otslr-btn{appearance:none;border:1px solid var(--otslr-border);background:#fff;border-radius:10px;padding:8px 12px;cursor:pointer;font-weight:600}
.otslr-btn[aria-pressed="true"]{border-color:var(--otslr-accent)}
.otslr-filters{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px 0;align-items:center}
.otslr-chip{display:inline-flex;align-items:center;padding:6px 10px;border:1px solid var(--otslr-border);border-radius:999px;background:#fff;color:var(--otslr-text);cursor:pointer}
.otslr-chip[aria-pressed="true"]{border-color:var(--otslr-accent)}
.otslr-field{display:inline-flex;align-items:center;gap:6px}
.otslr-input{border:1px solid var(--otslr-border);border-radius:10px;padding:8px 10px;background:#fff}
.otslr-list{display:grid;gap:10px}
.otslr-card{display:flex;justify-content:space-between;gap:12px;border:1px solid var(--otslr-border);border-radius:12px;background:#fff;padding:12px}
.otslr-card h4{margin:0;font-size:14px}
.otslr-card small{color:var(--otslr-muted)}
@media (max-width:768px){.otslr-card{flex-direction:column}}

/* ===== List layout + members panel ===== */
#otslr-pane-list{display:grid;grid-template-columns:1fr;gap:12px}
@media (min-width:980px){
  #otslr-pane-list{grid-template-columns:2fr 1fr;align-items:start}
  #otslr-results{grid-column:1}
  .otslr-subscribers,.otslr-sub-data{grid-column:2}
}
.otslr-subscribers{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px;padding:6px 0;overflow-x:auto;scrollbar-width:thin}
.otslr-subscribers::-webkit-scrollbar{height:8px}
.otslr-subscribers::-webkit-scrollbar-thumb{background:var(--otslr-border);border-radius:999px}
.otslr-sub{display:inline-flex;align-items:center;gap:8px;padding:8px 12px;border:1px solid var(--otslr-border);border-radius:999px;background:#fff;color:var(--otslr-text);font-weight:600;cursor:pointer;transition:transform .12s ease,box-shadow .12s ease,border-color .12s ease,background .12s ease,color .12s ease;user-select:none}
.otslr-sub:hover{transform:translateY(-1px);border-color:var(--otslr-accent)}
.otslr-sub:focus-visible{outline:2px solid var(--otslr-accent);outline-offset:2px}
.otslr-sub.active{background:var(--otslr-accent);color:#fff;border-color:var(--otslr-accent);box-shadow:0 6px 14px rgba(68,214,44,.25)}
.otslr-sub-data{border:1px solid var(--otslr-border);border-radius:12px;background:#fff;padding:14px}
.otslr-sub-data>div{margin:8px 0;line-height:1.35}
.otslr-sub-data strong{color:var(--otslr-muted);font-weight:700;margin-right:6px}
.otslr-sub-data__address{white-space:normal;word-break:break-word}
.otslr-list .otslr-card{align-items:flex-start}
.otslr-list .otslr-card small{display:block;margin-top:4px}
</style>

<div class="otslr-calendar-template" data-default-view="<?php echo esc_attr($view); ?>">
  <?php if ($admin_calendar): ?>
    <div class="otslr-admin-calendar"><?php echo $admin_calendar; ?></div>
  <?php endif; ?>

  <?php if (!$has_active_subscription && !current_user_can('manage_options')): ?>
    <div class="otslr-notice">You need an active membership to view this content.</div>
  <?php else: ?>
    <div class="otslr-account-navigation" role="tablist">
      <ul>
        <li class="<?php echo esc_attr($calendar_active); ?>">
          <a href="<?php echo esc_url(add_query_arg('view','calendar')); ?>" role="tab" aria-selected="<?php echo $view==='calendar'?'true':'false'; ?>" data-view="calendar">Calendar View</a>
        </li>
        <li class="<?php echo esc_attr($list_active); ?>">
          <a href="<?php echo esc_url(add_query_arg('view','list')); ?>" role="tab" aria-selected="<?php echo $view==='list'?'true':'false'; ?>" data-view="list">List View</a>
        </li>
      </ul>
    </div>

    <div class="otslr-toolbar">
      <div class="otslr-filters">
        <div class="otslr-field">
          <label for="otslr-date-from">From</label>
          <input id="otslr-date-from" class="otslr-input" type="date">
        </div>
        <div class="otslr-field">
          <label for="otslr-date-to">To</label>
          <input id="otslr-date-to" class="otslr-input" type="date">
        </div>
        <div class="otslr-field" id="otslr-zip-chips">
          <?php foreach ($zip_terms as $t): ?>
            <button type="button" class="otslr-chip" data-zip="<?php echo esc_attr($t->name); ?>"><?php echo esc_html($t->name); ?></button>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="otslr-toolbar__right">
        <button type="button" class="otslr-btn" data-action="today">Today</button>
        <button type="button" class="otslr-btn" data-action="refresh">Refresh</button>
      </div>
    </div>

    <main class="otslr-calendar-template__views">
      <div class="otslr-pane <?php echo $view==='calendar'?'active':''; ?>" id="otslr-pane-calendar">
        <?php echo do_shortcode($calendar_shortcode); ?>
      </div>

      <div class="otslr-pane <?php echo $view==='list'?'active':''; ?>" id="otslr-pane-list">
        <div id="otslr-results" class="otslr-list"></div>
        <div class="otslr-subscribers" id="otslr-subscribers"></div>
        <div class="otslr-sub-data" id="otslr-sub-data">
          <div class="otslr-sub-data__address" id="otslr-sub-address"></div>
          <div class="otslr-sub-data__plan" id="otslr-sub-plan"></div>
          <div class="otslr-sub-data__started" id="otslr-sub-started"></div>
          <div class="otslr-sub-data__renew" id="otslr-sub-renew"></div>
        </div>
      </div>
    </main>
  <?php endif; ?>
</div>

<script>
(function(){
  const root = document.querySelector('.otslr-calendar-template');
  if (!root) return;

  // ---------- Config first (avoid TDZ across mixed scripts) ----------
  var cfg   = window.OtslrGf || {};
  var rest  = cfg.rest || {};
  var NONCE = String(
    rest.nonce ||
    (window.otslrForms && window.otslrForms.restNonce) ||
    (window.wpApiSettings && window.wpApiSettings.nonce) ||
    ''
  );
  var endpoints = {
    entries: (rest.entriesAbs || rest.entries || <?php echo json_encode($fallback_entries_rel); ?>),
    members: (rest.membersAbs || rest.members || <?php echo json_encode($fallback_members_rel); ?>)
  };

  function apiPost(url, payload){
    var headers = {'Content-Type':'application/json'};
    if (NONCE && NONCE.length > 8) headers['X-WP-Nonce'] = NONCE;
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify(payload || {})
    }).then(async (r) => {
      if (r.ok) return r.json();
      let msg = {};
      try { msg = await r.json(); } catch(e) {}
      throw msg || {error:'Request failed', status:r.status};
    });
  }
  var debounce = function(fn, ms){ var t; return function(){ clearTimeout(t); var a=arguments; t=setTimeout(function(){ fn.apply(null,a); }, ms||200); }; };
  var fmt = function(d){ try{ var dt=new Date(d); return isNaN(dt) ? (d||'') : dt.toLocaleString(); } catch(e){ return d||''; } };

  // ---------- Tabs / panes ----------
  const panes = {
    calendar: document.getElementById('otslr-pane-calendar'),
    list:     document.getElementById('otslr-pane-list')
  };
  const tabs = root.querySelectorAll('.otslr-account-navigation a[data-view]');

  function loadEntriesThenMembers(){
    if (loadEntriesThenMembers._busy) return;
    loadEntriesThenMembers._busy = true;
    fetchRows().then(fetchMembers).finally(function(){ loadEntriesThenMembers._busy = false; });
  }

  function setActive(view, push){
    for (const t of tabs) {
      const v  = t.getAttribute('data-view');
      const li = t.closest('li');
      const on = v === view;
      if (li) li.classList.toggle('active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
    }
    if (panes.calendar) panes.calendar.classList.toggle('active', view === 'calendar');
    if (panes.list)     panes.list.classList.toggle('active',     view === 'list');

    const url = new URL(window.location.href);
    url.searchParams.set('view', view);
    if (push) history.pushState({view}, '', url.toString());
    else      history.replaceState({view}, '', url.toString());

    if (view === 'list') loadEntriesThenMembers();
  }

  for (const t of tabs) {
    t.addEventListener('click', function(e){
      e.preventDefault();
      setActive(this.getAttribute('data-view') || 'calendar', true);
    });
  }

  window.addEventListener('popstate', function(e){
    const view = (e.state && e.state.view) || new URL(location.href).searchParams.get('view') || 'calendar';
    setActive(view, false);
  });

  const initView = new URL(location.href).searchParams.get('view') || root.getAttribute('data-default-view') || 'calendar';
  setActive(initView, false);

  // ---------- Entries (GF) ----------
  const chipsWrap = document.getElementById('otslr-zip-chips');
  const inputFrom = document.getElementById('otslr-date-from');
  const inputTo   = document.getElementById('otslr-date-to');
  const results   = document.getElementById('otslr-results');
  const toolbar   = root.querySelector('.otslr-toolbar');

  var state = { zip:'', from:'', to:'' };

  function renderRows(rows){
    if (!results) return;
    results.innerHTML = '';
    if (!rows || !rows.length){
      results.innerHTML = '<div class="otslr-card"><div><h4>No results</h4><small>Adjust filters</small></div></div>';
      return;
    }
    rows.forEach(function(r){
      var el = document.createElement('div'); el.className = 'otslr-card';
      var left  = document.createElement('div');
      var right = document.createElement('div');

      var title = r.zip ? ('ZIP '+String(r.zip)) : (r.email || 'Appointment');
      left.innerHTML = '<h4>'+title+'</h4><small>Created: '+(r.created||'')+'</small>';
      right.innerHTML = '<div><div><strong>Start:</strong> '+fmt(r.start)+'</div><div><strong>End:</strong> '+fmt(r.end)+'</div></div>';

      el.appendChild(left); el.appendChild(right);
      results.appendChild(el);
    });
  }

  function fetchRows(){
    return apiPost(endpoints.entries, {
      zip_code:  state.zip || '',
      date_from: state.from || '',
      date_to:   state.to   || '',
      limit:     300
    })
    .then(function(rows){
      window.__otslrRows = Array.isArray(rows) ? rows : [];
      renderRows(window.__otslrRows);
    })
    .catch(function(){
      window.__otslrRows = [];
      renderRows([]);
    });
  }
  var fetchRowsDebounced = debounce(fetchRows, 200);

  if (chipsWrap){
    chipsWrap.addEventListener('click', function(e){
      var b = e.target.closest('.otslr-chip'); if (!b) return;
      for (const x of chipsWrap.querySelectorAll('.otslr-chip')) x.setAttribute('aria-pressed','false');
      if (state.zip === b.getAttribute('data-zip')) { state.zip=''; b.setAttribute('aria-pressed','false'); }
      else { state.zip = b.getAttribute('data-zip'); b.setAttribute('aria-pressed','true'); }
      fetchRowsDebounced();
    });
  }
  if (inputFrom) inputFrom.addEventListener('change', function(){ state.from = this.value; fetchRowsDebounced(); });
  if (inputTo)   inputTo.addEventListener('change',   function(){ state.to   = this.value; fetchRowsDebounced(); });

  if (toolbar){
    toolbar.addEventListener('click', function(e){
      var btn = e.target.closest('.otslr-btn'); if (!btn) return;
      var act = btn.getAttribute('data-action');
      if (act === 'refresh') fetchRows();
      if (act === 'today') {
        var now = new Date(), y = now.getFullYear(), m = ('0'+(now.getMonth()+1)).slice(-2), d = ('0'+now.getDate()).slice(-2);
        state.from = y+'-'+m+'-'+d; if (inputFrom) inputFrom.value = state.from;
        state.to   = '';            if (inputTo)   inputTo.value   = '';
        fetchRows();
      }
    });
  }

  // ---------- Members (MemberPress) ----------
  const subsWrap = document.getElementById('otslr-subscribers');
  const elAddr   = document.getElementById('otslr-sub-address');
  const elPlan   = document.getElementById('otslr-sub-plan');
  const elStart  = document.getElementById('otslr-sub-started');
  const elRenew  = document.getElementById('otslr-sub-renew');

  function renderSelectedMember(ds){
    if (elPlan)  elPlan.textContent  = ds.plan    ? ('Plan: '    + ds.plan)    : 'Plan: —';
    if (elStart) elStart.textContent = ds.started ? ('Started: ' + ds.started) : 'Started: —';
    if (elRenew) elRenew.textContent = ds.renew   ? ('Renew: '   + ds.renew)   : 'Renew: —';

    var latestAddr = '';
    try {
      var rows  = window.__otslrRows || [];
      var email = (ds.email || '').toLowerCase();
      var match = rows.find(function(r){ return (String(r.email||'').toLowerCase() === email); });
      if (match && match.address) {
        latestAddr = match.address.full ||
          [match.address.street, match.address.street2, match.address.city, match.address.state, match.address.zip]
            .filter(Boolean).join(', ');
      }
    } catch(e){}

    if (elAddr) elAddr.textContent = latestAddr ? ('Address: ' + latestAddr) : 'Address: —';
  }

  function renderMembers(members){
    if (!subsWrap) return;
    subsWrap.innerHTML = '';
    if (!Array.isArray(members) || members.length === 0){
      subsWrap.innerHTML = '<div class="otslr-card"><div><h4>No active members</h4></div></div>';
      return;
    }
    members.forEach(function(m){
      var el = document.createElement('div');
      el.className = 'otslr-sub';
      el.textContent = m.name || m.email || ('User #'+(m.user_id||''));
      el.dataset.email   = m.email || '';
      el.dataset.name    = m.name || '';
      el.dataset.plan    = m.product_name || '';
      el.dataset.started = m.started || '';
      el.dataset.renew   = m.renew || '';
      el.addEventListener('click', function(){
        for (const x of subsWrap.children) x.classList.remove('active');
        el.classList.add('active');
        renderSelectedMember(el.dataset);
      });
      subsWrap.appendChild(el);
    });
    var first = subsWrap.querySelector('.otslr-sub');
    if (first) first.click();
  }

  function fetchMembers(){
    return apiPost(endpoints.members, { limit: 500 })
      .then(renderMembers)
      .catch(function(){ renderMembers([]); });
  }

  // Initial load if List is active
  if (panes.list && panes.list.classList.contains('active')) {
    loadEntriesThenMembers();
  }

  // Refresh when tab becomes visible
  document.addEventListener('visibilitychange', function(){
    if (!document.hidden && panes.list && panes.list.classList.contains('active')) {
      loadEntriesThenMembers();
    }
  });
})();
</script>

