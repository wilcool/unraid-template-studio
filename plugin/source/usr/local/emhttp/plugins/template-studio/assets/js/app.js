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
    // The textarea is looked up inside the frame, not by id: the Create page
    // uses `ts-new-xml` and the editor page `ts-xml`, and hard-coding either one
    // left the other silently unhighlighted (and, because the textarea's own
    // glyphs are transparent, looking empty).
    var input = (wrap && wrap.querySelector('.ts-code-input')) || document.getElementById('ts-xml');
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
      // A trailing newline needs a visible empty line, or the painted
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

    /*
     * Both layers live in the same scroll box as the textarea, so the painted
     * copy must be lifted by exactly the textarea's scroll offset — and the
     * textarea itself must not scroll on its own, or the frame would show two
     * scrollbars and the copy would slide out from under the right edge (that
     * was the clipped-text bug: the copy was translated horizontally inside a
     * box that could not scroll).
     */
    function syncScroll() {
      highlight.style.transform = 'translate(' + (-input.scrollLeft) + 'px, ' + (-input.scrollTop) + 'px)';
      gutter.style.transform = 'translateY(' + (-input.scrollTop) + 'px)';
    }

    input.addEventListener('input', paint);
    input.addEventListener('scroll', syncScroll);
    paint();

    // Programmatic value changes (Format, an imported file, a field edit) fire
    // no `input` event, so the painted layer kept the old text. Because the
    // textarea's own glyphs are transparent, the editor then looked unchanged —
    // or blank. `setValue` is the single writer for those callers.
    function setValue(next) {
      if (input.value === next) {
        return;
      }
      input.value = next;
      paint();
      // Mark the document dirty exactly as typing would: this is a real edit
      // from the reader's point of view, and it has to be saved.
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    return { paint: paint, input: input, setValue: setValue, wrap: wrap };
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

  // Editing the source marks the page dirty. A field-panel edit reaches this
  // same listener: `setEditorValue` dispatches an `input` event, so the panel
  // has no separate dirty state to keep in step — there is one document, and
  // it is either saved or not.
  var sourceInput = document.getElementById('ts-xml') || document.getElementById('ts-new-xml');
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
      var block = dialog && dialog.querySelector('.ts-xmlbox');
      jumpPreviewTo(block, parseInt(previewJump.getAttribute('data-preview-line'), 10));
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

  /*
   * ---------- field panel: one document, one writer ----------
   *
   * The panel and the Source XML are the same document seen twice. A change to
   * either is turned into XML and written into the textarea; the response also
   * carries the panel re-rendered from those bytes, so the two can never
   * disagree.
   *
   * Why the server does the translation rather than the browser:
   *
   *   - Only the server knows which nodes may be created (AGENTS.md rule 5),
   *     and it already owns that rule for every other write.
   *   - The XML it produces is the XML a save would write, indentation
   *     included, so the editor never shows a document that Save would rewrite.
   *   - Unknown nodes, comments and namespaces survive because the edit is
   *     applied to the parsed draft by the same TemplateEditor a save uses.
   *
   * The panel is addressed by position (`data-config-entry="#0"`), never by the
   * parser's derived hash: that hash includes Name, Target and order, so
   * renaming one entry changed the id of every entry after it.
   */

  var panel = document.getElementById('ts-panel');
  var panelRoot = panel || root;          // the create page has no #ts-panel
  var panelForm = null;
  var panelFormId = '';

  function findPanelForm() {
    if (panelForm && panelForm.isConnected) {
      return panelForm;
    }
    panelForm = panelRoot.querySelector('.ts-fields-form');
    panelFormId = panelForm ? panelForm.id : '';
    return panelForm;
  }

  /** The change set for one field control, or null when nothing changed. */
  function changeFor(form, node) {
    if (!node || !node.getAttribute) {
      return null;
    }
    var container = node.getAttribute('data-container');
    if (container) {
      var originalC = node.getAttribute('data-original');
      if (originalC !== null && node.value === originalC) {
        return null;
      }
      return { container: container, value: node.value };
    }
    var id = node.getAttribute('data-config');
    if (!id) {
      return null;
    }
    var original = node.getAttribute('data-original');
    if (original !== null && node.value === original) {
      return null;
    }
    return { id: id, attribute: node.getAttribute('data-attribute'), value: node.value };
  }

  function changeToPayload(change) {
    if (change.container) {
      var container = {};
      container[change.container] = change.value;
      return { container: container };
    }
    var attributes = {};
    attributes[change.attribute] = change.value;
    return { attributes: [{ id: change.id, attributes: attributes }] };
  }

  /**
   * Card order and removals, as one change set.
   *
   * Both are structural: they change which elements exist and in what order, so
   * they cannot be expressed by a single control's value and are sent as their
   * own request right after the click.
   */
  function structurePayload(form) {
    var order = [];
    Array.prototype.forEach.call(form.querySelectorAll('[data-config-entry]'), function (card) {
      if (!card.hasAttribute('data-removed-entry')) {
        order.push(card.getAttribute('data-config-entry'));
      }
    });
    var remove = [];
    Array.prototype.forEach.call(form.querySelectorAll('[data-config-entry][data-removed-entry]'), function (card) {
      remove.push(card.getAttribute('data-config-entry'));
    });
    return { order: order, remove: remove };
  }

  function hasStructureChange(payload) {
    return payload.remove.length > 0 || payload.order.join(',') !== panelOrder.join(',');
  }

  // The order the server rendered, so an untouched panel is not re-sent.
  var panelOrder = [];
  function rememberPanelOrder() {
    var form = findPanelForm();
    panelOrder = form ? Array.prototype.map.call(form.querySelectorAll('[data-config-entry]'), function (card) {
      return card.getAttribute('data-config-entry');
    }) : [];
  }

  /* ---- the sync request: cosmetic-free, always last-write-wins ---- */

  var syncTimer = null;
  var syncInFlight = false;
  var syncQueued = null;
  var syncSeq = 0;

  /**
   * Send a change set and write the answer into the editor.
   *
   * `fields` is one change. Requests are serialised rather than paralleled:
   * two in flight would both start from the XML of the moment they were built,
   * and the later answer would overwrite the earlier one's result.
   */
  function syncFields(fields, options) {
    options = options || {};
    var form = findPanelForm();
    var xmlInput = editorInput();
    if (!form || !xmlInput) {
      return;
    }
    if (syncQueued && syncQueued.fields) {
      // Fold a pending single-control change into the one being replaced.
      fields = mergeFields(syncQueued.fields, fields);
    }
    if (syncInFlight) {
      syncQueued = { fields: fields, options: options };
      return;
    }
    syncInFlight = true;
    var seq = ++syncSeq;
    var params = { xml: xmlInput.value, fields: JSON.stringify(fields) };
    var idValue = (panel && panel.getAttribute('data-id')) || form.getAttribute('data-id') || '';
    if (idValue) {
      params.id = idValue;
    }
    if (panel && panel.getAttribute('data-panel-mode') === 'create') {
      params.mode = 'create';
    }

    request('fields-sync', params, function (data) {
      syncInFlight = false;
      // A newer request superseded this one: its answer is stale, and applying
      // it would undo what the user typed while it was in flight.
      if (seq !== syncSeq) {
        flushSyncQueue();
        return;
      }
      if (typeof data.xml === 'string') {
        setEditorValue(data.xml);
      }
      if (typeof data.panel === 'string' && panel) {
        panel.innerHTML = data.panel;
        panelForm = null;
        findPanelForm();
        rememberPanelOrder();
        refreshAllTypeFields(findPanelForm());
      }
      if (options.message) {
        setFlash(options.message, 'ok');
      }
      syncCommitted = true;
      flushSyncQueue();
    }, function (error) {
      syncInFlight = false;
      // The server refused the change: put the panel back to what the document
      // actually says, so the control cannot keep showing a value that was not
      // written.
      if (error && error.message) {
        setFlash(error.message, 'error');
      }
      syncCommitted = false;
      flushSyncQueue();
    });
  }

  function mergeFields(a, b) {
    var out = { container: {}, attributes: [], order: [], remove: [], add: [] };
    [a, b].forEach(function (part) {
      Object.keys(part.container || {}).forEach(function (key) {
        out.container[key] = part.container[key];
      });
      (part.attributes || []).forEach(function (entry) {
        var existing = null;
        out.attributes.forEach(function (candidate) {
          if (candidate.id === entry.id) {
            existing = candidate;
          }
        });
        if (!existing) {
          out.attributes.push(entry);
          return;
        }
        Object.keys(entry.attributes).forEach(function (key) {
          existing.attributes[key] = entry.attributes[key];
        });
      });
      ['order', 'remove'].forEach(function (key) {
        if (part[key] && part[key].length) {
          out[key] = part[key];
        }
      });
    });
    if (!out.order.length) { delete out.order; }
    if (!out.remove.length) { delete out.remove; }
    delete out.add;
    return out;
  }

  function flushSyncQueue() {
    if (!syncQueued) {
      return;
    }
    var next = syncQueued;
    syncQueued = null;
    syncFields(next.fields, next.options);
  }

  // Coalesce typing: one request per idle moment instead of one per keystroke.
  function syncFieldsSoon(fields) {
    if (syncTimer !== null) {
      window.clearTimeout(syncTimer);
    }
    syncTimer = window.setTimeout(function () {
      syncTimer = null;
      syncFields(fields);
    }, 220);
  }

  function editorInput() {
    return (codeEditor && codeEditor.input) || document.getElementById('ts-xml') || document.getElementById('ts-new-xml');
  }

  function setEditorValue(next) {
    if (codeEditor) {
      codeEditor.setValue(next);
      return;
    }
    var input = editorInput();
    if (input && input.value !== next) {
      input.value = next;
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }

  // Set once a sync has written the editor, so the "dirty" marker that the
  // programmatic write raises is treated as this panel's own edit.
  var syncCommitted = false;

  /* ---- structural edits: order and removal ---- */

  function commitStructure() {
    var form = findPanelForm();
    if (!form) {
      return;
    }
    var payload = structurePayload(form);
    if (!hasStructureChange(payload)) {
      return;
    }
    var outgoing = {};
    if (payload.order.length) { outgoing.order = payload.order; }
    if (payload.remove.length) { outgoing.remove = payload.remove; }
    syncFields(outgoing, { message: 'Order updated in the XML.' });
  }

  // The editor only varies the presentation of documented properties. Their
  // inputs stay in the form while hidden, so changing Type never erases a
  // value and the change-set still sends only deliberate edits.
  function refreshTypeFields(card) {
    if (!card) {
      return;
    }
    var typeInput = card.querySelector('[data-attribute="Type"]');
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
    Array.prototype.forEach.call(form.querySelectorAll('[data-config-entry]'), refreshTypeFields);
  }

  /* ---- undo / redo: a local history of the draft ---- */

  // Every step stores the XML it produced. Undo writes an earlier document back
  // into the editor and asks the server to re-render the panel from it, so the
  // history is a history of the document and not of the form's DOM.
  var fieldUndo = [];
  var fieldRedo = [];
  var fieldHistoryCurrent = null;
  var fieldHistoryLimit = 50;
  var historyRestoring = false;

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
    var input = editorInput();
    if (!input || historyRestoring) {
      return;
    }
    if (fieldHistoryCurrent === null) {
      fieldHistoryCurrent = input.value;
      return;
    }
    if (input.value === fieldHistoryCurrent) {
      return;
    }
    fieldUndo.push(fieldHistoryCurrent);
    if (fieldUndo.length > fieldHistoryLimit) {
      fieldUndo.shift();
    }
    fieldRedo = [];
    fieldHistoryCurrent = input.value;
    updateHistoryButtons();
  }

  function restoreDocument(previous) {
    historyRestoring = true;
    setEditorValue(previous);
    fieldHistoryCurrent = previous;
    updateHistoryButtons();
    // Re-render the panel from the restored bytes: the cards belong to the
    // document, so they have to be rebuilt, not patched.
    syncFields({ container: {}, attributes: [], order: [], remove: [] }, { message: 'Change undone.' });
    historyRestoring = false;
  }

  function undoFields() {
    commitFieldsHistory();
    if (!fieldUndo.length) {
      return;
    }
    fieldRedo.push(fieldHistoryCurrent);
    restoreDocument(fieldUndo.pop());
  }

  function redoFields() {
    commitFieldsHistory();
    if (!fieldRedo.length) {
      return;
    }
    fieldUndo.push(fieldHistoryCurrent);
    restoreDocument(fieldRedo.pop());
  }

  findPanelForm();
  rememberPanelOrder();
  refreshAllTypeFields(findPanelForm());
  fieldHistoryCurrent = editorInput() ? editorInput().value : null;
  updateHistoryButtons();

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

    // The panel is already reflected in the textarea, so the preview is just
    // "parse and validate this document" — the same request the editor uses,
    // with no change set to merge.
    button.disabled = true;
    setFlash('Building a preview…');
    request('create-preview', { xml: form.elements.xml.value }, function (data) {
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

      paintXmlBlock(dlg.querySelector('[data-xmlbox][data-xmlbox-preview], .ts-xmlbox'), data.xml || '');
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
      renderDiff(dlg, data);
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

  /**
   * Render a diff into the dialog's shared XML block.
   *
   * Left side (backup) and right side (current) are unfolded into one stream,
   * numbered so a row can be pointed at, and painted with the same row/gutter
   * structure every other XML block uses — a diff whose rows had their own
   * paddings and its own gutter was the third visual language for the same
   * thing, and the one where a long line ran past the dialog's edge.
   */
  function renderDiff(dlg, data) {
    var status = dlg.querySelector('[data-diff-status]');
    status.textContent = (data.added || 0) + ' added, ' + (data.removed || 0) + ' removed.'
      + (data.redacted ? ' Config defaults and values are redacted because a masked entry exists.' : '')
      + (data.truncated ? ' The displayed diff is truncated.' : '');

    var block = dlg.querySelector('.ts-xmlbox');
    var code = block && block.querySelector('[data-xmlbox-code]');
    var gutter = block && block.querySelector('[data-xmlbox-gutter]');
    if (!code || !gutter) {
      return;
    }
    var prefixes = { added: '+ ', removed: '- ', same: '  ' };
    code.replaceChildren();
    var numbers = '';
    (data.lines || []).forEach(function (line, index) {
      var n = index + 1;
      numbers += n + '\n';
      var type = prefixes[line.type] ? line.type : 'same';
      var row = document.createElement('span');
      row.className = 'ts-xmlbox-line ts-diff-line ts-diff-line-' + type;
      row.setAttribute('data-line', String(n));
      row.textContent = (prefixes[line.type] || '  ') + line.text;
      code.appendChild(row);
    });
    gutter.textContent = numbers;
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

  /* ---------- config entries: copy, reorder, remove ---------- */

  function updateConfigCount() {
    var list = document.getElementById('ts-config-list');
    var counter = root.querySelector('[data-config-count]');
    if (!list || !counter) {
      return;
    }
    counter.textContent = '(' + list.children.length + ')';
  }

  /**
   * Copy an existing Config entry (FR-007).
   *
   * The copy is a change set, not a DOM clone: the card is read, sent as `add`,
   * and the panel comes back re-rendered from the document the server wrote.
   * A cloned card would be a second description of an entry, and the two would
   * disagree the moment either was edited.
   *
   * Name gets a -copy suffix when that name is already taken, because two
   * entries with the same Name make Unraid's Add Container form ambiguous and
   * trip the duplicate-name validation on save.
   */
  function duplicateEntry(button) {
    var entry = button.closest('[data-config-entry]');
    if (!entry || entry.hasAttribute('data-removed-entry')) {
      return;
    }
    var attributes = {};
    Array.prototype.forEach.call(entry.querySelectorAll('[data-attribute]'), function (input) {
      if (input.value !== '') {
        attributes[input.getAttribute('data-attribute')] = input.value;
      }
    });
    if (!attributes.Name || !attributes.Target) {
      setFlash('This entry has no Name or Target to copy.', 'warn');
      return;
    }

    var taken = {};
    Array.prototype.forEach.call(root.querySelectorAll('[data-attribute="Name"]'), function (input) {
      taken[input.value.trim().toLowerCase()] = true;
    });
    var base = String(attributes.Name).trim();
    var candidate = base + '-copy';
    var n = 2;
    while (taken[candidate.toLowerCase()] && n < 100) {
      candidate = base + '-copy-' + n;
      n++;
    }
    attributes.Name = candidate;

    // After its source, not at the end: the copy is read as a variation of the
    // entry above it. `order` places it; the server appends when no order is
    // given, which is why this sends the full sequence.
    var order = [];
    Array.prototype.forEach.call(findPanelForm().querySelectorAll('[data-config-entry]'), function (card) {
      if (card.hasAttribute('data-removed-entry')) {
        return;
      }
      order.push(card.getAttribute('data-config-entry'));
      if (card === entry) {
        order.push('new:0');
      }
    });

    syncFields({ add: [{ attributes: attributes }], order: order }, { message: 'Entry copied.' });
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
      var over = event.target.closest('[data-config-entry]');
      if (!over || over === dragged || over.hasAttribute('data-removed-entry')) {
        return;
      }
      // Drop before or after depending on which half of the card the pointer
      // is over, so the dragged card can land on either side of a neighbour.
      var rect = over.getBoundingClientRect();
      var after = (event.clientY - rect.top) > rect.height / 2;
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
      commitStructure();
    });

    // Safari/older engines fire drop without dragend; clear the state either way.
    list.addEventListener('drop', function (event) {
      if (dragged) {
        event.preventDefault();
      }
    });
  }

  initDragReorder();

  /**
   * Move one card up or down and write the new order into the XML.
   *
   * The move is applied to the DOM first so the reader sees the result
   * immediately; the request then re-renders the panel from the document, which
   * is what makes the order in the textarea and the order on screen the same
   * thing rather than two things that happen to agree.
   */
  function moveEntry(button) {
    var entry = button.closest('[data-config-entry]');
    if (!entry || entry.hasAttribute('data-removed-entry')) {
      return;
    }
    var direction = button.getAttribute('data-move');
    var sibling = direction === 'up' ? entry.previousElementSibling : entry.nextElementSibling;
    if (!sibling) {
      return;
    }
    if (direction === 'up') {
      entry.parentNode.insertBefore(entry, sibling);
    } else {
      entry.parentNode.insertBefore(sibling, entry);
    }
    commitStructure();
  }

  /**
   * Remove one entry.
   *
   * No confirmation dialog: the change is not written to flash until Save, and
   * the panel's own Undo (and the editor's undo stack) can bring the entry
   * back. A modal for a reversible edit is friction, not safety.
   */
  function removeEntry(button) {
    var entry = button.closest('[data-config-entry]');
    if (!entry || entry.hasAttribute('data-removed-entry')) {
      return;
    }
    var name = entry.querySelector('.ts-config-name');
    entry.setAttribute('data-removed-entry', '1');
    entry.open = false;
    entry.classList.add('ts-config-removed');
    setFlash('"' + (name ? name.textContent : 'entry') + '" removed from the XML. Undo restores it.', 'ok');
    commitStructure();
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
   * Paint numbered lines into one of the read-only XML blocks.
   *
   * The block is the same structure everywhere (`.ts-xmlbox` → scroll box →
   * gutter + `<pre>`), so this is the only writer: the field preview, the
   * source preview and the diff all call it, and a change to how XML is shown
   * cannot reach one of them and miss the others.
   *
   * A preview is where "…on line 7" is read, so the numbers have to be there;
   * and a finding has to be clickable, because counting to line 7 by eye is
   * exactly the work the number was meant to save. Lines are addressable
   * elements rather than one text node so a click can scroll to one.
   */
  function paintXmlBlock(host, text, highlightLine, paintLine) {
    if (!host) {
      return;
    }
    var code = host.querySelector('[data-xmlbox-code]');
    var gutter = host.querySelector('[data-xmlbox-gutter]');
    if (!code || !gutter) {
      return;
    }
    // A trailing newline is not an extra line of content.
    var lines = String(text).split('\n');
    if (lines.length > 1 && lines[lines.length - 1] === '') {
      lines.pop();
    }

    code.replaceChildren();
    var numbers = '';
    lines.forEach(function (line, index) {
      var n = index + 1;
      numbers += n + '\n';
      var row = document.createElement('span');
      row.className = 'ts-xmlbox-line' + (highlightLine === n ? ' is-target' : '');
      row.setAttribute('data-line', String(n));
      if (paintLine) {
        paintLine(row, line, n);
      } else {
        // An empty line still needs a glyph, or a block of blank lines
        // collapses and the gutter numbers no longer line up with it.
        row.textContent = line === '' ? '\u00a0' : line;
      }
      code.appendChild(row);
    });
    gutter.textContent = numbers;
  }

  /** Scroll a numbered block to a line. */
  function jumpPreviewTo(host, line) {
    if (!host) {
      return;
    }
    var row = host.querySelector('[data-xmlbox-code] [data-line="' + line + '"]');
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

      paintXmlBlock(dlg.querySelector('.ts-xmlbox'), data.xml || xml);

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

  /*
   * Panel -> XML. Every control in the field panel writes its change into the
   * document, so nothing in the panel is a draft: what is shown is what Save
   * will write. Typing is coalesced (one request per idle moment); a select
   * change is sent at once, because it is a finished decision.
   */
  root.addEventListener('input', function (event) {
    var node = event.target;
    if (!node || !node.closest || !node.closest('.ts-fields-form')) {
      return;
    }
    // The editor's own `input` handler already marked the page dirty; this one
    // only carries the value, so a save state is never raised twice.
    commitFieldsHistory();
    var change = changeFor(null, node);
    if (change) {
      syncFieldsSoon(changeToPayload(change));
    }
  });

  root.addEventListener('change', function (event) {
    var node = event.target;
    if (node && node.closest && node.closest('.ts-fields-form')) {
      var card = node.closest('[data-config-entry]');
      if (card) {
        refreshTypeFields(card);
      }
      // A Type change re-scopes which attributes are meaningful; the Mode
      // default follows it, exactly as Unraid's own Add Container form does.
      if (node.getAttribute('data-attribute') === 'Type') {
        var mode = card && card.querySelector('[data-attribute="Mode"]');
        if (mode) {
          var next = node.value === 'Path' ? 'rw' : (node.value === 'Port' ? 'tcp' : '');
          if (mode.value !== next) {
            mode.value = next;
            mode.setAttribute('data-original', next);
          }
        }
      }
      commitFieldsHistory();
      var change = changeFor(null, node);
      if (change) {
        syncFields(changeToPayload(change));
      }
      return;
    }
    if (node && node.matches && node.matches('[data-batch-select-all]')) {
      root.querySelectorAll('[data-batch-item]').forEach(function (input) {
        input.checked = node.checked;
      });
      syncBatchSelection();
      return;
    }
    if (node && node.matches && node.matches('[data-batch-item]')) {
      syncBatchSelection();
    }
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
    // Reorder, copy and remove live inside <summary>; without this a click
    // would also toggle the entry open (and the request would then re-render
    // the card, throwing the reader out of the panel they were working in).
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
    var duplicateButton = event.target.closest('[data-duplicate-entry]');
    if (duplicateButton) {
      event.preventDefault();
      duplicateEntry(duplicateButton);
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
      // No field payload: every panel edit was already written into the
      // textarea by `fields-sync`, so the XML being submitted is the document.
      var params = {
        filename: form.elements.filename.value,
        xml: form.elements.xml.value
      };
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
    // Column classes, so the stylesheet can budget the width of each one and
    // the Decision cell is guaranteed room for its two controls.
    [
      ['', 'ts-select-col'],
      ['Template', 'ts-col-import-template'],
      ['File', 'ts-col-import-file'],
      ['Status', 'ts-col-import-status'],
      ['Local', 'ts-col-import-local'],
      ['Decision', 'ts-col-import-decision']
    ].forEach(function (pair) {
      var th = document.createElement('th');
      if (pair[1]) { th.className = pair[1]; }
      th.textContent = pair[0];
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

      var decisionCell = el('td', 'ts-col-import-decision');
      var decisionRow = el('div', 'ts-import-decision-cell');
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
        decisionRow.appendChild(select);

        // Compare is the answer to "which one differs?", and it is the reason
        // the archive is kept in the browser: the local file is fetched from
        // the same export endpoint the Download button uses.
        if (entry.class === 'conflict') {
          var compare = el('button', 'ts-btn', 'Compare');
          compare.type = 'button';
          compare.setAttribute('data-import-compare', entry.name);
          decisionRow.appendChild(compare);
        }
      } else {
        decisionRow.appendChild(el('span', 'ts-muted', entry.reason || ''));
      }
      decisionCell.appendChild(decisionRow);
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

  /**
   * Keep the Import button and Select-all honest.
   *
   * The button stays visible and is disabled at zero: a control that vanishes
   * is indistinguishable from a control that was never there, which is exactly
   * what made "Import selected" look missing after an analysis where every row
   * happened to start unchecked.
   */
  function refreshImportButtons() {
    var button = root.querySelector('[data-action="' + importKind + '-import"]');
    var boxes = Array.prototype.slice.call(root.querySelectorAll('[data-import-item]'));
    var selected = boxes.filter(function (box) { return box.checked && !box.disabled; });
    if (button) {
      // Hidden only while there is no plan at all (nothing to import yet);
      // once a plan exists the button stays put and is disabled at zero, so it
      // cannot appear to have gone missing after an analysis.
      button.hidden = boxes.length === 0;
      button.disabled = selected.length === 0;
      button.textContent = selected.length === 0
        ? 'Import selected'
        : 'Import ' + selected.length + ' selected';
      button.title = selected.length === 0 ? 'Tick at least one template first' : '';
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
      // Two different situations, and they used to share one message. Nothing
      // ticked is a mistake the user can fix; every ticked row set to Skip is a
      // deliberate decision, and telling that user to "select at least one
      // template" while one *is* selected reads as a broken button. Say which
      // of the two it is, and point at the control that changes it.
      var ticked = decisions.length > 0;
      setFlash(ticked
        ? 'Every selected entry is set to Skip, so there is nothing to write. '
          + 'Choose Import or Replace in the Decision column first.'
        : 'Tick at least one template in the list, then press Import.', 'warn');
      return;
    }
    button.disabled = true;
    setFlash('Importing ' + chosen.length + ' template(s)…', 'ok');
    request('zip-import', { archive: importB64, decisions: JSON.stringify(decisions) }, function (data) {
      var summary = (data && data.summary) || {};
      var written = (summary.imported || 0) + (summary.replaced || 0);
      // The archive is released as soon as it has been written: it was held in
      // this page as a base64 string, and the plan and the file picker would
      // otherwise keep both the bytes and a table describing them after the
      // work is done. Nothing here can be re-used — a second import of the
      // same archive would have to be analysed again, which is one click.
      importB64 = '';
      importPlan = null;
      var picker = document.getElementById('ts-zip-file');
      if (picker) { picker.value = ''; }

      if (written === 0) {
        // Nothing was written (every chosen row failed, or every row was a
        // skip the server agreed with). Show why instead of leaving the page
        // looking like a successful import.
        renderImportResults(data);
        setFlash('Nothing was imported. ' + describeImportFailures(data), 'warn');
        button.disabled = false;
        refreshImportButtons();
        return;
      }
      // Back to the list, where the new templates are. The count travels in
      // the URL because this navigation throws the page's flash away.
      go('?view=list&notice=imported&count=' + encodeURIComponent(String(written)));
    }, function () {
      // A failed request leaves the archive in place so the reader can retry.
      button.disabled = false;
    });
  }

  /** One readable line for the reasons an import wrote nothing. */
  function describeImportFailures(data) {
    var failed = (data.results || []).filter(function (result) { return !result.ok; });
    if (!failed.length) {
      return 'Every selected entry was skipped.';
    }
    return failed.slice(0, 3).map(function (result) {
      return (result.name || 'entry') + ': ' + (result.message || result.code || 'failed');
    }).join('; ') + (failed.length > 3 ? ' (+' + (failed.length - 3) + ' more)' : '');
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
      // Same two causes as the ZIP panel, and the same reason they need two
      // sentences: "select at least one template" said to a user who has one
      // selected (set to Skip) is an instruction that cannot be followed.
      setFlash(decisions.length > 0
        ? 'Every selected entry is set to Skip, so there is nothing to write. '
          + 'Choose Import or Replace in the Decision column first.'
        : 'Tick at least one template in the list, then press Import.', 'warn');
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
    // Compare is looked up first, and before the `data-action` gate below.
    // It used to sit after `if (!button) return;`, which meant a button whose
    // only marker is `data-import-compare` could never be reached: the click
    // returned early on every press. That is why "Compare" did nothing while
    // looking like a live control.
    var compare = event.target.closest('[data-import-compare]');
    if (compare) {
      event.preventDefault();
      compareImport(compare);
      return;
    }

    var button = event.target.closest('[data-action]');
    if (!button) { return; }
    var action = button.getAttribute('data-action');

    if (action === 'batch-export') { exportSelection(button); return; }
    if (action === 'zip-analyse') { analyseZip(button); return; }
    if (action === 'zip-import') { importZip(button); return; }
    if (action === 'git-clone') { cloneRepository(button); return; }
    if (action === 'git-import') { importGit(button); return; }
    if (action === 'git-cancel') { cancelClone(button); return; }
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
      // Ticking a row is a statement of intent, so it must not leave the row
      // saying Skip. A conflicting row defaults to Skip (overwriting is not
      // something to do by accident), but once the user ticks it the tick is the
      // instruction: promote Skip to the row's writable action. Leaving it at
      // Skip made "tick the row, press Import" do nothing at all.
      var row = target.closest('[data-import-row]');
      var select = row && row.querySelector('[data-import-decision]');
      if (select && target.checked && select.value === 'skip') {
        var writable = select.querySelector('option[value="import"]')
          ? 'import'
          : (select.querySelector('option[value="replace"]') ? 'replace' : null);
        if (writable) {
          select.value = writable;
        }
      }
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
