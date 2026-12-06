(function () {
  'use strict';
  var body = document.body;
  if (body.getAttribute('data-extract')) { extract(); return; }
  if (!body.getAttribute('data-run')) { return; }
  var csrf = body.getAttribute('data-csrf') || '';
  var status = document.getElementById('status');
  var bar = document.getElementById('bar');
  var log = document.getElementById('log');
  var finish = document.getElementById('finish');
  var phases = { verify: 5, files: 50, database: 80, migrate: 92, config: 97, done: 100 };
  var failures = 0;
  var text = function (name, fallback) { return body.getAttribute('data-t-' + name) || fallback; };

  function show(text) { status.textContent = text; }

  function tick() {
    fetch('?a=tick', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
      .then(function (response) { return response.json(); })
      .then(function (data) {
        failures = 0;
        bar.value = phases[data.phase] || bar.value;
        if (data.status === 'continue') {
          show(text('phase', 'Phase') + ': ' + data.phase + ' – ' + data.files + ' ' + text('files', 'files restored') + ' (' + data.bytes + ')');
          window.setTimeout(tick, 200);
        } else if (data.status === 'completed') {
          bar.value = 100;
          show(text('done', 'The restore completed successfully.') + ' ' + data.files + ' (' + data.bytes + ')');
          finish.hidden = false;
        } else {
          show(text('failed', 'The restore FAILED. It can be resumed: reload this page to continue.') + ' [' + data.phase + ']');
          log.textContent = (data.messages || []).join('\n');
        }
      })
      .catch(function () {
        failures += 1;
        if (failures > 5) { show(text('lost', 'Connection lost. Reload this page to resume the restore.')); return; }
        window.setTimeout(tick, 1500 * failures);
      });
  }
  tick();

  // Single-file mode: extract the recovery package step by step, then continue with the settings.
  function extract() {
    var token = body.getAttribute('data-csrf') || '';
    var info = document.getElementById('status');
    var progress = document.getElementById('bar');
    var errors = 0;
    var label = function (name, fallback) { return body.getAttribute('data-t-' + name) || fallback; };
    function step() {
      fetch('?a=extract_tick', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': token } })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          errors = 0;
          if (data.status === 'failed') { info.textContent = data.message || 'Error'; info.className = 'error'; return; }
          progress.value = data.total ? Math.round(100 * data.done / data.total) : 100;
          info.textContent = data.done + ' / ' + data.total + ' ' + label('entries', 'entries');
          if (data.status === 'completed') { window.location.href = data.next; return; }
          window.setTimeout(step, 100);
        })
        .catch(function () {
          errors += 1;
          if (errors > 5) { info.textContent = label('lost', 'Connection lost. Reload this page to continue extracting.'); return; }
          window.setTimeout(step, 1500 * errors);
        });
    }
    step();
  }
}());
