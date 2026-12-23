/* GUI Plus confirmations and notices. GPL-3.0. */
(function () {
  'use strict';
  if (window.gpConfirm && window.gpAlert && window.gpProgress) return;
  let sequence = 0;

  function show({title = 'GUI Plus', message, confirmLabel, cancelLabel = 'Cancel'}, mode) {
    let resolve;
    const result = new Promise(done => { resolve = done; });
    const dialog = document.createElement('dialog');
    dialog.className = 'gp-dialog';
    const id = 'gp-dialog-' + ++sequence;
    const heading = document.createElement('h2');
    heading.id = id + '-title';
    heading.textContent = title;
    const body = document.createElement('div');
    body.id = id + '-message';
    body.className = 'gp-dialog-message';
    body.textContent = message;
    dialog.setAttribute('aria-labelledby', heading.id);
    dialog.setAttribute('aria-describedby', body.id);
    if (mode === 'notice') dialog.setAttribute('role', 'alertdialog');

    const actions = document.createElement('div');
    actions.className = 'gp-dialog-actions';
    function close(confirmed = false) {
      dialog.close();
      dialog.remove();
      resolve(confirmed);
    }
    function button(label, action) {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'gp-dialog-' + action;
      b.textContent = label;
      b.onclick = () => close(action === 'confirm');
      actions.append(b);
    }
    if (mode !== 'notice') button(cancelLabel, 'cancel');
    if (mode !== 'progress' || confirmLabel) button(confirmLabel || (mode === 'notice' ? 'OK' : 'Confirm'), 'confirm');
    actions.firstChild.autofocus = true;
    dialog.append(heading, body, actions);
    dialog.onkeydown = event => {
      event.stopPropagation();
      if (event.key === 'Escape' && !event.isComposing) {
        event.preventDefault();
        close(); // Settle a countdown before the next timer task.
      }
    };
    dialog.oncancel = event => { event.preventDefault(); close(); };
    dialog.onclose = () => { if (dialog.isConnected) close(); };
    document.body.append(dialog);
    dialog.showModal();
    return {result, update(text) { body.textContent = text; }, close: () => close()};
  }

  window.gpConfirm = options => show(options, 'confirm').result;
  window.gpAlert = options => show(typeof options === 'string' ? {message: options} : options, 'notice').result;
  window.gpProgress = options => show(options, 'progress');
})();
