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

  // Phase 2: send a change set, not XML. The server edits the retained DOM so
  // unknown nodes survive; the write still goes through backup + revision.
  //
  // The order list is read from the DOM: moving an entry only rearranges the
  // cards visually, and the final sequence is what Apply sends. Nothing is
  // written until Apply, so a mis-click has no effect on the file.
  function fieldsPayload(form) {
    var payload = { container: {}, attributes: [], order: [], remove: [], add: [] };
    var byConfig = {};

    // Only what the user actually changed is sent. Posting every field would
    // rewrite untouched attributes and even create nodes the file never had
    // (an empty <Description>, for example) on an unrelated edit.
    function changed(input) {
      var original = input.getAttribute('data-original');
      return original === null || input.value !== original;
    }

    Array.prototype.forEach.call(form.querySelectorAll('[data-container]'), function (input) {
      if (changed(input)) {
        payload.container[input.getAttribute('data-container')] = input.value;
      }
    });

    Array.prototype.forEach.call(form.querySelectorAll('[data-config]'), function (input) {
      if (!changed(input)) {
        return;
      }
      var id = input.getAttribute('data-config');
      var attribute = input.getAttribute('data-attribute');
      if (!byConfig[id]) {
        byConfig[id] = { id: id, attributes: {} };
        payload.attributes.push(byConfig[id]);
      }
      byConfig[id].attributes[attribute] = input.value;
    });

    Array.prototype.forEach.call(form.querySelectorAll('[data-config-entry]'), function (entry) {
      payload.order.push(entry.getAttribute('data-config-entry'));
    });

    Array.prototype.forEach.call(form.querySelectorAll('[data-removed-entry]'), function (entry) {
      payload.remove.push(entry.getAttribute('data-config-entry'));
    });

    var add = {};
    Array.prototype.forEach.call(form.querySelectorAll('[data-add]'), function (input) {
      var value = input.value;
      if (value !== '') {
        add[input.getAttribute('data-add')] = value;
      }
    });
    if (add.Name && add.Target) {
      payload.add.push({ attributes: add });
    }
    return payload;
  }

  function fieldsRequest(action) {
    var form = document.getElementById('ts-fields');
    if (!form) {
      return null;
    }
    var revisionInput = document.querySelector('#ts-editor [name="revision"]');
    return {
      id: form.getAttribute('data-id') || '',
      revision: revisionInput ? revisionInput.value : '',
      fields: JSON.stringify(fieldsPayload(form))
    };
  }

  // The order the page was rendered with, so an untouched form is not saved.
  var originalOrder = (function () {
    var form = document.getElementById('ts-fields');
    if (!form) {
      return [];
    }
    return Array.prototype.map.call(form.querySelectorAll('[data-config-entry]'), function (entry) {
      return entry.getAttribute('data-config-entry');
    });
  })();

  function nothingChanged(payload) {
    return payload.order.join(',') === originalOrder.join(',')
      && Object.keys(payload.container).length === 0
      && payload.attributes.length === 0
      && payload.remove.length === 0
      && payload.add.length === 0;
  }

  function applyFields() {
    var form = document.getElementById('ts-fields');
    var params = fieldsRequest('apply');
    if (!params || !form) {
      return;
    }
    if (nothingChanged(fieldsPayload(form))) {
      setFlash('Nothing changed.');
      return;
    }
    request('apply', params, function (data) {
      setFlash('Fields saved. Previous version backed up as ' + (data.backup || '') + '.', 'ok');
      window.location.reload();
    });
  }

  // Dry run: no backup, no write. Shows the XML that Apply would produce.
  function previewFields() {
    var params = fieldsRequest('preview');
    if (!params) {
      return;
    }
    var panel = document.getElementById('ts-preview');
    setFlash('Building a preview…');
    request('preview', params, function (data) {
      if (!panel) {
        return;
      }
      panel.textContent = '';
      var status = document.createElement('p');
      status.className = 'ts-preview-status ' + (data.valid ? 'ts-preview-ok' : 'ts-preview-bad');
      status.textContent = data.valid ? 'Valid' : 'Not valid — Apply would be refused';
      if (!data.changed) {
        status.textContent += ' · no changes';
      }
      panel.appendChild(status);

      var issues = (data.errors || []).concat(data.warnings || []);
      if (issues.length) {
        var list = document.createElement('ul');
        list.className = 'ts-preview-issues';
        issues.forEach(function (issue) {
          var item = document.createElement('li');
          item.textContent = (issue.code || 'issue') + ': ' + (issue.message || '');
          list.appendChild(item);
        });
        panel.appendChild(list);
      }

      var pre = document.createElement('pre');
      pre.className = 'ts-preview-xml';
      pre.textContent = data.xml || '';
      panel.appendChild(pre);
      panel.hidden = false;
      setFlash('Preview ready. Nothing was written.');
    });
  }

  // Reorder and remove only change the form; Apply persists them.
  function moveEntry(button) {
    var entry = button.closest('[data-config-entry]');
    if (!entry || entry.hasAttribute('data-removed-entry')) {
      return;
    }
    var direction = button.getAttribute('data-move');
    if (direction === 'up' && entry.previousElementSibling) {
      entry.parentNode.insertBefore(entry, entry.previousElementSibling);
    } else if (direction === 'down' && entry.nextElementSibling) {
      entry.parentNode.insertBefore(entry.nextElementSibling, entry);
    }
    setFlash('Order changed. Press Apply fields to save it.');
  }

  function removeEntry(button) {
    var entry = button.closest('[data-config-entry]');
    if (!entry || entry.hasAttribute('data-removed-entry')) {
      return;
    }
    entry.setAttribute('data-removed-entry', '1');
    entry.open = false;
    entry.classList.add('ts-config-removed');
    var name = entry.querySelector('.ts-config-name');
    setFlash('"' + (name ? name.textContent : 'entry') + '" will be removed when you Apply.');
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
    // Reorder and remove live inside <summary>; without this a click would
    // also toggle the entry open.
    var moveButton = event.target.closest('[data-move]');
    if (moveButton) {
      event.preventDefault();
      moveEntry(moveButton);
      return;
    }
    var removeButton = event.target.closest('[data-remove-entry]');
    if (removeButton) {
      event.preventDefault();
      removeEntry(removeButton);
      return;
    }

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
    if (action === 'apply') {
      applyFields();
      return;
    }
    if (action === 'preview') {
      previewFields();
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
