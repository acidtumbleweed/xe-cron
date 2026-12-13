// xe-cron's page: projects grouped Dev / Live, their jobs, run now, logs. Everything from /api/state.
const $ = (s, el = document) => el.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
let state = null;
const short = (path) => state?.home && path.startsWith(state.home + '/') ? '~' + path.slice(state.home.length) : path;

async function api(path, body) {
  const r = await fetch(path, body === undefined ? {} : { method: 'POST', headers: { 'X-Xe-Cron': '1', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  const data = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(data.error || `Failed (${r.status})`);
  return data;
}

function ago(stamp) {
  if (!stamp) return '';
  const s = Math.max(0, (Date.now() - Date.parse(stamp.replace(' ', 'T') + 'Z')) / 1000);
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.round(s / 60)} min ago`;
  if (s < 86400) return `${Math.round(s / 3600)} h ago`;
  return `${Math.round(s / 86400)} d ago`;
}

function jobState(j) {
  if (j.running) return '<span class="state run">running…</span>';
  const l = j.last;
  if (!l) return '<span class="state muted">never run</span>';
  if (l.exit_code === 0) return `<span class="state ok">${ago(l.ended_at)}</span>`;
  return `<span class="state fail">✗ exit ${esc(l.exit_code)} · ${ago(l.ended_at)}</span>`;
}

function projectHtml(p) {
  const key = esc(p.path);
  let note = '';
  if (p.problems.length) note += `<div class="note bad">${p.problems.map(esc).join('<br>')}</div>`;
  if (!p.approved && p.jobs.length)
    note += `<div class="note warn">${p.changed ? 'Its jobs changed since you approved them.' : 'Nothing here runs until you approve its jobs.'}
      <button type="button" class="small primary" data-approve="${key}" data-hash="${esc(p.hash)}">Review and approve</button></div>`;
  const rows = p.jobs.map((j) => `<tr>
      <td><b>${esc(j.name)}</b>${j.description ? `<div class="small muted">${esc(j.description)}</div>` : ''}</td>
      <td class="small when">${esc(j.schedule)}</td>
      <td class="cmd">${esc(j.run.join(' '))}</td>
      <td class="last">${jobState(j)}</td>
      <td class="btns">
        ${j.running ? `<button type="button" class="small danger" data-stop="${esc(j.last.id)}">Stop</button>` :
          `<button type="button" class="small" data-run="${key}" data-job="${esc(j.id)}" ${p.approved ? '' : 'disabled'}>▶ Run now</button>`}
        <button type="button" class="small" data-log="${key}" data-job="${esc(j.id)}" ${j.last ? '' : 'disabled'}>Log</button>
      </td></tr>`).join('');
  return `<div class="project">
    <div class="project-head">
      <h3>${esc(p.name)}</h3><span class="path" title="${key}">${esc(short(p.path))}</span>
      <span class="acts">
        ${p.approved ? `<label class="switch"><input type="checkbox" data-auto="${key}" ${p.auto ? 'checked' : ''}> Run on schedule</label>
          <button type="button" class="small" data-revoke="${key}" title="Stop everything here until you approve again">Revoke</button>` : ''}
        ${p.group === 'live' ? `<button type="button" class="small danger" data-remove="${key}">Remove</button>` : ''}
      </span>
    </div>${note}
    ${p.jobs.length ? `<table class="jobs">${rows}</table>` : (p.found ? '' : `<div class="note bad">No ${'xe-cron.json'} in this folder.</div>`)}
  </div>`;
}

async function load() {
  try { state = await api('/api/state'); } catch (e) { return; }
  for (const g of ['dev', 'live']) {
    const list = state.projects.filter((p) => p.group === g);
    const sec = $(`[data-group=${g}]`);
    sec.hidden = list.length === 0;
    $('[data-list]', sec).innerHTML = list.map(projectHtml).join('');
  }
  $('[data-empty]').hidden = state.projects.length > 0;
  const clock = $('[data-clock]');
  clock.className = 'clock ' + (state.clock && !state.paused ? 'on' : 'off');
  clock.textContent = (state.autostart === false && !state.paused ? 'Runs while this app is open · ' : '') + (state.paused ? 'Paused' : state.clock ? `Running jobs on schedule${state.ticked_at ? ' · checked ' + ago(state.ticked_at) : ''}` : 'Clock not running');
  const pause = $('[data-pause]');
  pause.setAttribute('aria-pressed', state.paused ? 'true' : 'false');
  pause.textContent = state.paused ? 'Paused · resume' : 'Pause all';
}

function dialog(html, wire) {
  const d = $('[data-dialog]');
  $('[data-dialog-body]').innerHTML = html;
  wire?.(d);
  d.showModal();
  return d;
}

const fail = (e) => alert(e.message);

function approve(path, hash) {
  const p = state.projects.find((x) => x.path === path);
  dialog(`<h2>Run ${esc(p.name)}'s jobs?</h2>
    <p class="muted small">These run in <code>${esc(p.path)}</code> as you, on their schedule while your computer is on, and when you click Run now.
      If the list changes, xe-cron asks again.</p>
    <pre>${p.jobs.map((j) => `${esc(j.schedule.padEnd(16))} ${esc(j.run.join(' '))}`).join('\n')}</pre>
    ${state.autostart === false ? '<label class="switch"><input type="checkbox" data-boot checked> Start xe-cron when I sign in, so these run whenever the computer is on</label>' : ''}
    <div class="row"><button value="no">Cancel</button><button type="button" class="primary" data-yes>Approve</button></div>`,
  (d) => $('[data-yes]', d).onclick = async () => {
    try {
      await api('/api/approve', { path, hash });
      if ($('[data-boot]', d)?.checked) await api('/api/settings', { autostart: true });
      d.close(); load();
    } catch (e) { fail(e); }
  });
}

async function showLog(path, job, runId) {
  const runs = (await api(`/api/runs?path=${encodeURIComponent(path)}&job=${encodeURIComponent(job)}`)).runs;
  runId ??= runs[0]?.id;
  const run = runId ? (await api(`/api/runs/${runId}`)).run : null;
  const d = $('[data-dialog]');
  const name = state.projects.find((x) => x.path === path)?.jobs.find((j) => j.id === job)?.name ?? job;
  const html = `<h2>${esc(name)} · log</h2>
    <div class="runs">${runs.map((r) => `<button type="button" class="small ${r.id === runId ? 'sel' : ''}" data-pick="${r.id}"
      title="${esc(r.trigger)} · ${esc(r.started_at)} UTC">${r.ended_at === null ? '…' : r.exit_code === 0 ? '✓' : '✗'} ${ago(r.started_at)}</button>`).join('')}</div>
    ${run ? `<div class="small muted">${esc(run.trigger === 'manual' ? 'Run by you' : 'On schedule')} · started ${esc(run.started_at)} UTC
      ${run.ended_at ? `· exit ${esc(run.exit_code)}` : '· running'}</div><pre data-out>${esc(run.output || '(no output)')}</pre>` : ''}
    <div class="row"><button value="close">Close</button></div>`;
  $('[data-dialog-body]').innerHTML = html;
  d.querySelectorAll('[data-pick]').forEach((b) => b.onclick = () => showLog(path, job, +b.dataset.pick));
  if (!d.open) d.showModal();
  const pre = $('[data-out]', d);
  if (pre) pre.scrollTop = pre.scrollHeight;
  if (run && run.ended_at === null) setTimeout(() => d.open && showLog(path, job, runId), 2000);
}

document.addEventListener('click', (e) => {
  const b = e.target.closest('button');
  if (!b) return;
  const d = b.dataset;
  if (d.approve) approve(d.approve, d.hash);
  else if (d.run) api('/api/run', { path: d.run, job: d.job }).then(() => { load(); showLog(d.run, d.job); }, fail);
  else if (d.stop) api(`/api/runs/${d.stop}/stop`, {}).then(load, fail);
  else if (d.log) showLog(d.log, d.job);
  else if (d.revoke) api('/api/revoke', { path: d.revoke }).then(load, fail);
  else if (d.remove && confirm('Stop looking after this folder?')) api('/api/folders/remove', { path: d.remove }).then(load, fail);
  else if ('pause' in d) api('/api/settings', { paused: !state.paused }).then(load, fail);
  else if ('add' in d) addFolder();
  else if ('settings' in d) settings();
});

document.addEventListener('change', (e) => {
  const t = e.target;
  if (t.dataset.auto) api('/api/auto', { path: t.dataset.auto, on: t.checked }).then(load, fail);
});

async function pickFolder() {
  if (!window.phpxe?.dialog) return null;
  try { const r = await window.phpxe.dialog.open({ directory: true, title: 'A folder with an xe-cron.json' }); return Array.isArray(r) ? r[0] : r; }
  catch { return null; }
}

function addFolder() {
  dialog(`<h2>Add a folder</h2>
    <p class="muted small">A live copy of a site or app, or any folder with an <code>xe-cron.json</code> listing its jobs.</p>
    <input type="text" data-path placeholder="/var/www/my-site">
    <div class="row">${window.phpxe ? '<button type="button" data-browse>Choose…</button>' : ''}<button value="no">Cancel</button><button type="button" class="primary" data-yes>Add</button></div>`,
  (d) => {
    $('[data-browse]', d)?.addEventListener('click', async () => { const p = await pickFolder(); if (p) $('[data-path]', d).value = p; });
    $('[data-yes]', d).onclick = () => api('/api/folders', { path: $('[data-path]', d).value }).then(() => { d.close(); load(); }, fail);
  });
}

function settings() {
  dialog(`<h2>Settings</h2>
    <label class="small">PHP for jobs that run "php" <span class="muted">(empty = the first on your PATH: ${esc(state.php)})</span></label>
    <input type="text" data-php value="${esc(state.php_setting)}" placeholder="/usr/bin/php">
    ${state.autostart === null ? '' : `<label class="switch"><input type="checkbox" data-boot ${state.autostart ? 'checked' : ''}> Start xe-cron when I sign in (it keeps to the tray)</label>`}
    <p class="small muted">${state.xedev ? 'Dev projects come from xe-developer.' : 'xe-developer isn\'t installed, so there are no Dev projects: add folders instead.'}</p>
    <div class="row"><button value="no">Cancel</button><button type="button" class="primary" data-yes>Save</button></div>`,
  (d) => $('[data-yes]', d).onclick = () => api('/api/settings', { php: $('[data-php]', d).value, ...($('[data-boot]', d) ? { autostart: $('[data-boot]', d).checked } : {}) }).then(() => { d.close(); load(); }, fail));
}

load();
setInterval(() => { if (!$('[data-dialog]').open) load(); }, 5000);
