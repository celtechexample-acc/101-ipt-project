'use strict';

(function () {
  if (window.CeltechFeedback) return;

  var activeToasts = new Map();
  var confirmationQueue = Promise.resolve();
  var iconMarkup = {
    success: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16.5 9"/></svg>',
    error: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5m0 3h.01"/></svg>',
    warning: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.3 4.7 2.8 18a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 4.7a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4m0 3h.01"/></svg>',
    info: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/></svg>'
  };
  var toastDurations = {success:5000, error:8000, warning:7000, info:5000};

  function currentHost() {
    var dialogs = document.querySelectorAll('dialog[open]');
    var parent = dialogs.length ? dialogs[dialogs.length - 1] : document.body;
    var host = document.querySelector('.feedback-toast-stack');
    if (!host) {
      host = document.createElement('div');
      host.className = 'feedback-toast-stack';
      host.setAttribute('aria-label', 'Notifications');
    }
    if (host.parentElement !== parent) parent.appendChild(host);
    return host;
  }

  function relocateToastHost() {
    if (activeToasts.size) currentHost();
  }

  var dialogObserver = new MutationObserver(relocateToastHost);
  dialogObserver.observe(document.body, {subtree:true, attributes:true, attributeFilter:['open']});

  function iconFor(type) {
    if (type === 'loading') return '<span class="feedback-toast-spinner" aria-hidden="true"></span>';
    return iconMarkup[type] || iconMarkup.info;
  }

  function notify(options) {
    options = options || {};
    var type = ['success', 'error', 'warning', 'info', 'loading'].indexOf(options.type) === -1
      ? 'info'
      : options.type;
    var message = String(options.message == null ? '' : options.message).trim();
    if (!message) return {dismiss:function () {}};

    var key = String(options.dedupeKey || type + ':' + message);
    var existing = activeToasts.get(key);
    if (existing) return {dismiss:existing.dismiss};

    var toast = document.createElement('div');
    toast.className = 'feedback-toast feedback-toast-' + type;
    toast.setAttribute('role', type === 'error' || type === 'warning' ? 'alert' : 'status');
    toast.setAttribute('aria-live', type === 'error' || type === 'warning' ? 'assertive' : 'polite');
    toast.setAttribute('aria-atomic', 'true');

    var icon = document.createElement('span');
    icon.className = 'feedback-toast-icon';
    icon.innerHTML = iconFor(type);
    var text = document.createElement('span');
    text.className = 'feedback-toast-message';
    text.textContent = message;
    var close = document.createElement('button');
    close.className = 'feedback-toast-close';
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss notification');
    close.innerHTML = '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15"/></svg>';
    toast.append(icon, text, close);

    var toastRecord = {element:toast, timer:null, exitTimer:null, dismiss:null};
    toastRecord.dismiss = function () {
      if (!activeToasts.has(key)) return;
      activeToasts.delete(key);
      clearTimeout(toastRecord.timer);
      toast.classList.add('is-leaving');
      toastRecord.exitTimer = setTimeout(function () { toast.remove(); }, 180);
    };
    close.addEventListener('click', toastRecord.dismiss);
    activeToasts.set(key, toastRecord);
    currentHost().appendChild(toast);
    requestAnimationFrame(function () { toast.classList.add('is-visible'); });

    var duration = Number.isFinite(options.duration) ? options.duration : toastDurations[type];
    if (!options.persistent && type !== 'loading' && duration > 0) {
      toastRecord.timer = setTimeout(toastRecord.dismiss, duration);
    }
    return {dismiss:toastRecord.dismiss};
  }

  function openDialog(options, promptMode) {
    options = options || {};
    var dialog = document.createElement('dialog');
    var variant = options.variant === 'danger' || options.variant === 'warning' ? options.variant : 'info';
    dialog.className = 'feedback-dialog feedback-dialog-' + variant;
    dialog.setAttribute('aria-labelledby', 'feedback-dialog-title');
    dialog.setAttribute('aria-describedby', 'feedback-dialog-message');

    var panel = document.createElement('div');
    panel.className = 'feedback-dialog-panel';
    var symbol = document.createElement('div');
    symbol.className = 'feedback-dialog-icon';
    symbol.innerHTML = iconMarkup[variant === 'danger' ? 'error' : variant === 'warning' ? 'warning' : 'info'];
    var title = document.createElement('h2');
    title.className = 'feedback-dialog-title';
    title.id = 'feedback-dialog-title';
    title.textContent = options.title || (promptMode ? 'Enter a value' : 'Please confirm');
    var message = document.createElement('p');
    message.className = 'feedback-dialog-message';
    message.id = 'feedback-dialog-message';
    message.textContent = options.message || '';
    panel.append(symbol, title, message);

    var input = null;
    if (promptMode) {
      var label = document.createElement('label');
      label.className = 'feedback-dialog-label';
      label.textContent = options.label || 'Value';
      input = document.createElement('input');
      input.className = 'feedback-dialog-input';
      input.type = options.inputType === 'password' ? 'password' : 'text';
      input.autocomplete = options.autocomplete || 'off';
      input.value = options.value || '';
      label.appendChild(input);
      panel.appendChild(label);
    }

    var actions = document.createElement('div');
    actions.className = 'feedback-dialog-actions';
    var cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'btn ghost';
    cancel.textContent = options.cancelText || 'Cancel';
    var accept = document.createElement('button');
    accept.type = 'button';
    accept.className = variant === 'danger' ? 'btn feedback-dialog-danger-action'
      : variant === 'warning' ? 'btn feedback-dialog-warning-action' : 'btn green';
    accept.textContent = options.confirmText || (promptMode ? 'Continue' : 'Confirm');
    actions.append(cancel, accept);
    panel.appendChild(actions);
    if (input) {
    input.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' && !event.isComposing) {
        event.preventDefault();
        accept.click();
      }
    });
    }
    dialog.appendChild(panel);
    document.body.appendChild(dialog);

    return new Promise(function (resolve) {
      var settled = false;
      function finish(result) {
        if (settled) return;
        settled = true;
        if (dialog.open) dialog.close();
        dialog.remove();
        resolve(result);
      }
      cancel.addEventListener('click', function () { finish(promptMode ? null : false); });
      accept.addEventListener('click', function () {
        finish(promptMode ? input.value : true);
      });
      dialog.addEventListener('cancel', function () {
        finish(promptMode ? null : false);
      });
      dialog.addEventListener('click', function (event) {
        if (event.target === dialog) finish(promptMode ? null : false);
      });
      dialog.addEventListener('close', relocateToastHost, {once:true});
      dialog.showModal();
      (promptMode ? input : cancel).focus();
    });
  }

  function queueDialog(options, promptMode) {
    var result = confirmationQueue.then(function () { return openDialog(options, promptMode); });
    confirmationQueue = result.then(function () {}, function () {});
    return result;
  }

  window.CeltechFeedback = {
    notify: notify,
    loading: function (message, dedupeKey) {
      return notify({type:'loading', message:message, dedupeKey:dedupeKey, persistent:true});
    },
    confirm: function (options) { return queueDialog(options, false); },
    prompt: function (options) { return queueDialog(options, true); }
  };
})();
