/*
 * Template Studio — UI actions.
 *
 * Every request goes to api.php, never to the page URL. Unraid routes
 * "/Tools/..." through webGui/template.php, which writes the whole page layout
 * before evaluating the page body, so a JSON envelope produced there arrives
 * wrapped in an HTML document; reading it as JSON failed on every call and the
 * UI could only report "Network or server error". A .php file is served by
 * php-fpm on its own, with no layout around it.
 *
 * Mutations send the CSRF token twice: as the form field Unraid's prepend
 * requires (and then removes), and as X-TS-CSRF, which the plugin re-verifies.
 * No dependencies; all user-supplied text is inserted via textContent.
 */
(function () {
  'use strict';

  var root = document.getElementById('ts-app');
  if (!root) {
    return;
  }

  var csrf = root.getAttribute('data-csrf') || '';
  var api = root.getAttribute('data-api') || '/plugins/template-studio/api.php';

  // Two kinds of target on purpose: the header flash is visible from the top of
  // the page, the local ones sit next to the field buttons and next to the
  // source buttons. Without the local copies a click looked like it did
  // nothing while the message appeared far above, off screen.
  var flashes = Array.prototype.map.call(root.querySelectorAll('.ts-flash'), function (el) {
    return { el: el, local: el.classList.contains('ts-flash-local') };
  });

  function setFlash(message, kind) {
    flashes.forEach(function (target) {
      var el = target.el;
      el.textContent = message || '';
      el.className = (target.local ? 'ts-flash ts-flash-local' : 'ts-flash')
        + (kind ? ' ts-flash-' + kind : '');
    });
  }

  // All navigation goes through an absolute path. A query-only href such as
  // "?view=list" is treated as an external link by Unraid's global handler
  // (it cannot parse it with `new URL()`), which shows a sweet-alert and then
  // calls window.open.
  function go(query) {
    window.location.href = window.location.pathname + query;
  }

  // In-page confirmation using the native <dialog> the shell renders. The
  // browser's own confirm() blocks the page and ignores the WebGUI theme.
  function confirmDialog(options) {
    return new Promise(function (resolve) {
      var dlg = document.getElementById('ts-dialog');
      if (!dlg || typeof dlg.showModal !== 'function') {
        resolve(true); // never block the action if <dialog> is unavailable
        return;
      }
      dlg.querySelector('[data-dialog-title]').textContent = options.title || 'Confirm';
      var body = dlg.querySelector('[data-dialog-body]');
      body.textContent = '';
      if (options.list && options.list.length) {
        // Names are untrusted text, so build the list with textContent, never
        // innerHTML (SECURITY.md §5).
        var heading = document.createElement('span');
        heading.textContent = options.body || '';
        body.appendChild(heading);
        var list = document.createElement('ul');
        list.className = 'ts-dialog-list';
        options.list.forEach(function (item) {
          var li = document.createElement('li');
          li.textContent = item;
          list.appendChild(li);
        });
        body.appendChild(list);
      } else {
        body.textContent = options.body || '';
      }
      var ok = dlg.querySelector('[data-dialog-ok]');
      ok.textContent = options.confirmText || 'Confirm';
      ok.className = 'ts-btn ' + (options.danger ? 'ts-btn-danger-solid' : 'ts-btn-primary');
      dlg.returnValue = 'cancel';
      dlg.addEventListener('close', function once() {
        dlg.removeEventListener('close', once);
        resolve(dlg.returnValue === 'ok');
      });
      dlg.showModal();
      // Focus Cancel, so a stray Enter never deletes anything.
      var cancel = dlg.querySelector('[data-dialog-cancel]');
      if (cancel) {
        cancel.focus();
      }
    });
  }

  /* ---------- source editor: line numbers and XML highlighting ---------- */

  /*
   * A decoration layer, not a replacement editor.
   *
   * The <textarea> stays the real control: it owns the caret, selection, undo
   * stack, form submission and screen-reader behaviour. Behind it, a <pre>
   * holds the same text painted with spans, and a gutter holds the numbers.
   * The textarea's own text is transparent (caret still visible), so what the
   * user sees is the painted copy — always exactly aligned because both use
   * the same font, padding and wrapping.
   *
   * Escaping: the painted HTML is built by escaping the whole text first and
   * only then adding <span> around matches of an escaped pattern. Nothing from
   * the document is ever inserted unescaped, so a template containing markup
   * cannot inject elements here (SECURITY.md §5).
   */
  function escapeXmlText(text) {
    return text
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  // One pass, alternation ordered so the longest construct wins: comment,
  // CDATA, processing instruction, then a tag. Everything between tags is
  // text and stays uncoloured.
  var XML_TOKEN = /(<!--[\s\S]*?-->|<!\[CDATA\[[\s\S]*?\]\]>|<\?[\s\S]*?\?>|<\/?[A-Za-z_][\w.:-]*(?:\s+[^\s=/>]+\s*=\s*(?:"[^"]*"|'[^']*'))*\s*\/?>)/g;

  function highlightXml(source) {
    var out = '';
    var last = 0;
    var match;
    XML_TOKEN.lastIndex = 0;
    while ((match = XML_TOKEN.exec(source)) !== null) {
      if (match.index > last) {
        out += escapeXmlText(source.slice(last, match.index));
      }
      var token = match[0];
      var cls;
      if (token.slice(0, 4) === '<!--') {
        cls = 'ts-xml-comment';
      } else if (token.slice(0, 9) === '<![CDATA[') {
        cls = 'ts-xml-cdata';
      } else if (token.slice(0, 2) === '<?') {
        cls = 'ts-xml-pi';
      } else if (token.charAt(1) === '/') {
        cls = 'ts-xml-tagclose';
      } else {
        cls = 'ts-xml-tag';
      }
      out += '<span class="' + cls + '">' + escapeXmlText(token) + '</span>';
      last = match.index + token.length;
    }
    out += escapeXmlText(source.slice(last));
    return out;
  }

  function codeEditorInit() {
    var wrap = root.querySelector('[data-code-editor]');
    var input = document.getElementById('ts-xml');
    var highlight = wrap && wrap.querySelector('[data-code-highlight]');
    var gutter = wrap && wrap.querySelector('[data-code-gutter]');
    if (!wrap || !input || !highlight || !gutter) {
      // Degraded mode: the highlight layer is missing, so keep the textarea's
      // own glyphs visible. Without this, the CSS transparent text made the
      // editor look empty / read-only even though it was editable.
      if (input) { input.classList.add('ts-code-input-degraded'); }
      return null;
    }
    wrap.setAttribute('data-code-ready', '1');

    var lineCount = 0;

    function paint() {
      var value = input.value;
      // A trailing newline needs a visible placeholder line, or the painted
      // block is one line shorter than the textarea and everything drifts up.
      highlight.innerHTML = highlightXml(value) + (value.slice(-1) === '\n' ? ' ' : '');
      var lines = value.split('\n').length;
      if (lines !== lineCount) {
        lineCount = lines;
        var numbers = '';
        for (var i = 1; i <= lines; i++) {
          numbers += i + '\n';
        }
        gutter.textContent = numbers;
      }
      syncScroll();
    }

    function syncScroll() {
      highlight.style.transform = 'translate(' + (-input.scrollLeft) + 'px, ' + (-input.scrollTop) + 'px)';
      gutter.style.transform = 'translateY(' + (-input.scrollTop) + 'px)';
    }

    input.addEventListener('input', paint);
    input.addEventListener('scroll', syncScroll);
    paint();

    // Programmatic value changes (Format XML, an imported file) fire no `input`
    // event, so the painted layer kept the old text. Because the textarea's own
    // glyphs are transparent, the editor then looked unchanged — or blank.
    // `setValue` is the single writer for those callers.
    function setValue(next) {
      input.value = next;
      paint();
    }

    return { paint: paint, input: input, setValue: setValue };
  }

  var codeEditor = codeEditorInit();

  // Jump from a validation finding to the line it names. put the caret at the
  // start of that line and scroll it into view, so the user lands on the text
  // that has to change rather than only reading a number.
  function jumpToLine(line) {
    var input = codeEditor ? codeEditor.input : document.getElementById('ts-xml');
    if (!input) {
      return false;
    }
    var offset = 0;
    for (var i = 1; i < line; i++) {
      var next = input.value.indexOf('\n', offset);
      if (next === -1) {
        offset = input.value.length;
        break;
      }
      offset = next + 1;
    }
    input.focus();
    if (typeof input.setSelectionRange === 'function') {
      input.setSelectionRange(offset, offset);
    }
    // 1.5 line-height in px is close enough to centre the line without
    // measuring the rendered text.
    var lineHeight = 18;
    input.scrollTop = Math.max(0, (line - 3) * lineHeight);
    if (codeEditor) {
      codeEditor.paint();
    }
    return true;
  }

  /* ---------- save state ---------- */

  /*
   * clean -> dirty -> saving -> saved | failed | conflict
   *
   * Two documents can be dirty independently (the source textarea and the
   * field form), so the indicator reports the one the user last touched:
   * editing either marks the page dirty, and only a successful save of that
   * editor clears it.
   */
  var saveState = 'clean';
  // Set by a save/apply call so request() can move the indicator to saving and
  // then to saved/failed without every caller repeating that bookkeeping.
  var pendingSaveState = false;

  function setSaveState(state, message) {
    saveState = state;
    var badge = root.querySelector('[data-save-state]');
    if (badge) {
      var labels = {
        clean: 'Saved',
        dirty: 'Unsaved changes',
        saving: 'Saving…',
        saved: 'Saved',
        failed: 'Save failed',
        conflict: 'Changed elsewhere'
      };
      badge.textContent = labels[state] || state;
      badge.className = 'ts-save-state ts-save-state-' + state;
      badge.setAttribute('title', message || labels[state] || '');
    }
    return state;
  }

  function isDirty() {
    return saveState === 'dirty' || saveState === 'failed' || saveState === 'conflict';
  }

  // A navigation with unsaved edits is the one case where losing the draft is
  // silent and expensive, so the browser asks first.
  window.addEventListener('beforeunload', function (event) {
    if (!isDirty()) {
      return;
    }
    event.preventDefault();
    event.returnValue = '';
    return '';
  });

  // Editing the source marks the page dirty; the field form does the same
  // through its own history hook below.
  var sourceInput = document.getElementById('ts-xml');
  if (sourceInput && sourceInput.getAttribute('readonly') === null) {
    sourceInput.addEventListener('input', function () {
      if (saveState !== 'saving') {
        setSaveState('dirty');
      }
    });
  }

  setSaveState('clean');

  root.addEventListener('click', function (event) {
    // A finding inside the preview dialog scrolls within the dialog, not in the
    // editor behind it: the dialog is modal, so jumping behind it would move a
    // document the reader cannot see.
    var previewJump = event.target.closest('[data-preview-line]');
    if (previewJump) {
      event.preventDefault();
      var dialog = previewJump.closest('dialog');
      var pre = dialog && dialog.querySelector('[data-source-preview-xml]');
      jumpPreviewTo(pre, parseInt(previewJump.getAttribute('data-preview-line'), 10));
      return;
    }
    var jump = event.target.closest('[data-line-jump]');
    if (!jump) {
      return;
    }
    event.preventDefault();
    var line = parseInt(jump.getAttribute('data-line-jump'), 10);
    if (line > 0) {
      jumpToLine(line);
    }
  });

  // Duplicate with a rename step: the copy's container name is editable in an
  // in-page dialog before the request. The button carries the source's current
  // display name as the default, so a plain Enter keeps the obvious name.
  function duplicateTemplate(button) {
    var dlg = document.getElementById('ts-rename-dialog');
    if (!dlg || typeof dlg.showModal !== 'function') {
      // Fall back to the old behaviour if <dialog> is unavailable.
      request('duplicate', { id: button.getAttribute('data-id') }, function (data) {
        go('?view=edit&id=' + encodeURIComponent(data.id));
      });
      return;
    }
    var input = dlg.querySelector('#ts-rename-name');
    input.value = button.getAttribute('data-name') || '';
    dlg.returnValue = 'cancel';
    dlg.addEventListener('close', function once() {
      dlg.removeEventListener('close', once);
      if (dlg.returnValue !== 'ok') {
        return;
      }
      var params = { id: button.getAttribute('data-id') };
      var name = input.value.trim();
      if (name !== '') {
        params.name = name;
      }
      request('duplicate', params, function (data) {
        go('?view=edit&id=' + encodeURIComponent(data.id));
      });
    });
    dlg.showModal();
    // Select the existing name so typing replaces it.
    input.focus();
    if (typeof input.select === 'function') {
      input.select();
    }
  }

  /*
   * Conflict: the template was written by someone else since this page loaded.
   *
   * Retrying would overwrite their change, and reloading would silently throw
   * the draft away, so neither happens automatically. The page states the
   * situation and offers one explicit action (reload to get the current file);
   * the beforeunload guard stays armed until the user takes it.
   */
  function handleConflict(message) {
    setSaveState('conflict', message);
    var target = root.querySelector('[data-conflict-note]');
    if (!target) {
      return;
    }
    target.hidden = false;
    target.replaceChildren();
    var heading = document.createElement('p');
    heading.className = 'ts-note ts-note-warn';
    heading.textContent = 'This template changed on flash since it was opened. Nothing was written. '
      + 'Your edits are still in the form; reload to get the current file and re-apply them.';
    target.appendChild(heading);
    var reload = document.createElement('button');
    reload.type = 'button';
    reload.className = 'ts-btn';
    reload.setAttribute('data-conflict-reload', '');
    reload.textContent = 'Reload the current file';
    target.appendChild(reload);
  }

  root.addEventListener('click', function (event) {
    var reload = event.target.closest('[data-conflict-reload]');
    if (!reload) {
      return;
    }
    event.preventDefault();
    // The user is explicitly discarding the draft here, so the guard must not
    // block the reload that discards it.
    setSaveState('clean');
    window.location.reload();
  });

  /**
   * @param {string}   action
   * @param {object}   params
   * @param {function} onSuccess  Called with the response's `data` object.
   * @param {function} [onError]  Optional. Called after the failure has been
   *   reported, for callers that must undo a local state change (re-enabling a
   *   button, clearing a spinner). Every existing caller passes two arguments,
   *   so this stays backward compatible.
   */
  function request(action, params, onSuccess, onError) {
    var body = new URLSearchParams();    body.set('action', action);
    if (csrf) {
      body.set('csrf_token', csrf);
    }
    Object.keys(params || {}).forEach(function (key) {
      body.set(key, params[key]);
    });

    var headers = { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' };
    if (csrf) {
      // Unraid's prepend validates csrf_token on every POST and then unsets it,
      // so the endpoint has nothing left to compare; this header is its copy.
      headers['X-TS-CSRF'] = csrf;
    }

    fetch(api + '?action=' + encodeURIComponent(action), {
      method: 'POST',
      credentials: 'same-origin',
      headers: headers,
      body: body.toString()
    }).then(function (response) {
      // Read the body as text first: an expired session redirects to the login
      // page and a PHP failure returns HTML, which response.json() would only
      // report as a syntax error.
      return response.text().then(function (text) {
        var json = null;
        try {
          json = JSON.parse(text);
        } catch (e) {
          json = null;
        }
        return { response: response, json: json };
      });
    }).then(function (result) {
      if (!result.json) {
        setFlash('The server answered with HTTP ' + result.response.status
          + ' and no JSON. If this page has been open a while, reload it '
          + '(the session may have expired); otherwise check the Unraid log.', 'error');
        return;
      }
      if (result.json.ok !== true) {
        var error = result.json.error || {};
        var suffix = error.code ? ' [' + error.code + ']' : '';
        setFlash((error.message || 'The request failed.') + suffix, 'error');
        if (onError) { onError(error); }
        // A conflict is not a generic failure: the file changed under this
        // editor, so the draft must not be retried blindly. Enter the conflict
        // state (which keeps beforeunload armed) and offer a reload.
        if (error.code === 'REVISION_CONFLICT') {
          handleConflict(error.message || 'This template changed since it was opened.');
          return;
        }
        if (pendingSaveState) {
          setSaveState('failed', error.message || 'Save failed.');
          pendingSaveState = false;
        }
        // A validation failure carries the concrete issues; surface them in
        // the source editor's issue box instead of only a one-line flash.
        if (error.code === 'VALIDATION_FAILED' && error.details) {
          showValidationIssues(error.details);
        }
        return;
      }
      if (pendingSaveState) {
        setSaveState('saved');
        pendingSaveState = false;
      }
      onSuccess(result.json.data || {});
    }).catch(function () {
      setFlash('Network error: the request could not be sent. Check the Unraid log.', 'error');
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

    // Walk the cards in their on-screen order and describe each one as either
    // an existing id or a token for an entry this payload adds. One list, so
    // the server can place a copy where it was dropped instead of appending it:
    // before this, the preview showed the new entry at the end of the file no
    // matter where the user had put it.
    var addIndex = 0;
    Array.prototype.forEach.call(form.querySelectorAll('[data-config-entry], [data-new-entry]'), function (card) {
      if (card.hasAttribute('data-removed-entry')) {
        return;
      }
      if (card.hasAttribute('data-new-entry')) {
        payload.order.push('new:' + addIndex);
        addIndex++;
        return;
      }
      payload.order.push(card.getAttribute('data-config-entry'));
    });

    Array.prototype.forEach.call(form.querySelectorAll('[data-removed-entry]'), function (entry) {
      payload.remove.push(entry.getAttribute('data-config-entry'));
    });

    payload.add = newEntries(form);
    return payload;
  }

  /**
   * Config cards added in the browser, in the order they appear.
   *
   * Each card is sent as `{attributes: {...}}`, which is what the server's
   * editor expects. Sending the attributes at the top level produced
   * "A new Config needs a Name and a Target" for a card that had both: the
   * server read `entry.attributes` and found nothing.
   */
  function newEntries(form) {
    var entries = [];
    Array.prototype.forEach.call(form.querySelectorAll('[data-new-entry]'), function (card) {
      var attributes = {};
      Array.prototype.forEach.call(card.querySelectorAll('[data-new]'), function (input) {
        if (input.value !== '') {
          attributes[input.getAttribute('data-new')] = input.value;
        }
      });
      entries.push({ attributes: attributes });
    });
    return entries;
  }

  // A new card needs the two attributes the server refuses to invent. Checking
  // here means the rest of the form is never sent as part of a change set that
  // would be refused anyway.
  function newEntriesValid(form) {
    var cards = form.querySelectorAll('[data-new-entry]');
    for (var i = 0; i < cards.length; i++) {
      var name = cards[i].querySelector('[data-new="Name"]');
      var target = cards[i].querySelector('[data-new="Target"]');
      if (!name || name.value.trim() === '' || !target || target.value.trim() === '') {
        if (cards[i].open === false) {
          cards[i].open = true;
        }
        if (name) {
          name.focus();
        }
        setFlash('A new entry needs a Name and a Target.', 'error');
        return false;
      }
    }
    return true;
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

  // The editor only varies the presentation of documented properties. Their
  // inputs stay in the form while hidden, so changing Type never erases a
  // value and the existing change-set still sends only deliberate edits.
  function refreshTypeFields(card) {
    if (!card) {
      return;
    }
    var typeInput = card.querySelector('[data-attribute="Type"]') || card.querySelector('[data-new="Type"]');
    var type = typeInput ? typeInput.value : '';
    Array.prototype.forEach.call(card.querySelectorAll('[data-visible-types]'), function (field) {
      var allowed = (field.getAttribute('data-visible-types') || '').split(',');
      // Unknown and legacy types retain the complete documented form.
      field.hidden = !!type && type !== 'Label' && allowed.indexOf(type) === -1;
    });
  }

  function refreshAllTypeFields(form) {
    if (!form) {
      return;
    }
    Array.prototype.forEach.call(form.querySelectorAll('[data-config-entry], [data-new-entry]'), refreshTypeFields);
  }

  // Undo/redo is a bounded local history for the field-editor draft. It stores
  // the form markup and live control values only; it never writes to disk.
  var fieldUndo = [];
  var fieldRedo = [];
  var fieldHistoryTimer = null;
  var fieldHistoryCurrent = null;
  var fieldHistoryLimit = 50;

  function captureFieldsState() {
    var form = document.getElementById('ts-fields');
    if (!form) {
      return null;
    }
    var clone = form.cloneNode(true);
    var liveControls = form.querySelectorAll('input, select, textarea');
    var clonedControls = clone.querySelectorAll('input, select, textarea');
    Array.prototype.forEach.call(clonedControls, function (copy, index) {
      var live = liveControls[index];
      if (!live) {
        return;
      }
      if (copy.tagName === 'SELECT') {
        Array.prototype.forEach.call(copy.options, function (option, optionIndex) {
          if (optionIndex === live.selectedIndex) {
            option.setAttribute('selected', 'selected');
          } else {
            option.removeAttribute('selected');
          }
        });
      } else if (copy.tagName === 'TEXTAREA') {
        copy.textContent = live.value;
      } else {
        copy.setAttribute('value', live.value);
        if (live.type === 'checkbox' || live.type === 'radio') {
          if (live.checked) {
            copy.setAttribute('checked', 'checked');
          } else {
            copy.removeAttribute('checked');
          }
        }
      }
    });
    Array.prototype.forEach.call(clone.querySelectorAll('[data-history-controls] button'), function (button) {
      button.removeAttribute('disabled');
    });
    Array.prototype.forEach.call(clone.querySelectorAll('.ts-flash-local'), function (flash) {
      flash.textContent = '';
      flash.className = 'ts-flash ts-flash-local';
    });
    return clone.innerHTML;
  }

  function updateHistoryButtons() {
    var undo = root.querySelector('[data-action="undo-fields"]');
    var redo = root.querySelector('[data-action="redo-fields"]');
    if (undo) {
      undo.disabled = fieldUndo.length === 0;
    }
    if (redo) {
      redo.disabled = fieldRedo.length === 0;
    }
  }

  function commitFieldsHistory() {
    if (fieldHistoryTimer !== null) {
      window.clearTimeout(fieldHistoryTimer);
      fieldHistoryTimer = null;
    }
    var next = captureFieldsState();
    if (next === null || next === fieldHistoryCurrent) {
      return;
    }
    if (fieldHistoryCurrent !== null) {
      fieldUndo.push(fieldHistoryCurrent);
      if (fieldUndo.length > fieldHistoryLimit) {
        fieldUndo.shift();
      }
      fieldRedo = [];
    }
    fieldHistoryCurrent = next;
    updateHistoryButtons();
  }

  function scheduleFieldsHistory() {
    if (fieldHistoryTimer !== null) {
      window.clearTimeout(fieldHistoryTimer);
    }
    fieldHistoryTimer = window.setTimeout(commitFieldsHistory, 350);
  }

  function restoreFieldsState(state) {
    var form = document.getElementById('ts-fields');
    if (!form || state === null) {
      return;
    }
    form.innerHTML = state;
    refreshAllTypeFields(form);
    Array.prototype.forEach.call(form.querySelectorAll('[data-new-entry]'), syncNewCard);
    fieldHistoryCurrent = captureFieldsState();
    updateConfigCount();
    updateHistoryButtons();
  }

  function undoFields() {
    commitFieldsHistory();
    if (!fieldUndo.length) {
      return;
    }
    fieldRedo.push(fieldHistoryCurrent);
    restoreFieldsState(fieldUndo.pop());
    setFlash('Last field change undone.');
  }

  function redoFields() {
    commitFieldsHistory();
    if (!fieldRedo.length) {
      return;
    }
    fieldUndo.push(fieldHistoryCurrent);
    restoreFieldsState(fieldRedo.pop());
    setFlash('Field change restored.');
  }

  refreshAllTypeFields(document.getElementById('ts-fields'));
  fieldHistoryCurrent = captureFieldsState();
  updateHistoryButtons();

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

  function applyFields() {
    var form = document.getElementById('ts-fields');
    var params = fieldsRequest('apply');
    if (!params || !form) {
      return;
    }
    if (!newEntriesValid(form)) {
      return;
    }
    if (nothingChanged(fieldsPayload(form))) {
      setFlash('Nothing changed.');
      return;
    }
    setSaveState('saving');
    pendingSaveState = true;
    request('apply', params, function () {
      // Reload through the edit view instead of location.reload(): a reload
      // drops the flash, so a successful Apply looked like a no-op.
      go('?view=edit&id=' + encodeURIComponent(params.id) + '&notice=applied');
    });
  }

  // Dry run: no backup, no write. The XML Apply would produce is shown in a
  // dialog, not inline: a long Config list pushed the buttons off screen and
  // made the page jump.
  function previewFields() {
    var form = document.getElementById('ts-fields');
    var params = fieldsRequest('preview');
    if (!form || !params) {
      return;
    }
    if (!newEntriesValid(form)) {
      return;
    }
    var dlg = document.getElementById('ts-preview-dialog');
    if (!dlg || typeof dlg.showModal !== 'function') {
      setFlash('This browser cannot open the preview dialog.', 'error');
      return;
    }
    setFlash('Building a preview…');
    request('preview', params, function (data) {
      var status = dlg.querySelector('[data-preview-status]');
      status.className = 'ts-dialog-body ts-preview-status ' + (data.valid ? 'ts-preview-ok' : 'ts-preview-bad');
      status.textContent = data.valid
        ? 'Valid — Apply fields would write this.'
        : 'Not valid — Apply fields would be refused.';
      if (!data.changed) {
        status.textContent += ' No changes since the file on flash.';
      }

      var issues = dlg.querySelector('[data-preview-issues]');
      issues.textContent = '';
      var list = (data.errors || []).concat(data.warnings || []);
      list.forEach(function (issue) {
        var item = document.createElement('li');
        item.textContent = (issue.code || 'issue') + ': ' + (issue.message || '');
        issues.appendChild(item);
      });
      issues.hidden = list.length === 0;

      // Same numbered rendering as the source preview: this dialog is where a
      // reordered or copied entry is checked, so the lines must be countable.
      paintNumberedLines(
        dlg.querySelector('[data-preview-xml]'),
        dlg.querySelector('[data-preview-gutter]'),
        data.xml || ''
      );
      // Applying an unchanged or invalid document is either pointless or
      // refused, so do not offer it.
      dlg.querySelector('[data-preview-apply]').disabled = !data.valid || !data.changed;

      dlg.returnValue = 'close';
      dlg.addEventListener('close', function once() {
        dlg.removeEventListener('close', once);
        if (dlg.returnValue === 'apply') {
          applyFields();
        }
      });
      dlg.showModal();
      setFlash('Preview ready. Nothing was written.', 'ok');
    });
  }

  /**
   * The change set for the Create page's field panel.
   *
   * The panel is the Edit page's editor, so it is described by the same
   * payload shape: only fields the user actually changed are sent, and a new
   * Config card is addressed by position within `add`. Reusing `fieldsPayload`
   * would not work here because it reads `#ts-fields` and the create panel has
   * its own id — the logic is shared, the element is not.
   */
  function createFieldsPayload(form) {
    var panel = form.querySelector('[data-mode="create"]');
    if (!panel) {
      return null;
    }
    var payload = { container: {}, attributes: [], order: [], remove: [], add: [] };
    var byConfig = {};

    Array.prototype.forEach.call(panel.querySelectorAll('[data-container]'), function (input) {
      var original = input.getAttribute('data-original');
      if (original === null || input.value !== original) {
        payload.container[input.getAttribute('data-container')] = input.value;
      }
    });

    Array.prototype.forEach.call(panel.querySelectorAll('[data-config]'), function (input) {
      var original = input.getAttribute('data-original');
      if (original !== null && input.value === original) {
        return;
      }
      var id = input.getAttribute('data-config');
      if (!byConfig[id]) {
        byConfig[id] = { id: id, attributes: {} };
        payload.attributes.push(byConfig[id]);
      }
      byConfig[id].attributes[input.getAttribute('data-attribute')] = input.value;
    });

    var addIndex = 0;
    Array.prototype.forEach.call(panel.querySelectorAll('[data-config-entry], [data-new-entry]'), function (card) {
      if (card.hasAttribute('data-removed-entry')) {
        return;
      }
      if (card.hasAttribute('data-new-entry')) {
        payload.order.push('new:' + addIndex);
        addIndex++;
        return;
      }
      payload.order.push(card.getAttribute('data-config-entry'));
    });

    Array.prototype.forEach.call(panel.querySelectorAll('[data-removed-entry]'), function (entry) {
      payload.remove.push(entry.getAttribute('data-config-entry'));
    });

    payload.add = newEntries(panel);
    var changed = payload.order.length > 0
      || Object.keys(payload.container).length > 0
      || payload.attributes.length > 0
      || payload.remove.length > 0
      || payload.add.length > 0;
    return changed ? payload : null;
  }

  /** Preview the XML Create would write. Nothing is written. */
  function previewCreate(button) {
    var form = document.getElementById('ts-new');
    var dlg = document.getElementById('ts-preview-dialog');
    if (!form) {
      return;
    }
    if (!dlg || typeof dlg.showModal !== 'function') {
      setFlash('This browser cannot open the preview dialog.', 'error');
      return;
    }
    var panel = form.querySelector('[data-mode="create"]');
    if (panel && !newEntriesValid(panel)) {
      return;
    }

    var params = { xml: form.elements.xml.value };
    var changes = createFieldsPayload(form);
    if (changes) {
      params.fields = JSON.stringify(changes);
    }

    button.disabled = true;
    setFlash('Building a preview…');
    request('create-preview', params, function (data) {
      var status = dlg.querySelector('[data-preview-status]');
      status.className = 'ts-dialog-body ts-preview-status ' + (data.valid ? 'ts-preview-ok' : 'ts-preview-bad');
      status.textContent = data.valid
        ? 'Valid — Create would write this.'
        : 'Not valid — Create would be refused.';

      var issues = dlg.querySelector('[data-preview-issues]');
      issues.textContent = '';
      var list = (data.errors || []).concat(data.warnings || []);
      list.forEach(function (issue) {
        var item = document.createElement('li');
        item.textContent = (issue.code || 'issue') + ': ' + (issue.message || '');
        issues.appendChild(item);
      });
      issues.hidden = list.length === 0;

      paintNumberedLines(
        dlg.querySelector('[data-preview-xml]'),
        dlg.querySelector('[data-preview-gutter]'),
        data.xml || ''
      );
      // There is nothing to "apply" — the document does not exist yet — so the
      // apply button is not offered at all on this path.
      dlg.querySelector('[data-preview-apply]').disabled = true;
      dlg.showModal();
      setFlash('Preview ready. Nothing was written.', 'ok');
      button.disabled = false;
    }, function () { button.disabled = false; });
  }

  function showBackupDiff(button) {
    var dlg = document.getElementById('ts-diff-dialog');
    if (!dlg || typeof dlg.showModal !== 'function') {
      setFlash('This browser cannot open the comparison dialog.', 'error');
      return;
    }
    setFlash('Comparing with backup…');
    request('diff', {
      id: button.getAttribute('data-id') || '',
      backup: button.getAttribute('data-backup') || ''
    }, function (data) {
      dlg.querySelector('[data-diff-title]').textContent = 'Compare with backup';
      var status = dlg.querySelector('[data-diff-status]');
      status.textContent = (data.added || 0) + ' added, ' + (data.removed || 0) + ' removed.'
        + (data.redacted ? ' Config defaults and values are redacted because a masked entry exists.' : '')
        + (data.truncated ? ' The displayed diff is truncated.' : '');
      var diffLines = dlg.querySelector('[data-diff-lines]');
      var gutter = dlg.querySelector('[data-diff-gutter]');
      var prefixes = { added: '+ ', removed: '- ', same: '  ' };
      diffLines.replaceChildren();
      if (gutter) { gutter.textContent = ''; }
      // Both sides (left = backup, right = current) are unfolded into a single
      // stream; we number each displayed row so the user can reference it.
      var rowNo = 0;
      (data.lines || []).forEach(function (line) {
        rowNo++;
        var row = document.createElement('span');
        row.className = 'ts-diff-line ts-diff-line-' + (prefixes[line.type] ? line.type : 'same');
        row.textContent = (prefixes[line.type] || '  ') + line.text;
        diffLines.appendChild(row);
        if (gutter) {
          var g = document.createElement('span');
          g.className = 'ts-diff-gutter-row';
          g.textContent = String(rowNo);
          gutter.appendChild(g);
        }
      });
      dlg.showModal();
      setFlash('Comparison ready.', 'ok');
    });
  }

  function showTemplateDiff(button) {
    var dlg = document.getElementById('ts-diff-dialog');
    var input = document.getElementById('ts-compare-filename');
    if (!dlg || !input || !input.value.trim()) { setFlash('Enter another template filename.', 'warn'); return; }
    request('template-diff', { id: button.getAttribute('data-id') || '', otherFilename: input.value.trim() }, function (data) {
      dlg.querySelector('[data-diff-title]').textContent = 'Compare ' + data.filename + ' with ' + data.otherFilename;
      renderDiff(dlg, data);
      dlg.showModal();
      setFlash('Comparison ready.', 'ok');
    });
  }

  function renderDiff(dlg, data) {
    var status = dlg.querySelector('[data-diff-status]');
    status.textContent = (data.added || 0) + ' added, ' + (data.removed || 0) + ' removed.'
      + (data.redacted ? ' Config defaults and values are redacted because a masked entry exists.' : '')
      + (data.truncated ? ' The displayed diff is truncated.' : '');
    var diffLines = dlg.querySelector('[data-diff-lines]');
    var gutter = dlg.querySelector('[data-diff-gutter]');
    var prefixes = { added: '+ ', removed: '- ', same: '  ' };
    diffLines.replaceChildren();
    if (gutter) { gutter.replaceChildren(); }
    var rowNo = 0;
    (data.lines || []).forEach(function (line) {
      rowNo++;
      var row = document.createElement('span');
      row.className = 'ts-diff-line ts-diff-line-' + (prefixes[line.type] ? line.type : 'same');
      row.textContent = (prefixes[line.type] || '  ') + line.text;
      diffLines.appendChild(row);
      if (gutter) {
        var g = document.createElement('span');
        g.className = 'ts-diff-gutter-row';
        g.textContent = String(rowNo);
        gutter.appendChild(g);
      }
    });
  }

  function runAdvancedValidation(button) {
    request('advanced-validation', { id: button.getAttribute('data-id') || '' }, function (data) {
      var panel = root.querySelector('[data-advanced-validation]');
      if (!panel) return;
      panel.replaceChildren();
      Object.keys(data.layers || {}).forEach(function (key) {
        var layer = data.layers[key];
        var findings = layer.findings || [];
        // A layer that passed ("checked") has nothing to report; only surface
        // layers with findings, or a layer that was disabled (so the user can
        // tell that check did not actually run).
        if (findings.length === 0 && layer.state !== 'disabled') return;
        var heading = document.createElement('h4');
        heading.textContent = layer.name + (layer.state === 'disabled' ? ' — disabled' : '');
        panel.appendChild(heading);
        findings.forEach(function (finding) {
          var item = document.createElement('p'); item.className = 'ts-note ts-note-' + (finding.severity === 'error' ? 'error' : 'warn');
          item.textContent = finding.severity.toUpperCase() + ': ' + finding.message + ' (' + finding.field + ')'; panel.appendChild(item);
        });
      });
      setFlash(data.valid ? 'Advanced validation complete.' : 'Advanced validation found blocking issues.', data.valid ? 'ok' : 'warn');
    });
  }

  function selectedBatchItems() {
    return Array.prototype.map.call(document.querySelectorAll('[data-batch-item]:checked'), function (input) {
      return {
        id: input.getAttribute('data-id') || '',
        revision: input.getAttribute('data-revision') || '',
        name: input.getAttribute('data-name') || input.getAttribute('data-id') || ''
      };
    });
  }

  function syncBatchSelection() {
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-batch-item]'));
    var selected = selectedBatchItems();
    var count = root.querySelector('[data-batch-selected-count]');
    var all = Array.prototype.slice.call(root.querySelectorAll('[data-batch-select-all]'));
    if (count) {
      count.textContent = selected.length + ' selected';
    }
    all.forEach(function (checkbox) {
      checkbox.checked = items.length > 0 && selected.length === items.length;
      checkbox.indeterminate = selected.length > 0 && selected.length < items.length;
    });
  }

  function showBatchResults(data, action) {
    var output = root.querySelector('[data-batch-results]');
    if (!output) {
      return;
    }
    output.replaceChildren();
    (data.results || []).forEach(function (result) {
      var row = document.createElement('div');
      row.className = result.ok ? 'ts-batch-result-ok' : 'ts-batch-result-error';
      var outcome = result.ok
        ? (action === 'batch-delete' ? 'deleted; backup ' + result.backup : 'Category: ' + result.category)
        : ((result.code || 'ERROR') + ': ' + (result.message || 'Operation failed.'));
      row.textContent = (result.filename || result.id) + ' — ' + outcome;
      output.appendChild(row);
      var input = Array.prototype.find.call(root.querySelectorAll('[data-batch-item]'), function (candidate) {
        return candidate.getAttribute('data-id') === result.id;
      });
      if (result.ok && action === 'batch-delete') {
        var tableRow = input && input.closest('tr');
        if (tableRow) {
          tableRow.remove();
        }
      } else if (result.ok && input && result.revision) {
        input.setAttribute('data-revision', result.revision);
      }
    });
    if (action !== 'batch-delete') {
      root.querySelectorAll('[data-batch-item]').forEach(function (input) {
        input.checked = false;
      });
    }
    root.querySelectorAll('[data-batch-select-all]').forEach(function (input) {
      input.checked = false;
      input.indeterminate = false;
    });
    syncBatchSelection();
  }

  function runBatchAction(action, operation) {
    var items = selectedBatchItems();
    if (items.length === 0) {
      setFlash('Select at least one editable template first.', 'error');
      return;
    }
    var values = [];
    if (action === 'batch-category') {
      var field = root.querySelector('[data-batch-categories]');
      values = field && field.value.trim() !== '' ? field.value.trim().split(/\s+/) : [];
      if (values.length === 0 && operation === 'add') {
        setFlash('Enter one or more Category paths to add.', 'error');
        return;
      }
    }

    var isDelete = action === 'batch-delete';
    confirmDialog({
      title: isDelete ? 'Delete selected templates?' : (operation === 'add' ? 'Add Category labels?' : 'Replace Category labels?'),
      body: isDelete
        ? 'Each selected template is backed up before deletion:'
        : (operation === 'replace' && values.length === 0
          ? 'This clears the <Category> element. A backup is created for each selected template:'
          : 'This updates the <Category> element and creates a backup for each selected template:'),
      list: items.map(function (item) { return item.name; }),
      confirmText: isDelete ? 'Delete templates' : 'Update categories',
      danger: isDelete
    }).then(function (confirmed) {
      if (!confirmed) {
        return;
      }
      setFlash(isDelete ? 'Deleting selected templates…' : 'Updating Category labels…');
      var params = { items: JSON.stringify(items.map(function (item) {
        return { id: item.id, revision: item.revision };
      })) };
      if (action === 'batch-category') {
        params.operation = operation;
        params.values = JSON.stringify(values);
      } else {
        params.confirmed = '1';
      }
      request(action, params, function (data) {
        var counts = data.counts || {};
        if (isDelete && !counts.failed) {
          // Reload the list so the header counts and rows stay accurate; a
          // successful delete needs no inline confirmation.
          go('?view=list');
          return;
        }
        showBatchResults(data, action);
        setFlash((isDelete ? 'Deleted ' : 'Updated ') + (counts.succeeded || 0)
          + ' template(s); ' + (counts.failed || 0) + ' failed or skipped.',
        counts.failed ? 'warn' : 'ok');
        var categoryField = root.querySelector('[data-batch-categories]');
        if (!isDelete && categoryField && !counts.failed) {
          categoryField.value = '';
        }
      });
    });
  }

  /* ---------- config entries: add, reorder, remove ---------- */

  function updateConfigCount() {
    var list = document.getElementById('ts-config-list');
    var counter = root.querySelector('[data-config-count]');
    if (!list || !counter) {
      return;
    }
    counter.textContent = '(' + list.children.length + ')';
  }

  // Keep the collapsed row readable while the card is being filled in.
  function syncNewCard(card) {
    var name = card.querySelector('[data-new="Name"]');
    var target = card.querySelector('[data-new="Target"]');
    var label = card.querySelector('.ts-config-name');
    var shown = card.querySelector('[data-new-target]');
    if (label) {
      label.textContent = name && name.value.trim() !== '' ? name.value : '(new entry)';
    }
    if (shown) {
      shown.textContent = target ? target.value : '';
    }
  }

  function addEntry() {
    var list = document.getElementById('ts-config-list');
    var template = document.getElementById('ts-add-template');
    if (!list || !template || !('content' in template) || !template.content.firstElementChild) {
      return;
    }
    var card = template.content.firstElementChild.cloneNode(true);
    var mode = card.querySelector('[data-new="Mode"]');
    // The template's Type starts at Path, whose documented Mode is rw.
    if (mode) {
      mode.value = 'rw';
    }
    list.appendChild(card);
    card.open = true;
    updateConfigCount();
    var name = card.querySelector('[data-new="Name"]');
    if (name) {
      name.focus();
    }
    if (card.scrollIntoView) {
      card.scrollIntoView({ block: 'nearest' });
    }
    setFlash('Entry added after the last one. Fill it in, then press Apply fields.', 'ok');
  }

  function dropNewEntry(button) {
    var card = button.closest('[data-new-entry]');
    if (!card || !card.parentNode) {
      return;
    }
    card.parentNode.removeChild(card);
    updateConfigCount();
    setFlash('New entry discarded. Nothing was written.');
  }

  // Copy an existing Config entry (FR-007 "duplicate").
  //
  // The copy is built the same way a new entry is: an existing card is cloned,
  // its data-config bindings are rewritten to data-new, and it is inserted
  // after its source. The server therefore receives it through `add`, exactly
  // like a card created with "Add an entry" — there is no second code path
  // that could write an entry differently.
  //
  // Name gets a -copy suffix when that name is already taken in the form,
  // because two entries with the same Name make the derived ids ambiguous
  // and trip the duplicate-name validation on Apply.
  function duplicateEntry(button) {
    var entry = button.closest('[data-config-entry]');
    if (!entry || entry.hasAttribute('data-removed-entry')) {
      return;
    }
    var list = document.getElementById('ts-config-list');
    if (!list || !entry.parentNode) {
      return;
    }

    var card = entry.cloneNode(true);
    card.removeAttribute('data-config-entry');
    card.setAttribute('data-new-entry', '1');
    card.classList.add('ts-config-added');
    card.classList.remove('ts-config-removed');
    card.open = true;

    Array.prototype.forEach.call(card.querySelectorAll('[data-config]'), function (input) {
      var attribute = input.getAttribute('data-attribute');
      input.removeAttribute('data-config');
      input.removeAttribute('data-original');
      if (attribute) {
        input.setAttribute('data-new', attribute);
      }
    });

    // A saved entry shows its Name in the summary and has no Name control, but
    // a *new* entry must carry one (the server refuses an add without Name and
    // Target). Add it as the first field so the copy is a valid new entry.
    var body = card.querySelector('.ts-config-body');
    if (body && !card.querySelector('[data-new="Name"]')) {
      var sourceName = entry.querySelector('.ts-config-name');
      var label = document.createElement('label');
      label.className = 'ts-field';
      var caption = document.createElement('span');
      caption.textContent = 'Name';
      var input = document.createElement('input');
      input.className = 'ts-input';
      input.type = 'text';
      input.setAttribute('data-new', 'Name');
      input.setAttribute('maxlength', '120');
      input.value = sourceName ? sourceName.textContent.trim() : '';
      label.appendChild(caption);
      label.appendChild(input);
      body.insertBefore(label, body.firstChild);
    }
    // The tools in the copied summary act on a saved entry; a new card only
    // supports removal, which syncNewCard/renderer wires through data-drop-new.
    Array.prototype.forEach.call(card.querySelectorAll('[data-move], [data-duplicate-entry], [data-remove-entry]'), function (control) {
      control.remove();
    });
    var tools = card.querySelector('.ts-config-tools');
    if (tools) {
      var drop = document.createElement('button');
      drop.type = 'button';
      drop.className = 'ts-btn ts-btn-icon ts-btn-danger';
      drop.setAttribute('data-drop-new', '');
      drop.setAttribute('title', 'Remove this new entry');
      drop.textContent = '\u00d7';
      tools.appendChild(drop);
    }
    var summary = card.querySelector('summary');
    var tools = card.querySelector('.ts-config-tools');
    if (summary && tools) {
      var tag = document.createElement('span');
      tag.className = 'ts-badge ts-badge-user';
      tag.textContent = 'copy';
      summary.insertBefore(tag, tools);
    }

    // A unique Name keeps the derived ids distinct and avoids the duplicate
    // name validation refusing the whole Apply. Every card in the list counts,
    // saved ones (data-config) and not-yet-saved ones (data-new) alike.
    var nameInput = card.querySelector('[data-new="Name"]');
    entry.parentNode.insertBefore(card, entry.nextSibling);
    if (nameInput) {
      var taken = {};
      Array.prototype.forEach.call(list.querySelectorAll('[data-attribute="Name"], [data-new="Name"]'), function (input) {
        taken[input.value.trim().toLowerCase()] = true;
      });
      var base = nameInput.value.trim() || 'entry';
      var candidate = base + '-copy';
      var n = 2;
      while (taken[candidate.toLowerCase()] && n < 100) {
        candidate = base + '-copy-' + n;
        n++;
      }
      nameInput.value = candidate;
    }

    refreshTypeFields(card);
    syncNewCard(card);
    updateConfigCount();
    // The server appends a new entry at the end of the Config list (it cannot
    // place one mid-document), so the message says where it will actually land
    // instead of promising "right below".
    setFlash('Entry copied as a new entry; it is appended when you press Apply fields.', 'ok');
  }

  /* ---------- drag to reorder ---------- */

  /*
   * Drag is an addition, never the only way: the up/down buttons stay and are
   * the documented fallback (UI_SPEC §10 forbids drag-only reordering, and it
   * is unusable with a keyboard or on touch). Both paths mutate the same DOM
   * order, and Apply reads that order, so drag and buttons cannot disagree.
   *
   * Only saved entries are draggable. A not-yet-saved card is appended by the
   * server at the end of the list, so letting it be dragged into the middle
   * would show an order the write cannot honour.
   */
  function initDragReorder() {
    var list = document.getElementById('ts-config-list');
    if (!list) {
      return;
    }

    var dragged = null;

    list.addEventListener('dragstart', function (event) {
      var entry = event.target.closest('[data-config-entry]');
      if (!entry || entry.hasAttribute('data-removed-entry')) {
        event.preventDefault();
        return;
      }
      dragged = entry;
      entry.classList.add('ts-config-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        // Some browsers require data to be set for the drag to start.
        event.dataTransfer.setData('text/plain', entry.getAttribute('data-config-entry') || '');
      }
    });

    list.addEventListener('dragover', function (event) {
      if (!dragged) {
        return;
      }
      event.preventDefault();
      if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move';
      }
      var over = event.target.closest('[data-config-entry], [data-new-entry]');
      if (!over || over === dragged) {
        return;
      }
      // Drop before or after depending on which half of the card the pointer
      // is over, so the dragged card can land on either side of a neighbour.
      var rect = over.getBoundingClientRect();
      var after = (event.clientY - rect.top) > rect.height / 2;
      if (over.hasAttribute('data-new-entry')) {
        // A new card has no document position yet; land before it rather than
        // after, which would look like the entry was placed beyond the list.
        after = false;
      }
      if (after) {
        over.parentNode.insertBefore(dragged, over.nextSibling);
      } else {
        over.parentNode.insertBefore(dragged, over);
      }
    });

    list.addEventListener('dragend', function () {
      if (!dragged) {
        return;
      }
      dragged.classList.remove('ts-config-dragging');
      dragged = null;
      commitFieldsHistory();
      setFlash('Order changed. Press Apply fields to save it.');
    });

    // Safari/older engines fire drop without dragend; clear the state either way.
    list.addEventListener('drop', function (event) {
      if (dragged) {
        event.preventDefault();
      }
    });
  }

  initDragReorder();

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
    setSaveState('saving');
    pendingSaveState = true;
    setFlash('Saving…');
    // Save validates before it writes (parse + validate, then backup + rename),
    // so there is no separate Validate step: a malformed file is refused and
    // the error surfaces in the flash next to the source buttons.
    request('save', params, function () {
      // Save leaves the source editor for the list, matching what a file-backed
      // editor does: the write is done, and the row now carries the revision.
      go('?view=list&notice=saved');
    });
  }

  // Render validation errors/warnings into the source editor's issue box.
  function showValidationIssues(details) {
    var target = document.getElementById('ts-validation');
    if (!target) {
      return;
    }
    target.textContent = '';
    var errors = (details && details.errors) || [];
    var warnings = (details && details.warnings) || [];
    var list = document.createElement('ul');
    errors.forEach(function (issue) {
      var item = document.createElement('li');
      item.textContent = (issue.code || 'error') + ': ' + (issue.message || '');
      item.className = 'ts-status-bad';
      list.appendChild(item);
    });
    warnings.forEach(function (issue) {
      var item = document.createElement('li');
      item.textContent = (issue.code || 'warning') + ': ' + (issue.message || '');
      list.appendChild(item);
    });
    if (list.childNodes.length) {
      target.appendChild(list);
    } else {
      target.textContent = 'No errors reported.';
    }
  }

  /**
   * Paint numbered lines into a preview <pre> plus its gutter.
   *
   * A preview is where "…on line 7" is read, so the numbers have to be there;
   * and a finding has to be clickable, because counting to line 7 by eye is
   * exactly the work the number was meant to save. Lines are addressable
   * elements rather than one text node so a click can scroll to one.
   */
  function paintNumberedLines(pre, gutter, text, highlightLine) {
    if (!pre) {
      return;
    }
    pre.replaceChildren();
    var lines = String(text).split('\n');
    // A trailing newline is not an extra line of content.
    if (lines.length > 1 && lines[lines.length - 1] === '') {
      lines.pop();
    }
    lines.forEach(function (line, index) {
      var row = document.createElement('span');
      row.className = 'ts-preview-line' + (highlightLine === index + 1 ? ' is-target' : '');
      row.setAttribute('data-line', String(index + 1));
      row.textContent = line;
      pre.appendChild(row);
    });
    if (gutter) {
      gutter.textContent = '';
      var numbers = '';
      for (var i = 1; i <= lines.length; i++) {
        numbers += i + '\n';
      }
      gutter.textContent = numbers;
    }
  }

  /** Scroll a numbered preview to a line and flash it. */
  function jumpPreviewTo(pre, line) {
    if (!pre) {
      return;
    }
    var row = pre.querySelector('[data-line="' + line + '"]');
    if (row && row.scrollIntoView) {
      row.scrollIntoView({ block: 'center' });
    }
  }

  // Source XML preview: validate the current textarea and show the indented
  // form the save would write, without writing anything.
  function sourcePreview() {
    var form = document.getElementById('ts-editor');
    var dlg = document.getElementById('ts-source-preview-dialog');
    if (!form || !dlg || typeof dlg.showModal !== 'function') {
      setFlash('This browser cannot open the preview dialog.', 'error');
      return;
    }
    var xml = form.elements.xml.value;
    setFlash('Building a preview…');
    request('validate', { xml: xml }, function (data) {
      var validation = data.validation || {};
      var status = dlg.querySelector('[data-source-preview-status]');
      status.className = 'ts-dialog-body ts-preview-status '
        + (validation.valid ? 'ts-preview-ok' : 'ts-preview-bad');
      status.textContent = validation.valid
        ? 'Valid (' + (validation.profile || '') + ' profile). This is the indented XML a save would write.'
        : 'Not valid — this is how the XML parses, and a save would be refused.';

      var issues = dlg.querySelector('[data-source-preview-issues]');
      issues.textContent = '';
      var list = (validation.errors || []).concat(validation.warnings || []);
      list.forEach(function (issue) {
        var item = document.createElement('li');
        item.textContent = (issue.code || 'issue') + ': ' + (issue.message || '');
        // A finding that names a line becomes a jump target inside the dialog,
        // where the numbers are; it does not reach back to the editor.
        if (typeof issue.line === 'number' && issue.line > 0) {
          var jump = document.createElement('button');
          jump.type = 'button';
          jump.className = 'ts-line-jump';
          jump.textContent = 'line ' + issue.line;
          jump.setAttribute('data-preview-line', String(issue.line));
          item.appendChild(jump);
        }
        issues.appendChild(item);
      });
      issues.hidden = list.length === 0;

      var pre = dlg.querySelector('[data-source-preview-xml]');
      var gutter = dlg.querySelector('[data-source-preview-gutter]');
      paintNumberedLines(pre, gutter, data.xml || xml);

      dlg.showModal();
      setFlash('Preview ready. Nothing was written.', 'ok');
    });
  }

  // Re-indent the current XML textarea in place. Reuses `validate`, whose
  // response carries the indented form the serializer would write; the raw
  // text is only replaced when it parses, so a malformed file is never
  // mangled by a format attempt.
  function formatXml(button) {
    var form = button.getAttribute('data-form')
      ? document.getElementById(button.getAttribute('data-form'))
      : document.getElementById('ts-editor');
    if (!form || !form.elements.xml) {
      setFlash('No XML editor found to format.', 'warn');
      return;
    }
    var xml = form.elements.xml.value;
    if (xml.trim() === '') {
      setFlash('There is no XML to format.', 'warn');
      return;
    }
    setFlash('Formatting…');
    request('validate', { xml: xml }, function (data) {
      if (!data.validation || !data.validation.valid) {
        var first = ((data.validation && data.validation.errors) || [])[0];
        setFlash('Cannot format: ' + (first ? first.message : 'the XML is not valid.'), 'error');
        return;
      }
      var formatted = data.xml || xml;
      // Through the editor when there is one, so the painted layer and the
      // gutter are redrawn. Assigning `.value` alone left the visible (painted)
      // copy stale, which is why Format appeared to do nothing.
      var target = codeEditor && codeEditor.input === form.elements.xml ? codeEditor : null;
      if (target) {
        target.setValue(formatted);
      } else {
        form.elements.xml.value = formatted;
      }
      form.elements.xml.dispatchEvent(new Event('input', { bubbles: true }));
      setFlash(
        formatted === xml
          ? 'Already formatted — nothing to change.'
          : 'XML formatted: ' + formatted.split('\n').length + ' lines.',
        'ok'
      );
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

  // Live summary for a new card, and the Mode default that follows its Type.
  root.addEventListener('input', function (event) {
    if (event.target.closest && event.target.closest('#ts-fields')) {
      if (saveState !== 'saving') {
        setSaveState('dirty');
      }
      scheduleFieldsHistory();
    }
    var card = event.target.closest ? event.target.closest('[data-new-entry]') : null;
    if (card) {
      syncNewCard(card);
    }
  });
  root.addEventListener('change', function (event) {
    if (event.target.matches && event.target.matches('[data-batch-select-all]')) {
      root.querySelectorAll('[data-batch-item]').forEach(function (input) {
        input.checked = event.target.checked;
      });
      syncBatchSelection();
      return;
    }
    if (event.target.matches && event.target.matches('[data-batch-item]')) {
      syncBatchSelection();
    }
  });
  root.addEventListener('change', function (event) {
    var fieldCard = event.target.closest ? event.target.closest('[data-config-entry], [data-new-entry]') : null;
    if (fieldCard) {
      refreshTypeFields(fieldCard);
    }
    var card = event.target.closest ? event.target.closest('[data-new-entry]') : null;
    if (!card) {
      if (event.target.closest && event.target.closest('#ts-fields')) {
        commitFieldsHistory();
      }
      return;
    }
    if (event.target.getAttribute('data-new') === 'Type') {
      var mode = card.querySelector('[data-new="Mode"]');
      if (mode) {
        mode.value = event.target.value === 'Path' ? 'rw'
          : (event.target.value === 'Port' ? 'tcp' : '');
      }
    }
    syncNewCard(card);
    commitFieldsHistory();
  });

  var composePreviewData = null;
  function previewComposeImport() {
    var file = document.getElementById('ts-compose-file').files[0];
    var output = root.querySelector('[data-compose-results]');
    if (!file) { setFlash('Choose a Compose .yml or .yaml file first.', 'warn'); return; }
    if (file.size > 1048576) { setFlash('Compose file exceeds the 1 MiB limit.', 'warn'); return; }
    var reader = new FileReader();
    reader.onload = function () {
      var source = String(reader.result || '');
      var prefix = document.getElementById('ts-compose-prefix').value || file.name;
      request('compose-preview', { source: source, prefix: prefix }, function (data) {
        composePreviewData = { source: source, prefix: prefix, data: data };
        output.replaceChildren();
        (data.errors || []).forEach(function (message) {
          var error = document.createElement('p'); error.className = 'ts-note ts-note-warn'; error.textContent = message; output.appendChild(error);
        });
        (data.warnings || []).forEach(function (warning) {
          var note = document.createElement('p'); note.className = 'ts-note ts-note-warn'; note.textContent = warning.message; output.appendChild(note);
        });
        (data.services || []).forEach(function (service) {
          var card = document.createElement('details'); card.className = 'ts-compose-service';
          var summary = document.createElement('summary');
          var check = document.createElement('input'); check.type = 'checkbox'; check.setAttribute('data-compose-service', service.service); check.checked = !!service.canCreate; check.disabled = !service.canCreate;
          summary.appendChild(check); summary.appendChild(document.createTextNode(' ' + service.service + ' → ' + service.filename)); card.appendChild(summary);
          var body = document.createElement('div');
          var image = document.createElement('p'); image.textContent = 'Image: ' + (service.image || '(missing)'); body.appendChild(image);
          (service.errors || []).concat((service.warnings || []).map(function (item) { return item.message; })).forEach(function (message) { var issue = document.createElement('p'); issue.className = 'ts-muted'; issue.textContent = message; body.appendChild(issue); });
          var xml = document.createElement('pre'); xml.className = 'ts-preview-xml'; xml.textContent = service.xml || ''; body.appendChild(xml); card.appendChild(body); output.appendChild(card);
        });
        if ((data.services || []).some(function (service) { return service.canCreate; })) {
          var create = document.createElement('button'); create.type = 'button'; create.className = 'ts-btn ts-btn-primary'; create.setAttribute('data-action', 'compose-create'); create.textContent = 'Create selected templates'; output.appendChild(create);
        }
      });
    };
    reader.onerror = function () { setFlash('Could not read the selected Compose file.', 'error'); };
    reader.readAsText(file);
  }

  function createComposeTemplates(button) {
    if (!composePreviewData) { return; }
    var selected = Array.prototype.map.call(root.querySelectorAll('[data-compose-service]:checked'), function (input) { return input.getAttribute('data-compose-service'); });
    if (!selected.length) { setFlash('Select at least one service to create.', 'warn'); return; }
    confirmDialog({ title: 'Create Compose templates?', body: selected.length + ' separate XML templates will be written to the user template directory.', confirmText: 'Create templates' }).then(function (confirmed) {
      if (!confirmed) { return; }
      button.disabled = true;
      request('compose-import', { source: composePreviewData.source, prefix: composePreviewData.prefix, services: JSON.stringify(selected) }, function (data) {
        var created = data.created || 0;
        var failed = (data.results || []).filter(function (r) { return !r.ok; }).length;
        if (failed === 0) {
          // All requested services were written; return to the list so the new
          // templates are visible without a manual refresh.
          go('?view=list&notice=saved');
          return;
        }
        var output = root.querySelector('[data-compose-results]');
        var report = document.createElement('div');
        (data.results || []).forEach(function (result) { var item = document.createElement('p'); item.textContent = (result.ok ? 'Created: ' : 'Not created: ') + (result.filename || result.service) + (result.errors ? ' — ' + result.errors.join('; ') : ''); report.appendChild(item); });
        output.appendChild(report); button.disabled = false;
        setFlash('Created ' + created + ' template(s); ' + failed + ' failed.', 'warn');
      });
    });
  }

  root.addEventListener('click', function (event) {
    // Reorder and remove live inside <summary>; without this a click would
    // also toggle the entry open.
    var moveButton = event.target.closest('[data-move]');
    if (moveButton) {
      event.preventDefault();
      moveEntry(moveButton);
      commitFieldsHistory();
      return;
    }
    var removeButton = event.target.closest('[data-remove-entry]');
    if (removeButton) {
      event.preventDefault();
      removeEntry(removeButton);
      commitFieldsHistory();
      return;
    }
    var duplicateButton = event.target.closest('[data-duplicate-entry]');
    if (duplicateButton) {
      event.preventDefault();
      duplicateEntry(duplicateButton);
      commitFieldsHistory();
      return;
    }
    var dropButton = event.target.closest('[data-drop-new]');
    if (dropButton) {
      event.preventDefault();
      dropNewEntry(dropButton);
      commitFieldsHistory();
      return;
    }

    var button = event.target.closest('[data-action]');
    if (!button) {
      return;
    }
    var action = button.getAttribute('data-action');

    if (action === 'compose-preview') { previewComposeImport(); return; }
    if (action === 'compose-create') { createComposeTemplates(button); return; }
    if (action === 'backup-create') {
      request('backup-create', { id: button.getAttribute('data-id') }, function (data) {
        var detail = data.pruned && data.pruned.removedCount ? ' Automatic retention removed ' + data.pruned.removedCount + ' unlocked version(s).' : '';
        setFlash('Manual backup created.' + detail, 'success');
        go('?view=edit&id=' + encodeURIComponent(button.getAttribute('data-id')) + '&notice=backupcreated');
      });
      return;
    }
    if (action === 'backup-lock') {
      var wasLocked = button.getAttribute('data-locked') === '1';
      confirmDialog({
        title: wasLocked ? 'Unlock this backup?' : 'Keep this backup forever?',
        body: wasLocked
          ? 'This version may be removed by a later automatic cleanup if it falls outside the retention policy.'
          : 'This version will be excluded from all automatic backup cleanup until you unlock it.',
        confirmText: wasLocked ? 'Unlock backup' : 'Keep backup'
      }).then(function (confirmed) {
        if (!confirmed) { return; }
        request('backup-lock', {
          id: button.getAttribute('data-id'),
          backup: button.getAttribute('data-backup'),
          locked: wasLocked ? '0' : '1'
        }, function () {
          go('?view=edit&id=' + encodeURIComponent(button.getAttribute('data-id')) + '&notice=' + (wasLocked ? 'backupunlocked' : 'backuplocked'));
        });
      });
      return;
    }
    if (action === 'backup-settings-save') {
      var settingsForm = document.getElementById('ts-backup-settings');
      if (!settingsForm || (typeof settingsForm.reportValidity === 'function' && !settingsForm.reportValidity())) { return; }
      var settingsDialog = document.getElementById('ts-dialog');
      if (!settingsDialog || typeof settingsDialog.showModal !== 'function') {
        setFlash('A confirmation dialog is not available; the retention policy was not changed.', 'warn');
        return;
      }
      var mode = settingsForm.elements.mode.value;
      confirmDialog({
        title: 'Save backup retention policy?',
        body: mode === 'forever'
          ? 'Automatic cleanup will stop. Backup files can continue to use available flash space.'
          : 'Old unlocked versions outside the selected policy may be deleted now, subject to protected recovery snapshots and the flash space cap.',
        confirmText: 'Save policy'
      }).then(function (confirmed) {
        if (!confirmed) { return; }
        request('backup-settings-save', {
          mode: mode,
          count: settingsForm.elements.count.value,
          days: settingsForm.elements.days.value,
          confirmed: '1'
        }, function (data) {
          var removed = data.pruned ? data.pruned.removedCount : 0;
          setFlash('Backup retention policy saved. ' + removed + ' unlocked version(s) removed.', 'success');
        });
      });
      return;
    }
    if (action === 'validation-settings-save') {
      var vf = document.getElementById('ts-validation-settings');
      if (!vf) return;
      request('validation-settings-save', {
        xmlSyntax: vf.elements.xmlSyntax.checked ? '1' : '0',
        schema: vf.elements.schema.checked ? '1' : '0',
        unraidCompatibility: vf.elements.unraidCompatibility.checked ? '1' : '0',
        bestPractices: vf.elements.bestPractices.checked ? '1' : '0',
        bestPracticePolicy: vf.elements.bestPracticePolicy.value,
        validationProfile: vf.elements.validationProfile.value
      }, function (data) {
        var on = vf.querySelectorAll('input[type="checkbox"]:checked').length;
        setFlash('Validation saved: ' + (data.validationProfile || 'compatibility')
          + ' profile, ' + on + ' additional check(s) on.', 'ok');
      });
      return;
    }
    if (action === 'advanced-validation') { runAdvancedValidation(button); return; }
    if (action === 'template-diff') { showTemplateDiff(button); return; }

    if (action === 'settings-save') {
      var sf = document.getElementById('ts-template-settings');
      if (!sf) { return; }
      if (typeof sf.reportValidity === 'function' && !sf.reportValidity()) { return; }
      request('settings-save', {
        defaultAppdataPath: sf.elements.defaultAppdataPath.value.trim()
      }, function () {
        setFlash('Default appdata path saved. New templates use it; existing files are unchanged.', 'ok');
      });
      return;
    }
    if (action === 'backup-location-preview') {
      var lf = document.getElementById('ts-backup-location');
      var out = root.querySelector('[data-backup-location-result]');
      if (!lf || !out) { return; }
      request('backup-location', { location: lf.elements.location.value }, function (data) {
        var p = (data && data.preview) || {};
        out.replaceChildren();
        var line = document.createElement('p');
        line.className = 'ts-note';
        line.textContent = p.from === p.to
          ? 'That is already the current location.'
          : p.files + ' file(s), ' + Math.round((p.bytes || 0) / 1024) + ' KB would move from '
            + p.from + ' to ' + p.to + '.'
            + (p.toWritable ? ' The destination is writable.' : ' The destination is not writable yet; check that the array is started.');
        out.appendChild(line);
      });
      return;
    }
    if (action === 'backup-location-move') {
      var mf = document.getElementById('ts-backup-location');
      if (!mf) { return; }
      var destination = mf.elements.location.value;
      button.disabled = true;
      confirmDialog({
        title: 'Move the backup history?',
        body: 'Every backup version is copied to "' + destination + '" and verified, the setting is saved, and only then are '
          + 'the old copies removed. If the copy fails, nothing is deleted and the current location keeps working.',
        confirmText: 'Move history'
      }).then(function (confirmed) {
        button.disabled = false;
        if (!confirmed) { return; }
        request('backup-location-move', { location: destination, confirmed: '1' }, function (data) {
          setFlash('Moved ' + (data.files || 0) + ' file(s) to ' + data.to + '.'
            + (data.removed && data.removed.files ? ' Removed ' + data.removed.files + ' old copy(ies).' : ''), 'ok');
          go('?view=settings');
        });
      });
      return;
    }

    if (action === 'save') {
      saveEditor();
      return;
    }
    if (action === 'source-preview') {
      sourcePreview();
      return;
    }
    if (action === 'format-xml') {
      formatXml(button);
      return;
    }
    if (action === 'apply') {
      commitFieldsHistory();
      applyFields();
      return;
    }
    if (action === 'preview') {
      previewFields();
      return;
    }
    if (action === 'add-entry') {
      addEntry();
      commitFieldsHistory();
      return;
    }
    if (action === 'undo-fields') {
      undoFields();
      return;
    }
    if (action === 'redo-fields') {
      redoFields();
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
      var fieldPanel = form.querySelector('[data-mode="create"]');
      if (fieldPanel && !newEntriesValid(fieldPanel)) {
        return;
      }
      var params = {
        filename: form.elements.filename.value,
        xml: form.elements.xml.value
      };
      var changes = createFieldsPayload(form);
      if (changes) {
        params.fields = JSON.stringify(changes);
      }
      request('create', params, function (data) {
        go('?view=edit&id=' + encodeURIComponent(data.id));
      });
      return;
    }
    if (action === 'create-preview') {
      previewCreate(button);
      return;
    }
    if (action === 'duplicate') {
      duplicateTemplate(button);
      return;
    }
    if (action === 'delete') {
      var name = button.getAttribute('data-name') || 'this template';
      var target = button.getAttribute('data-id');
      var revision = button.getAttribute('data-revision');
      button.disabled = true;
      confirmDialog({
        title: 'Delete this template?',
        body: name + ' will be removed from the template folder. A backup is written first, so it can be restored afterwards.',
        confirmText: 'Delete',
        danger: true
      }).then(function (confirmed) {
        button.disabled = false;
        if (!confirmed) {
          return;
        }
        request('delete', {
          id: target,
          revision: revision,
          confirmed: '1'
        }, function () {
          go('?view=list');
        });
      });
      return;
    }
    if (action === 'restore') {
      var backup = button.getAttribute('data-backup') || '';
      var recovered = button.getAttribute('data-recovered') === '1';
      var restoreName = button.getAttribute('data-name') || 'this template';
      button.disabled = true;
      confirmDialog({
        title: recovered ? 'Put this template back?' : 'Restore this backup?',
        body: recovered
          ? restoreName + ' will be recreated from ' + backup + '. If a file with that name exists again, nothing is overwritten.'
          : backup + ' will replace the current file. The current version is backed up first.',
        confirmText: recovered ? 'Restore' : 'Restore',
        danger: false
      }).then(function (confirmed) {
        button.disabled = false;
        if (!confirmed) {
          return;
        }
        request('restore', {
          id: button.getAttribute('data-id'),
          backup: backup
        }, function () {
          // Reloading the same document used to drop the message, so a restore
          // looked like nothing happened.
          if (recovered) {
            go('?view=list&notice=restored');
          } else {
            go('?view=edit&id=' + encodeURIComponent(button.getAttribute('data-id')) + '&notice=restored');
          }
        });
      });
      return;
    }
    if (action === 'diff') {
      showBackupDiff(button);
      return;
    }
    if (action === 'batch-delete') {
      runBatchAction('batch-delete', '');
      return;
    }
    if (action === 'batch-category-add') {
      runBatchAction('batch-category', 'add');
      return;
    }
    if (action === 'batch-category-replace') {
      runBatchAction('batch-category', 'replace');
      return;
    }
    if (action === 'deletebackup') {
      var backupName = button.getAttribute('data-backup') || '';
      var templateName = button.getAttribute('data-name') || 'the template';
      button.disabled = true;
      confirmDialog({
        title: 'Delete this backup?',
        body: backupName + ' will be removed from flash. ' + templateName
          + ' itself is not touched, and the other versions stay.'
          + (button.getAttribute('data-locked') === '1' ? ' This backup is locked; confirming here explicitly removes that protection and deletes it.' : ''),
        confirmText: 'Delete backup',
        danger: true
      }).then(function (confirmed) {
        button.disabled = false;
        if (!confirmed) {
          return;
        }
        request('deletebackup', {
          id: button.getAttribute('data-id'),
          backup: backupName,
          confirmed: '1'
        }, function () {
          go('?view=edit&id=' + encodeURIComponent(button.getAttribute('data-id')) + '&notice=backupdeleted');
        });
      });
    }
    if (action === 'purge-plugin-data') {
      var scope = button.getAttribute('data-scope') === 'all' ? 'all' : 'orphans';
      button.disabled = true;
      confirmDialog({
        title: scope === 'all' ? 'Clear all plugin data?' : 'Clear deleted backups, log and settings?',
        body: scope === 'all'
          ? 'Every backup version is removed from flash, including those of templates you can still edit, '
            + 'together with the operation log and local settings. No template can be restored from a backup afterwards.'
          : 'Backups of templates that no longer exist are removed, together with the operation log and local settings. '
            + 'Templates that still exist keep all of their versions. The Deleted templates and Recent activity panels will be empty.',
        confirmText: scope === 'all' ? 'Clear everything' : 'Clear',
        danger: true
      }).then(function (confirmed) {
        button.disabled = false;
        if (!confirmed) {
          return;
        }
        request('purge-plugin-data', {
          scope: scope,
          confirmed: '1'
        }, function () {
          go('?view=settings&notice=purgeddata');
        });
      });
      return;
    }
    if (action === 'purgedeleted') {
      var templateId = button.getAttribute('data-id');
      var forgetName = button.getAttribute('data-name') || 'this template';
      button.disabled = true;
      confirmDialog({
        title: 'Forget this deleted template?',
        body: 'All backups of ' + forgetName + ', including manually kept versions, will be removed from flash. It will no longer be restorable.',
        confirmText: 'Delete backups',
        danger: true
      }).then(function (confirmed) {
        button.disabled = false;
        if (!confirmed) {
          return;
        }
        request('purgedeleted', {
          id: templateId,
          confirmed: '1'
        }, function () {
          go('?view=list&notice=purged');
        });
      });
    }
  });

  /* ------------------------------------------------------------------ *
   * Template import and export (Phase 4)
   *
   * Four flows share this section because they share one model:
   *
   *   batch-export  — POST the list selection, receive a ZIP stream
   *   zip-analyse   — read the chosen ZIP, POST it base64, render an import plan
   *   zip-import    — POST the same archive plus per-entry decisions
   *   git-clone     — POST url/branch/token, receive the same plan shape
   *   git-import    — POST the workspace id plus decisions; the server deletes
   *                   the clone in a finally
   *   git-cancel    — POST the workspace id and delete the clone
   *
   * The archive is re-sent on import rather than staged on the server. A staged
   * copy would need a TTL, a sweeper and a cleanup path for abandoned uploads,
   * all to save one transfer on a LAN. A clone cannot work that way — it is
   * already on disk — which is why the two flows differ in where the bytes come
   * from and agree on everything after that.
   * ------------------------------------------------------------------ */

  var importPlan = null;  // last analyse/clone result
  var importKind = '';    // 'zip' | 'git'
  var importB64 = '';     // the archive the zip decisions refer to
  var importWorkspace = ''; // the clone the git decisions refer to

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) { node.className = className; }
    if (text !== undefined) { node.textContent = text; }
    return node;
  }

  /** Attribute-selector escaping, so a filename with quotes cannot break a lookup. */
  function cssEscape(value) {
    return String(value).replace(/["\\]/g, '\\$&');
  }

  function formatBytes(bytes) {
    var size = Number(bytes) || 0;
    if (size >= 1048576) { return (size / 1048576).toFixed(1).replace(/\.0$/, '') + ' MiB'; }
    if (size >= 1024) { return Math.round(size / 1024) + ' KiB'; }
    return size + ' B';
  }

  /* ---------- batch export from the template list ---------- */

  function exportSelection(button) {
    var items = selectedBatchItems();
    if (items.length === 0) {
      setFlash('Select at least one template to export.', 'error');
      return;
    }
    var payload = items.map(function (item) {
      return { id: item.id, revision: item.revision };
    });

    setFlash('Building the archive…', 'ok');
    button.disabled = true;

    // A native form submit, not fetch: the browser handles the download, the
    // filename and a large body, and the ZIP never has to survive a JSON
    // envelope. The token goes in the alternative field name because Unraid's
    // prepend consumes csrf_token and unsets it before the plugin runs.
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = api + '?action=zip-export';
    form.style.display = 'none';
    [
      ['items', JSON.stringify(payload)],
      ['csrf_token', csrf],
      ['ts_csrf_token', csrf]
    ].forEach(function (pair) {
      var field = document.createElement('input');
      field.type = 'hidden';
      field.name = pair[0];
      field.value = pair[1];
      form.appendChild(field);
    });
    document.body.appendChild(form);
    form.submit();
    window.setTimeout(function () {
      form.remove();
      button.disabled = false;
      setFlash('Archive sent to your browser.', 'ok');
    }, 1500);
  }

  /* ---------- import plan rendering (shared by ZIP and Git) ---------- */

  var CLASS_LABEL = {
    new: 'New',
    identical: 'Already identical',
    conflict: 'Differs from local',
    invalid: 'Invalid XML',
    duplicate: 'Duplicate name',
    unsafe: 'Refused',
    oversized: 'Too large',
    unreadable: 'Unreadable'
  };

  /** Entries that can be written at all. */
  function importable(entry) {
    return entry.class === 'new' || entry.class === 'conflict';
  }

  function planHost() {
    return root.querySelector('[data-import-plan="' + importKind + '"]');
  }

  function renderImportPlan(plan) {
    var host = planHost();
    if (!host) { return; }
    host.replaceChildren();

    var entries = (plan && plan.entries) || [];
    var summary = (plan && plan.summary) || {};
    var counts = [];
    ['new', 'conflict', 'identical', 'invalid', 'duplicate', 'unsafe', 'oversized', 'unreadable'].forEach(function (key) {
      if (summary[key]) { counts.push(summary[key] + ' ' + CLASS_LABEL[key].toLowerCase()); }
    });

    var headline = el('p', 'ts-note',
      entries.length + ' template(s) found' + (counts.length ? ' — ' + counts.join(', ') : '') + '.');
    host.appendChild(headline);

    if (plan && plan.skipped) {
      host.appendChild(el('p', 'ts-muted', 'Ignored in the repository: ' + plan.skipped + '.'));
    }
    if (plan && plan.rejected && plan.rejected.length) {
      var rejected = el('div', 'ts-note ts-note-warn');
      rejected.appendChild(el('div', '', plan.rejected.length + ' file(s) in the archive were not templates:'));
      plan.rejected.forEach(function (item) {
        rejected.appendChild(el('div', 'ts-muted', (item.path || item.name) + ' — ' + item.reason));
      });
      host.appendChild(rejected);
    }

    if (entries.length === 0) {
      host.appendChild(el('p', 'ts-empty', 'Nothing in this source could be imported.'));
      refreshImportButtons();
      return;
    }

    var toolbar = el('div', 'ts-batch-toolbar');
    var selectAll = el('label', 'ts-batch-select-all');
    var selectAllBox = document.createElement('input');
    selectAllBox.type = 'checkbox';
    selectAllBox.setAttribute('data-import-select-all', '');
    selectAll.appendChild(selectAllBox);
    selectAll.appendChild(document.createTextNode(' Select all importable'));
    toolbar.appendChild(selectAll);

    var searchWrap = el('span', 'ts-inline-row ts-import-search');
    var search = document.createElement('input');
    search.type = 'search';
    search.className = 'ts-input ts-search';
    search.setAttribute('data-import-search', '');
    // One label, not two. The previous version set aria-label twice and the
    // second write silently replaced the first, so the description a screen
    // reader read was the shorter one for no stated reason. A placeholder is
    // set as well because this box has no visible <label>: without it the field
    // renders as an empty rectangle next to the checkboxes and a sighted user
    // has to guess what it filters.
    search.setAttribute('aria-label', 'Filter templates by name or file');
    search.setAttribute('placeholder', 'Filter by name or file');
    searchWrap.appendChild(search);
    toolbar.appendChild(searchWrap);
    host.appendChild(toolbar);

    var scroll = el('div', 'ts-table-scroll');
    var table = el('table', 'ts-table ts-import-table');
    var thead = document.createElement('thead');
    var headRow = document.createElement('tr');
    ['', 'Template', 'File', 'Status', 'Local', 'Decision'].forEach(function (label) {
      var th = document.createElement('th');
      th.textContent = label;
      headRow.appendChild(th);
    });
    thead.appendChild(headRow);
    table.appendChild(thead);
    var tbody = el('tbody');
    table.appendChild(tbody);
    scroll.appendChild(table);
    host.appendChild(scroll);

    entries.forEach(function (entry) {
      var tr = el('tr', 'ts-import-row');
      tr.setAttribute('data-import-row', entry.name);
      tr.setAttribute('data-import-name', (entry.templateName || entry.name || '').toLowerCase());
      // The filename is its own attribute. It used to be reused as the row's
      // identity in `data-import-row`, which meant the filter searched the
      // template <Name> and the raw filename only if the row identity happened
      // to be a string — so an entry whose templateName was empty could not be
      // found by the file the user actually picked.
      tr.setAttribute('data-import-file', (entry.name || '').toLowerCase());

      var selectCell = el('td', 'ts-select-col');
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.setAttribute('data-import-item', entry.name);
      box.setAttribute('aria-label', 'Import ' + (entry.templateName || entry.name));
      if (importable(entry)) {
        box.checked = entry.class === 'new';
      } else {
        box.disabled = true;
      }
      selectCell.appendChild(box);
      tr.appendChild(selectCell);

      var nameCell = el('td');
      var nameNode = el('div', 'ts-name ts-ellipsis', entry.templateName || entry.name);
      nameNode.title = entry.templateName || entry.name;
      nameCell.appendChild(nameNode);
      if (entry.origin) {
        nameCell.appendChild(el('div', 'ts-muted', entry.size ? formatBytes(entry.size) : ''));
      }
      tr.appendChild(nameCell);

      tr.appendChild(el('td', 'ts-mono', entry.name));

      var statusCell = el('td');
      statusCell.appendChild(el('span', 'ts-badge ts-import-class ts-import-' + entry.class, CLASS_LABEL[entry.class] || entry.class));
      tr.appendChild(statusCell);

      var localCell = el('td', 'ts-muted');
      if (entry.class === 'conflict') {
        localCell.textContent = 'exists' + (entry.localSize ? ' (' + formatBytes(entry.localSize) + ')' : '');
        if (entry.localName && entry.localName !== entry.templateName) {
          localCell.title = 'Local template is named "' + entry.localName + '"';
        }
      } else if (entry.class === 'identical') {
        localCell.textContent = 'same content';
      } else if (entry.class === 'new') {
        localCell.textContent = 'absent';
      } else {
        localCell.textContent = '—';
      }
      tr.appendChild(localCell);

      var decisionCell = el('td');
      if (importable(entry)) {
        var select = document.createElement('select');
        select.className = 'ts-input ts-import-decision';
        select.setAttribute('data-import-decision', entry.name);
        var options = entry.class === 'conflict'
          ? [['skip', 'Skip'], ['replace', 'Replace']]
          : [['import', 'Import'], ['skip', 'Skip']];
        options.forEach(function (option) {
          var node = document.createElement('option');
          node.value = option[0];
          node.textContent = option[1];
          if (option[0] === entry.action) { node.selected = true; }
          select.appendChild(node);
        });
        decisionCell.appendChild(select);

        // Compare is the answer to "which one differs?", and it is the reason
        // the archive is kept in the browser: the local file is fetched from
        // the same export endpoint the Download button uses.
        if (entry.class === 'conflict') {
          var compare = el('button', 'ts-btn ts-btn-icon', 'Compare');
          compare.type = 'button';
          compare.setAttribute('data-import-compare', entry.name);
          decisionCell.appendChild(compare);
        }
      } else {
        decisionCell.appendChild(el('span', 'ts-muted', entry.reason || ''));
      }
      tr.appendChild(decisionCell);

      if (entry.class === 'conflict' || entry.class === 'invalid') {
        tr.title = entry.reason || '';
      }
      tbody.appendChild(tr);
    });

    host.appendChild(el('div', 'ts-batch-results', ''));
    host.lastChild.setAttribute('data-import-results', '');
    refreshImportButtons();
  }

  /** Show or hide the Import button, and keep Select-all honest. */
  function refreshImportButtons() {
    var button = root.querySelector('[data-action="' + importKind + '-import"]');
    var boxes = Array.prototype.slice.call(root.querySelectorAll('[data-import-item]'));
    var selected = boxes.filter(function (box) { return box.checked && !box.disabled; });
    if (button) {
      button.hidden = selected.length === 0;
      button.textContent = selected.length === 0
        ? 'Import selected'
        : 'Import ' + selected.length + ' selected';
    }
    Array.prototype.forEach.call(root.querySelectorAll('[data-import-select-all]'), function (all) {
      var enabled = boxes.filter(function (box) { return !box.disabled; });
      all.checked = enabled.length > 0 && selected.length === enabled.length;
      all.indeterminate = selected.length > 0 && selected.length < enabled.length;
    });
  }

  /**
   * Decisions for every importable row.
   *
   * A row the user did not tick becomes "skip" rather than being omitted: the
   * server refuses an import whose decisions do not cover the entry, which is
   * what keeps "nothing happens to a file I did not choose" true even if the
   * checkbox state and the select disagree.
   */
  function importDecisions() {
    var out = [];
    Array.prototype.forEach.call(root.querySelectorAll('[data-import-row]'), function (row) {
      var box = row.querySelector('[data-import-item]');
      var select = row.querySelector('[data-import-decision]');
      if (!box || box.disabled) { return; }
      out.push({
        name: row.getAttribute('data-import-row'),
        action: box.checked ? (select ? select.value : 'import') : 'skip'
      });
    });
    return out;
  }

  function renderImportResults(data) {
    var host = root.querySelector('[data-import-results]');
    if (!host) { return; }
    host.replaceChildren();
    var summary = (data && data.summary) || {};
    host.appendChild(el('p', 'ts-note ts-note-ok',
      'Imported ' + (summary.imported || 0) +
      ', replaced ' + (summary.replaced || 0) +
      ', skipped ' + (summary.skipped || 0) + '.'));

    (data.results || []).forEach(function (result) {
      var row = root.querySelector('[data-import-row="' + cssEscape(result.name) + '"]');
      if (row) {
        var cell = row.querySelector('td:last-child');
        if (cell) {
          cell.replaceChildren(el('span', result.ok ? 'ts-batch-result-ok' : 'ts-batch-result-error',
            result.ok ? (result.action + 'ed') : (result.message || result.code || 'failed')));
        }
      }
    });
  }

  function readImportFile(inputId) {
    var input = document.getElementById(inputId);
    var file = input && input.files && input.files[0];
    return file || null;
  }

  function fileToBase64(file, onDone, onError) {
    var reader = new FileReader();
    reader.onload = function () {
      var result = String(reader.result || '');
      var comma = result.indexOf(',');
      onDone(comma >= 0 ? result.slice(comma + 1) : '');
    };
    reader.onerror = function () { onError(); };
    reader.readAsDataURL(file);
  }

  /* ---------- ZIP import ---------- */

  function analyseZip(button) {
    importKind = 'zip';
    var file = readImportFile('ts-zip-file');
    if (!file) {
      setFlash('Choose a ZIP archive first.', 'error');
      return;
    }
    button.disabled = true;
    setFlash('Reading the archive…', 'ok');
    fileToBase64(file, function (b64) {
      importB64 = b64;
      request('zip-preview', { archive: b64 }, function (data) {
        importPlan = data;
        renderImportPlan(data);
        setFlash('Archive analysed. Review the entries below.', 'ok');
        button.disabled = false;
      }, function () { button.disabled = false; });
    }, function () {
      button.disabled = false;
      setFlash('Could not read the selected file.', 'error');
    });
  }

  function importZip(button) {
    if (!importPlan || !importB64) {
      setFlash('Analyse an archive first.', 'error');
      return;
    }
    var decisions = importDecisions();
    var chosen = decisions.filter(function (d) { return d.action !== 'skip'; });
    if (chosen.length === 0) {
      setFlash('Select at least one template to import.', 'error');
      return;
    }
    button.disabled = true;
    setFlash('Importing ' + chosen.length + ' template(s)…', 'ok');
    request('zip-import', { archive: importB64, decisions: JSON.stringify(decisions) }, function (data) {
      renderImportResults(data);
      setFlash('Import finished.', 'ok');
      button.disabled = false;
      refreshImportButtons();
    }, function () { button.disabled = false; });
  }

  /* ---------- Git import ---------- */

  function gitParams() {
    var url = document.getElementById('ts-git-url');
    var branch = document.getElementById('ts-git-branch');
    var path = document.getElementById('ts-git-path');
    var token = document.getElementById('ts-git-token');
    return {
      url: url ? url.value.trim() : '',
      branch: branch ? branch.value.trim() : '',
      path: path ? path.value.trim() : '',
      token: token ? token.value : ''
    };
  }

  function cloneRepository(button) {
    importKind = 'git';
    var params = gitParams();
    if (!params.url) {
      setFlash('Enter the repository URL first.', 'error');
      return;
    }
    button.disabled = true;
    setFlash('Cloning the repository… this can take a moment.', 'ok');
    request('git-clone', params, function (data) {
      importPlan = data;
      importWorkspace = data.workspace || '';
      renderImportPlan(data);
      var cancel = root.querySelector('[data-action="git-cancel"]');
      if (cancel) { cancel.hidden = false; }
      // The token is not needed once the clone exists, and leaving it in the
      // DOM keeps a credential in the page for no reason.
      var tokenField = document.getElementById('ts-git-token');
      if (tokenField) { tokenField.value = ''; }
      setFlash('Clone finished. Review the templates below.', 'ok');
      button.disabled = false;
    }, function () { button.disabled = false; });
  }

  function importGit(button) {
    if (!importWorkspace) {
      setFlash('Clone a repository first.', 'error');
      return;
    }
    var decisions = importDecisions();
    var chosen = decisions.filter(function (d) { return d.action !== 'skip'; });
    if (chosen.length === 0) {
      setFlash('Select at least one template to import.', 'error');
      return;
    }
    var params = gitParams();
    button.disabled = true;
    setFlash('Importing ' + chosen.length + ' template(s)…', 'ok');
    request('git-import', {
      workspace: importWorkspace,
      path: params.path,
      decisions: JSON.stringify(decisions)
    }, function (data) {
      renderImportResults(data);
      importWorkspace = '';
      var cancel = root.querySelector('[data-action="git-cancel"]');
      if (cancel) { cancel.hidden = true; }
      setFlash('Import finished. The cloned repository has been removed.', 'ok');
      button.disabled = false;
      refreshImportButtons();
    }, function () { button.disabled = false; });
  }

  function cancelClone(button) {
    if (!importWorkspace) {
      return;
    }
    button.disabled = true;
    request('git-discard', { workspace: importWorkspace }, function () {
      importWorkspace = '';
      importPlan = null;
      var host = planHost();
      if (host) { host.replaceChildren(); }
      button.hidden = true;
      button.disabled = false;
      var importButton = root.querySelector('[data-action="git-import"]');
      if (importButton) { importButton.hidden = true; }
      setFlash('The cloned repository was removed.', 'ok');
    }, function () { button.disabled = false; });
  }

  /* ---------- conflict compare ---------- */

  /**
   * Compare an incoming template with the local file of the same name.
   *
   * The diff is computed on the server, by the same TemplateDiff the backup
   * comparison uses. Doing it here would mean shipping both documents into the
   * browser and writing a second line-diff — a second implementation whose
   * output would not match the one the editor shows.
   */
  function compareImport(button) {
    var name = button.getAttribute('data-import-compare') || '';
    var dlg = document.getElementById('ts-diff-dialog');
    if (!dlg || typeof dlg.showModal !== 'function') {
      setFlash('This browser cannot open the comparison dialog.', 'error');
      return;
    }

    var params = { name: name };
    if (importKind === 'zip') {
      params.archive = importB64;
    } else {
      params.workspace = importWorkspace;
      var pathField = document.getElementById('ts-git-path');
      params.path = pathField ? pathField.value.trim() : '';
    }

    setFlash('Comparing with the local file…', 'ok');
    request('import-compare', params, function (data) {
      var title = dlg.querySelector('[data-diff-title]');
      if (title) { title.textContent = 'Compare: ' + (data.filename || name); }
      renderDiff(dlg, data);
      dlg.showModal();
      setFlash('Comparison ready. Choose Replace or Skip in the list.', 'ok');
    });
  }

  /* ---------- wiring ---------- */

  root.addEventListener('click', function (event) {
    var button = event.target.closest('[data-action]');
    if (!button) { return; }
    var action = button.getAttribute('data-action');

    if (action === 'batch-export') { exportSelection(button); return; }
    if (action === 'zip-analyse') { analyseZip(button); return; }
    if (action === 'zip-import') { importZip(button); return; }
    if (action === 'git-clone') { cloneRepository(button); return; }
    if (action === 'git-import') { importGit(button); return; }
    if (action === 'git-cancel') { cancelClone(button); return; }

    var compare = event.target.closest('[data-import-compare]');
    if (compare) {
      compareImport(compare);
      return;
    }
  });

  root.addEventListener('change', function (event) {
    var target = event.target;
    if (target.hasAttribute && target.hasAttribute('data-import-select-all')) {
      var checked = target.checked;
      Array.prototype.forEach.call(root.querySelectorAll('[data-import-item]'), function (box) {
        if (!box.disabled) { box.checked = checked; }
      });
      refreshImportButtons();
      return;
    }
    if (target.hasAttribute && target.hasAttribute('data-import-item')) {
      refreshImportButtons();
      return;
    }
    if (target.hasAttribute && target.hasAttribute('data-import-decision')) {
      refreshImportButtons();
    }
  });

  // Filtering hides rows rather than rebuilding the plan: the decisions live in
  // the DOM, and a rebuild would lose them.
  root.addEventListener('input', function (event) {
    var target = event.target;
    if (!target.hasAttribute || !target.hasAttribute('data-import-search')) {
      return;
    }
    var needle = target.value.trim().toLowerCase();
    Array.prototype.forEach.call(root.querySelectorAll('[data-import-row]'), function (row) {
      // Search the template name and the filename, not one or the other: a user
      // filtering an archive types whichever of the two they remember.
      var haystack = (row.getAttribute('data-import-name') || '') + ' '
        + (row.getAttribute('data-import-file') || '') + ' '
        + (row.getAttribute('data-import-row') || '').toLowerCase();
      row.hidden = needle !== '' && haystack.indexOf(needle) === -1;
    });
  });
})();
