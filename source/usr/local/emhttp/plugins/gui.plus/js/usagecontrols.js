/* GUI Plus share calculations. One editor model per page, separate from preference autosaves. */
(() => {
  'use strict';
  const views = [...document.querySelectorAll('[data-usage-controls]')];
  if (!views.length || window.gpUsageControls) return;
  const api = '/plugins/gui.plus/include/';
  const field = (view, key) => view.querySelector('[data-policy="' + key + '"]');
  const node = (view, key) => view.querySelector('[data-usage-' + key + ']');
  const two = n => String(n).padStart(2, '0');
  const padTime = p => two(p.hour) + ':' + two(p.minute);
  const date = seconds => Number.isFinite(seconds) && seconds > 0
    ? new Date(seconds * 1000).toLocaleString(undefined, {year:'numeric',month:'short',day:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'}) : 'None recorded';
  let model, original, busy = false, conflict = false, checking = false, timer, pending = false, requestId = 0, refreshing = false;
  const dirty = () => !!model && JSON.stringify(values(views[0])) !== original;
  window.gpUsageControls = {dirty};
  function values(view) {
    const result = {};
    for (const input of view.querySelectorAll('[data-policy]')) {
      const key = input.dataset.policy;
      result[key] = input.type === 'checkbox' ? input.checked : input.value;
    }
    return result;
  }
  function policy(view) {
    const draft = values(view), scheduled = draft.frequency !== 'off';
    const [hour, minute] = (scheduled ? draft.time : padTime(model.policy)).split(':').map(Number);
    return {
      auto:draft.auto, interval:draft.auto ? Number(draft.interval) : model.policy.interval,
      quiet:draft.auto ? Number(draft.quiet) : model.policy.quiet,
      frequency:draft.frequency, weekday:Number(draft.weekday), day:Number(draft.day),
      hour, minute, wake:scheduled && draft.wake
    };
  }
  function render() {
    for (const view of views) {
      const p = values(view);
      const show = {auto:p.auto, weekly:p.frequency === 'weekly', monthly:p.frequency === 'monthly',
        shortMonth:p.frequency === 'monthly' && Number(p.day) > 28, scheduled:p.frequency !== 'off'};
      for (const row of view.querySelectorAll('[data-usage-when]')) {
        row.hidden = !show[row.dataset.usageWhen];
        row.querySelectorAll('[data-policy]').forEach(input => { input.disabled = row.hidden; });
      }
      view.querySelectorAll('fieldset').forEach(f => { f.disabled = busy || !model; });
      node(view,'apply').disabled = busy || (!dirty() && !model?.warning) || conflict;
      node(view,'revert').disabled = busy || !dirty();
      node(view,'reload').hidden = busy || (!conflict && !!model);
      node(view,'reload').textContent = dirty() ? 'Discard edits and reload' : 'Reload settings';
      if (!model) { node(view,'next').textContent = busy ? 'Checking…' : 'Unavailable'; continue; }
      node(view,'next').textContent = !model.enabled ? 'Paused' : model.next || (model.policy.frequency === 'off' ? 'Disabled' : 'Unavailable');
      node(view,'paused').hidden = model.enabled;
      node(view,'manual').hidden = node(view,'hint').hidden = !model.enabled;
    }
    if (pending !== dirty()) { pending = dirty(); document.dispatchEvent(new Event('gp-usage-dirty')); }
  }
  function restore() {
    const p = model.policy;
    for (const view of views) {
      for (const input of view.querySelectorAll('[data-policy]')) {
        const key = input.dataset.policy;
        if (input.type === 'checkbox') input.checked = p[key];
        else input.value = key === 'time' ? padTime(p) : p[key];
      }
    }
    original = JSON.stringify(values(views[0]));
  }
  function message(text, error = false) {
    for (const view of views) {
      const label = node(view,'message');
      label.textContent = text;
      label.classList.toggle('gp-usage-error', error);
    }
  }
  async function request(file, body) {
    const abort = new AbortController(), timeout = setTimeout(() => abort.abort(), 20000);
    try {
      const options = {credentials:'same-origin', cache:'no-store', signal:abort.signal};
      if (body) Object.assign(options, {method:'POST',body});
      const response = await fetch(api + file, options);
      const data = await response.json();
      if (!response.ok || data?.error) throw Object.assign(Error(data?.error || 'Check your connection and try again.'), {status:response.status});
      return data;
    } finally { clearTimeout(timeout); }
  }
  async function sync(view, background = false) {
    if (busy || (background && (refreshing || dirty() || conflict))) return;
    let body;
    if (view) {
      if ((!dirty() && !model?.warning) || conflict) return;
      for (const input of view.querySelectorAll('[data-policy]')) if (!input.reportValidity()) return;
      body = new URLSearchParams({csrf_token:window.csrf_token || '',revision:model.revision,policy:JSON.stringify(policy(view))});
    }
    const id = ++requestId;
    refreshing = background;
    busy = !background;
    if (busy) { message(body ? 'Saving…' : 'Loading settings…'); render(); }
    try {
      const data = await request('usagepolicyapi.php', body);
      if (!data?.policy || !data.revision || typeof data.enabled !== 'boolean') throw Error('Invalid settings response');
      if (id !== requestId || (background && dirty())) return;
      model = data; conflict = false; restore();
      message(data.warning || (body ? 'Settings saved' : ''), !!data.warning);
    } catch (e) {
      if (id !== requestId || (background && dirty())) return;
      conflict = e.status === 409 || (!!model && e.status !== 400);
      message(e.status ? e.message : 'Couldn’t verify these settings. Reload them to check what’s saved.', true);
    } finally {
      if (id === requestId) { busy = false; refreshing = false; render(); }
    }
    if (body) refreshStatus();
  }
  async function refreshStatus() {
    if (checking || !visible()) return;
    checking = true;
    clearTimeout(timer);
    let job;
    try { job = await request('usageapi.php?action=status'); } catch (_) { /* Leave the editor available. */ }
    const a = job?.accounting;
    for (const view of views) {
      node(view,'full').textContent = a ? date(a.lastFull) : 'Unavailable';
      node(view,'attempt').textContent = a ? date(a.lastAttempt) : 'Unavailable';
      node(view,'storage').textContent = a?.storage || 'Unavailable';
      node(view,'memory').hidden = !a?.storage?.startsWith('Memory only');
      const status = node(view,'status');
      status.textContent = [job?.running && (job.message || 'Calculating share sizes…'), a?.reason,
        a?.waiting > 0 && a.waiting + (a.waiting === 1 ? ' share waiting' : ' shares waiting'), !a && 'Couldn’t read calculation status.'].filter(Boolean).join(' · ');
      status.hidden = !status.textContent;
    }
    checking = false;
    if (visible()) timer = setTimeout(job?.running ? refreshStatus : activate, job?.running ? 5000 : 60000);
  }
  for (const view of views) {
    function edit(event) {
      const input = event.target, key = input.dataset.policy;
      if (!key || !model) return;
      const property = input.type === 'checkbox' ? 'checked' : 'value';
      for (const other of views) if (other !== view) field(other,key)[property] = input[property];
      if (key === 'frequency' && input.value === 'off') views.forEach(p => { field(p,'wake').checked = false; });
      if (!conflict) message(dirty() ? 'Apply to save these settings.' : '');
      render();
    }
    view.addEventListener('input', edit); view.addEventListener('change', edit);
    node(view,'apply').onclick = () => sync(view);
    node(view,'reload').onclick = () => sync();
    node(view,'revert').onclick = () => { restore(); if (!conflict) message(''); render(); };
  }
  function visible() { return !document.hidden && views.some(view => view.getClientRects().length); }
  function activate() {
    if (!visible()) { clearTimeout(timer); return; }
    sync(null, !!model); refreshStatus();
  }
  // Detect native tab visibility as well as the two GUI Plus settings panes.
  // The editor changes height while typing. Only react when its visibility changes.
  const activeView = () => views.find(view => view.getClientRects().length);
  let shown = activeView();
  function visibilityChanged() {
    const current = activeView();
    if (current !== shown) { shown = current; activate(); }
  }
  const panels = new MutationObserver(visibilityChanged);
  const resize = new ResizeObserver(visibilityChanged);
  for (const view of views) {
    resize.observe(view);
    for (let el = view.parentElement; el && el !== document.body; el = el.parentElement)
      panels.observe(el,{attributes:true,attributeFilter:['hidden','style','class']});
  }
  document.addEventListener('visibilitychange', activate);
  window.addEventListener('focus', activate);
  window.addEventListener('pageshow', e => { if (e.persisted) activate(); });
  window.addEventListener('beforeunload', e => { if (dirty()) { e.preventDefault(); e.returnValue = ''; } });
  activate();
})();
