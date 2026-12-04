/*
 * Template Studio — UI actions.
 *
 * Everything goes through the page URL with `format=json`, so it works even
 * if the WebGUI does not execute PHP inside the plugin directory directly.
 * All mutations send the CSRF token as a form field, as Unraid requires.
 * No dependencies; all user-supplied text is inserted via textContent.
 */
(function () {
  'use strict';

  var root = document.getElementById('ts-app');
  if (!root) {
    return;
  }

  var csrf = root.getAttribute('data-csrf') || '';
  var flash = document.getElementById('ts-flash');

  function setFlash(message, kind) {
    if (!flash) {
      return;
    }
    flash.textContent = message || '';
    flash.className = 'ts-flash' + (kind ? ' ts-flash-' + kind : '');
  }

  function request(action, params, onSuccess) {
    var body = new URLSearchParams();
    body.set('action', action);
    if (csrf) {
      body.set('csrf_token', csrf);
    }
    Object.keys(params || {}).forEach(function (key) {
      body.set(key, params[key]);
    });

    fetch('?format=json&action=' + encodeURIComponent(action), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (response) {
      return response.json().then(function (json) {
        return { response: response, json: json };
      });
    }).then(function (result) {
      if (!result.json || result.json.ok !== true) {
        var error = (result.json && result.json.error) || {};
        var suffix = error.code ? ' [' + error.code + ']' : '';
        setFlash((error.message || 'The request failed.') + suffix, 'error');
        return;
      }
      onSuccess(result.json.data || {});
    }).catch(function () {
      setFlash('Network or server error. Check the Unraid log.', 'error');
    });
  }

  function editorParams() {
    var form = document.getElementById('ts-editor');
    if (!form) {
      return null;
    }
    return {
      id: form.elements.id.value,
      revision: form.elements.revision.value,
      xml: form.elements.xml.value
    };
  }

  function saveEditor() {
    var params = editorParams();
    if (!params) {
      return;
    }
    setFlash('Saving…');
    request('save', params, function (data) {
      var form = document.getElementById('ts-editor');
      if (form && data.revision) {
        form.elements.revision.value = data.revision;
      }
      var message = 'Saved.';
      if (data.backup) {
        message += ' Previous version backed up as ' + data.backup + '.';
      }
      if (data.warnings && data.warnings.length) {
        message += ' ' + data.warnings.length + ' warning(s).';
      }
      setFlash(message, 'ok');
    });
  }

  function validateEditor() {
    var params = editorParams();
    var target = document.getElementById('ts-validation');
    if (!params || !target) {
      return;
    }
    target.textContent = '';
    request('validate', { xml: params.xml }, function (data) {
      var result = data.validation || {};
      var summary = data.summary || {};
      var heading = document.createElement('p');
      heading.textContent = result.valid
        ? 'Valid (' + result.profile + ' profile). ' + (summary.configCount || 0) + ' Config entries.'
        : 'Invalid (' + result.profile + ' profile).';
      heading.className = result.valid ? 'ts-status-ok' : 'ts-status-bad';
      target.appendChild(heading);

      var list = document.createElement('ul');
      (result.errors || []).concat(result.warnings || []).forEach(function (issue) {
        var item = document.createElement('li');
        item.textContent = (issue.code ? issue.code + ': ' : '') + (issue.message || '');
        list.appendChild(item);
      });
      if (list.childNodes.length) {
        target.appendChild(list);
      }
    });
  }

  // Enter inside the new-template form must not reload the page and lose input.
  var newForm = document.getElementById('ts-new');
  if (newForm) {
    newForm.addEventListener('submit', function (event) {
      event.preventDefault();
      var createButton = document.querySelector('[data-action="create"]');
      if (createButton) {
        createButton.click();
      }
    });
  }

  // Import: read the picked .xml locally and put it in the editor. Nothing is
  // uploaded here; Create validates and writes it server-side.
  var importInput = document.getElementById('ts-import');
  if (importInput) {
    importInput.addEventListener('change', function () {
      var file = importInput.files && importInput.files[0];
      if (!file) {
        return;
      }
      if (file.size > 2097152) {
        setFlash('That file is larger than the 2 MiB limit.', 'error');
        importInput.value = '';
        return;
      }
      var reader = new FileReader();
      reader.onload = function () {
        var form = document.getElementById('ts-new');
        if (!form) {
          return;
        }
        form.elements.xml.value = String(reader.result || '');
        // Derive a server-valid filename: one path segment, must start with an
        // alphanumeric, no trailing dot/space, and never cut the .xml suffix.
        var base = String(file.name || 'imported.xml')
          .replace(/\.xml$/i, '')
          .replace(/[^A-Za-z0-9._ -]/g, '-');
        base = base.replace(/^[^A-Za-z0-9]+/, '').replace(/[. ]+$/, '');
        if (!/^[A-Za-z0-9]/.test(base)) {
          base = 'imported' + (base ? '-' + base : '');
        }
        form.elements.filename.value = base.slice(0, 60).replace(/[. ]+$/, '') + '.xml';
        setFlash('Loaded ' + file.name + '. Review it, then press Create.', 'ok');
      };
      reader.onerror = function () {
        setFlash('That file could not be read.', 'error');
      };
      reader.readAsText(file);
    });
  }

  root.addEventListener('click', function (event) {
    var button = event.target.closest('[data-action]');
    if (!button) {
      return;
    }
    var action = button.getAttribute('data-action');

    if (action === 'save') {
      saveEditor();
      return;
    }
    if (action === 'validate') {
      validateEditor();
      return;
    }
    if (action === 'create') {
      var form = document.getElementById('ts-new');
      if (!form) {
        return;
      }
      // Create is a button, not a submit, so the browser never validates the
      // form on its own. Ask it to, for immediate feedback on the filename.
      if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
        return;
      }
      request('create', {
        filename: form.elements.filename.value,
        xml: form.elements.xml.value
      }, function (data) {
        window.location.href = '?view=edit&id=' + encodeURIComponent(data.id);
      });
      return;
    }
    if (action === 'duplicate') {
      request('duplicate', { id: button.getAttribute('data-id') }, function (data) {
        window.location.href = '?view=edit&id=' + encodeURIComponent(data.id);
      });
      return;
    }
    if (action === 'delete') {
      var name = button.getAttribute('data-name') || 'this template';
      if (!window.confirm('Delete ' + name + '?\n\nA backup is created first, so it can be restored.')) {
        return;
      }
      request('delete', {
        id: button.getAttribute('data-id'),
        revision: button.getAttribute('data-revision'),
        confirmed: '1'
      }, function () {
        window.location.href = '?view=list';
      });
      return;
    }
    if (action === 'restore') {
      var backup = button.getAttribute('data-backup') || '';
      var recovered = button.getAttribute('data-recovered') === '1';
      if (!window.confirm(recovered
        ? 'Put ' + (button.getAttribute('data-name') || 'this template') + ' back from ' + backup + '?'
        : 'Restore ' + backup + '?\n\nThe current file is backed up first.')) {
        return;
      }
      request('restore', {
        id: button.getAttribute('data-id'),
        backup: backup
      }, function (data) {
        setFlash(recovered
          ? 'Restored ' + (data.filename || 'the template') + ' from backup.'
          : 'Restored. Current version backed up as ' + (data.backup || '') + '.', 'ok');
        window.location.reload();
      });
    }
  });
})();
