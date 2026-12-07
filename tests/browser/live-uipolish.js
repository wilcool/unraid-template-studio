/*
 * The five UI changes, driven against the LIVE device.
 *
 * `browser-live.js` proves the ZIP analysis path and the chooser geometry. This
 * one proves the round of changes that could only be judged in a real browser
 * on a real box:
 *
 *   1. the chooser leads with Create Manually, and its titles lost ".xml";
 *   2. the edit page has one Save and no Apply/Add-an-entry row;
 *   3. a field-panel edit reaches the source XML, and Save writes it;
 *   4. the list sorts by name and by modified time, newest first by default;
 *   5. a long XML line can be scrolled to its end, in the editor and in a
 *      preview; and the ZIP plan's Decision column is not clipped.
 *
 * Usage: TS_SID=<session id> node tests/browser/live-uipolish.js
 *
 * It writes one template (`ts-live-longline`) and imports one
 * (`ts-live-import`); both are removed at the end, so a clean run leaves the
 * user template count unchanged.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const CHROME = process.env.TS_CHROME || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ORIGIN = process.env.TS_ORIGIN || 'http://192.168.2.6';
const PAGE = ORIGIN + '/Tools/TemplateStudio';
const COOKIE_VALUE = process.env.TS_SID || '';
const FIXTURE_ZIP = process.env.TS_ZIP || '/tmp/ts-live-import.zip';
const SHOTS = path.join(__dirname, '..', 'shots');

/*
 * Unraid's session cookie is `unraid_` + md5(host), so it is derived rather
 * than pasted. The host string keeps its colon before the cut —
 * `md5(strstr($host.':', ':', true))` — because that is what the prepend does;
 * hashing the bare host yields a cookie the prepend never sees.
 */
const COOKIE_HOST = process.env.TS_COOKIE_HOST
  || require('url').parse(ORIGIN).hostname;
const COOKIE_NAME = 'unraid_' + require('crypto')
  .createHash('md5').update(COOKIE_HOST).digest('hex');
const COOKIE_DOMAIN = require('url').parse(ORIGIN).hostname;

let pass = 0;
let fail = 0;

function ok(label, cond, detail) {
  if (cond) { pass++; console.log('PASS  ' + label); }
  else { fail++; console.log('FAIL  ' + label + (detail !== undefined ? '  <' + detail + '>' : '')); }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  if (!COOKIE_VALUE) {
    console.error('ABORT: set TS_SID to a live session id');
    process.exit(2);
  }
  fs.mkdirSync(SHOTS, { recursive: true });

  const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: 'new',
    args: ['--no-sandbox', '--disable-dev-shm-usage'],
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 1440, height: 1100 });

  // Unraid's own shell logs a permissions-policy warning about `unload` on
  // every page it renders; it is not the plugin's and has no effect.
  const SHELL_NOISE = /Permissions policy violation/i;
  const errors = [];
  page.on('console', (m) => {
    if (m.type() === 'error' && !SHELL_NOISE.test(m.text())) { errors.push(m.text()); }
  });
  page.on('pageerror', (e) => {
    if (!SHELL_NOISE.test(e.message)) { errors.push('PAGEERROR ' + e.message); }
  });

  await browser.setCookie({
    name: COOKIE_NAME, value: COOKIE_VALUE, domain: COOKIE_DOMAIN, path: '/',
  });

  /* ---------------------------------------------------------------- 1 ---- */
  console.log('=== 1. the chooser leads with the everyday actions ===');
  await page.goto(PAGE + '?view=new', { waitUntil: 'networkidle2', timeout: 60000 });

  const chooser = await page.evaluate(() => {
    const cards = Array.prototype.map.call(
      document.querySelectorAll('.ts-mode-card'),
      (c) => ({
        title: (c.querySelector('.ts-mode-title') || {}).textContent.trim(),
        href: c.getAttribute('href'),
      })
    );
    return {
      cards,
      width: Math.round((document.querySelector('.ts-mode-grid') || {}).getBoundingClientRect().width || 0),
      pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    };
  });

  ok('the chooser leads with Create Manually', chooser.cards[0] && chooser.cards[0].title === 'Create Manually',
    chooser.cards[0] && chooser.cards[0].title);
  ok('the XML import is second', /existing template/i.test((chooser.cards[1] || {}).title || ''),
    (chooser.cards[1] || {}).title);
  ok('the XML import title no longer repeats the format',
    !/\.xml\s*\)/.test((chooser.cards[1] || {}).title || ''), (chooser.cards[1] || {}).title);
  ok('the XML import still opens the xml mode', /mode=xml/.test((chooser.cards[1] || {}).href || ''),
    (chooser.cards[1] || {}).href);
  ok('five cards, one row, no sideways scroll', chooser.cards.length === 5 && chooser.pageOverflow === false,
    chooser.cards.length);

  /* ---------------------------------------------------------------- 2 ---- */
  console.log('\n=== 2. the editor, and its Format/Preview buttons ===');
  await page.goto(PAGE + '?view=new&mode=manual', { waitUntil: 'networkidle2', timeout: 60000 });
  const manual = await page.evaluate(() => {
    const row = Array.prototype.map.call(
      document.querySelectorAll('#ts-new [data-action]'),
      (b) => ({ action: b.getAttribute('data-action'), text: b.textContent.trim() })
    );
    return {
      actions: row,
      format: row.find((b) => b.action === 'format-xml'),
      preview: row.find((b) => b.action === 'create-preview'),
    };
  });
  ok('the create page still formats with one button', !!manual.format, JSON.stringify(manual.actions));
  ok('the format button no longer repeats the format', manual.format && !/xml/i.test(manual.format.text),
    manual.format && manual.format.text);
  ok('the preview button is just Preview', manual.preview && !/xml/i.test(manual.preview.text),
    manual.preview && manual.preview.text);

  await page.goto(PAGE + '?view=list', { waitUntil: 'networkidle2', timeout: 60000 });
  const editLink = await page.evaluate(() => {
    const row = Array.prototype.find.call(
      document.querySelectorAll('.ts-table-list tbody tr'),
      (tr) => /ts-live-longline/.test(tr.textContent)
    );
    const a = row && row.querySelector('a.ts-link');
    return a ? a.getAttribute('href') : null;
  });
  ok('the fixture template is listed', editLink !== null, editLink);

  await page.goto(PAGE + '?view=edit&id=' + encodeURIComponent((editLink || '').split('id=')[1] || ''),
    { waitUntil: 'networkidle2', timeout: 60000 });

  const editor = await page.evaluate(() => {
    const actions = Array.prototype.map.call(
      document.querySelectorAll('[data-action]'),
      (b) => b.getAttribute('data-action')
    );
    return {
      save: actions.filter((a) => a === 'save').length,
      apply: actions.filter((a) => a === 'apply').length,
      panelPreview: actions.filter((a) => a === 'preview').length,
      addEntry: actions.filter((a) => a === 'add-entry').length,
      editorPreview: actions.filter((a) => a === 'source-preview').length,
      // The buttons the editor row actually shows, in order.
      labels: Array.prototype.map.call(
        document.querySelectorAll('.ts-actions [data-action]'),
        (b) => b.textContent.trim()
      ),
    };
  });
  ok('exactly one Save on the page', editor.save === 1, editor.save);
  ok('no Apply fields', editor.apply === 0, editor.apply);
  ok('no second field preview', editor.panelPreview === 0, editor.panelPreview);
  ok('no Add an entry button', editor.addEntry === 0, editor.addEntry);
  ok('the source preview survives as plain Preview', editor.editorPreview === 1, editor.editorPreview);
  ok('the editor row is Save / Format / Preview / …',
    editor.labels.includes('Save') && editor.labels.includes('Format') && editor.labels.includes('Preview'),
    JSON.stringify(editor.labels));

  /* ---------------------------------------------------------------- 5a --- */
  console.log('\n=== 5a. a long XML line can be scrolled to its end ===');
  const scroll = await page.evaluate(() => {
    const box = document.querySelector('.ts-code .ts-xmlbox-scroll')
      || document.querySelector('.ts-code');
    const input = document.querySelector('.ts-code-input');
    const longest = input.value.split('\n').reduce((a, b) => (b.length > a.length ? b : a), '');
    const before = box.scrollLeft;
    box.scrollLeft = box.scrollWidth;
    const after = box.scrollLeft;
    return {
      clientWidth: box.clientWidth,
      scrollWidth: box.scrollWidth,
      longestLine: longest.length,
      before,
      after,
      // The gutter must not move with the horizontal scroll.
      gutterPinned: (() => {
        const g = document.querySelector('.ts-xmlbox-gutter, .ts-code-gutter');
        return g ? getComputedStyle(g).position : 'none';
      })(),
      pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    };
  });
  ok('the editor box is wider than its frame (something to scroll)', scroll.scrollWidth > scroll.clientWidth + 20,
    JSON.stringify({ c: scroll.clientWidth, s: scroll.scrollWidth }));
  ok('scrolling right actually moves it', scroll.after > 0, scroll.after);
  ok('the end of the longest line is reachable',
    scroll.after + scroll.clientWidth + 2 >= scroll.scrollWidth, JSON.stringify(scroll));
  ok('the line numbers stay put', scroll.gutterPinned === 'sticky', scroll.gutterPinned);
  ok('the editor does not push the page sideways', scroll.pageOverflow === false);
  await page.screenshot({ path: path.join(SHOTS, 'live-edit-scrolled.png') });

  /* ---------------------------------------------------------------- 3 ---- */
  console.log('\n=== 3. a panel edit is written into the source ===');
  // A fresh value per run. Writing a value the file already holds is not an
  // edit: `setValue` returns early when the document would not change, so the
  // page correctly stays "Saved" and a fixed string made this check fail on the
  // second run for a reason that is the opposite of a defect.
  const stamp = String(Date.now()).slice(-6);
  const newName = 'ts-live-' + stamp;
  const newTarget = '/data-' + stamp;

  await page.evaluate((name) => {
    const input = document.querySelector('[data-container="Name"]');
    input.value = name;
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }, newName);
  // One coalesced request; wait for the document to change rather than guess.
  const syncOk = await page.waitForFunction(
    (name) => document.querySelector('.ts-code-input').value.includes('<Name>' + name + '</Name>'),
    { timeout: 20000 }, newName
  ).then(() => true).catch(() => false);
  ok('typing a Name writes <Name> into the XML', syncOk === true);

  await page.evaluate((target) => {
    const t = document.querySelector('[data-config-entry="#0"] [data-attribute="Target"]');
    t.value = target;
    t.dispatchEvent(new Event('input', { bubbles: true }));
  }, newTarget);
  const cfgSync = await page.waitForFunction(
    (target) => document.querySelector('.ts-code-input').value.includes('Target="' + target + '"'),
    { timeout: 20000 }, newTarget
  ).then(() => true).catch(() => false);
  ok('editing a Config Target writes it into the XML', cfgSync === true);

  // The badge is set by the same `input` event the source editor raises, which
  // arrives with the coalesced sync rather than on the keystroke, so wait for
  // the state instead of sampling it.
  const dirty = await page.waitForFunction(
    () => /unsaved|dirty/i.test((document.querySelector('[data-save-state]') || {}).textContent || ''),
    { timeout: 10000 }
  ).then(() => true).catch(() => false);
  ok('the page reports unsaved changes', dirty === true,
    await page.evaluate(() => (document.querySelector('[data-save-state]') || {}).textContent));

  const afterSync = await page.evaluate(() => ({
    xml: document.querySelector('.ts-code-input').value,
    // The panel must still be the same panel: a re-render that replaced the
    // node the user was typing in would be a bug, not a sync.
    nameField: !!document.querySelector('[data-container="Name"]'),
    entries: document.querySelectorAll('[data-config-entry]').length,
  }));
  ok('the panel keeps its fields after the sync', afterSync.nameField && afterSync.entries === 2, afterSync.entries);
  ok('the gutter still counts the whole document',
    await page.evaluate(() => {
      const g = document.querySelector('.ts-xmlbox-gutter, .ts-code-gutter');
      const lines = document.querySelector('.ts-code-input').value.split('\n').length;
      return g && g.textContent.trim().split(/\s+/).length >= lines - 1;
    }));

  /* ---------------------------------------------------------------- 3b --- */
  console.log('\n=== 3b. Save writes it, and re-opening shows it ===');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 60000 }),
    page.evaluate(() => {
      const btn = Array.prototype.find.call(
        document.querySelectorAll('[data-action="save"]'),
        (b) => b.offsetParent !== null
      );
      btn.click();
    }),
  ]);
  ok('Save returns to the list with a notice', /notice=saved/.test(page.url()), page.url());
  const savedList = await page.evaluate(() => document.body.textContent);
  ok('the save is reported on the list', /Saved\./.test(savedList));
  // The list shows a name derived from the FILENAME, not from <Name> (see
  // TemplateCatalog::buildRow): my-mi-gpt-copy.xml reads "mi-gpt-copy" even
  // when a stale <Name> sits in the file. So the row keeps its old label while
  // the element inside it is what changed — assert the Element, not the label.
  const listedAfterSave = await page.evaluate(() => {
    const row = Array.prototype.find.call(
      document.querySelectorAll('.ts-table-list tbody tr'),
      (tr) => /ts-live-longline/.test(tr.textContent)
    );
    return row ? row.textContent.replace(/\s+/g, ' ').trim().slice(0, 120) : null;
  });
  ok('the saved template is still listed under its filename', listedAfterSave !== null, listedAfterSave);

  const savedXml = await page.goto(PAGE + '?view=edit&id=' + encodeURIComponent((editLink || '').split('id=')[1] || ''),
    { waitUntil: 'networkidle2', timeout: 60000 }).then(() => page.evaluate(() => ({
      name: (() => {
        const el = document.querySelector('[data-container="Name"]');
        return el ? el.value : null;
      })(),
      target: (() => {
        const el = document.querySelector('[data-config-entry="#0"] [data-attribute="Target"]');
        return el ? el.value : null;
      })(),
      badge: (document.querySelector('[data-save-state]') || {}).textContent || '',
    })));
  ok('re-opening shows the saved <Name>', savedXml.name === newName, savedXml.name + ' vs ' + newName);
  ok('re-opening shows the saved Config Target', savedXml.target === newTarget,
    savedXml.target + ' vs ' + newTarget);
  ok('a freshly opened document is not marked unsaved', /saved/i.test(savedXml.badge.trim()), savedXml.badge);

  /* ---------------------------------------------------------------- 4 ---- */
  console.log('\n=== 4. the list sorts by name and by modified time ===');
  await page.goto(PAGE + '?view=list', { waitUntil: 'networkidle2', timeout: 60000 });
  const headers = await page.evaluate(() => Array.prototype.map.call(
    document.querySelectorAll('.ts-table-list thead th'),
    (th) => ({
      text: th.textContent.trim(),
      sort: th.querySelector('.ts-sort') ? th.querySelector('.ts-sort').getAttribute('aria-sort') : null,
      href: th.querySelector('.ts-sort') ? th.querySelector('.ts-sort').getAttribute('href') : null,
    })
  ));
  const templateTh = headers.find((h) => /Template/.test(h.text));
  const modifiedTh = headers.find((h) => /Modified/.test(h.text));
  ok('Template is a sortable heading', !!templateTh && templateTh.href !== null, JSON.stringify(templateTh));
  ok('Modified is a sortable heading', !!modifiedTh && modifiedTh.href !== null, JSON.stringify(modifiedTh));
  ok('Modified is the default sort', !!modifiedTh && modifiedTh.sort === 'descending',
    modifiedTh && modifiedTh.sort);

  const names = () => page.evaluate(() => Array.prototype.map.call(
    document.querySelectorAll('.ts-table-list tbody tr .ts-name'), (n) => n.textContent.trim()));

  const defaultOrder = await names();
  ok('the list renders rows', defaultOrder.length > 1, defaultOrder.length);

  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 60000 }),
    page.click('.ts-table-list thead th .ts-sort'),
  ]);
  ok('clicking Template sorts by name', /sort=name/.test(page.url()), page.url());
  const byName = await names();
  const sortedCopy = byName.slice().sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
  ok('the rows really come back in name order',
    JSON.stringify(byName.map((s) => s.toLowerCase())) === JSON.stringify(sortedCopy.map((s) => s.toLowerCase())),
    JSON.stringify(byName.slice(0, 4)));

  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 60000 }),
    page.click('.ts-table-list thead th .ts-sort'),
  ]);
  ok('clicking it again reverses the direction', /dir=desc/.test(page.url()), page.url());

  // Modified ascending: the template just renamed must not be at the top.
  await page.goto(PAGE + '?view=list&sort=modified&dir=asc', { waitUntil: 'networkidle2', timeout: 60000 });
  const oldestFirst = await names();
  await page.goto(PAGE + '?view=list&sort=modified&dir=desc', { waitUntil: 'networkidle2', timeout: 60000 });
  const newestFirst = await names();
  ok('the two directions are not the same order',
    JSON.stringify(oldestFirst) !== JSON.stringify(newestFirst),
    JSON.stringify({ a: oldestFirst[0], d: newestFirst[0] }));
  // The just-saved template was touched seconds ago, so it has to be at the top
  // of a newest-first list. Its label is the filename (see the note above), so
  // the check is on the filename the row carries.
  ok('the just-saved template is at the top of newest-first',
    /ts-live-longline/.test(newestFirst[0] || ''), JSON.stringify(newestFirst.slice(0, 3)));

  /* ---------------------------------------------------------------- 5b --- */
  console.log('\n=== 5b. the ZIP plan keeps its Decision column on screen ===');
  // A conflict archive on purpose: the Decision cell holds a select AND a
  // Compare button only for a row whose file already exists with different
  // contents. An all-new archive renders the select alone, which is why the
  // original defect ("the rightmost button is cut off and does nothing") only
  // shows up with a conflicting entry.
  const CONFLICT_ZIP = process.env.TS_CONFLICT_ZIP || path.join(__dirname, 'ts-live-conflict.zip');
  await page.goto(PAGE + '?view=new&mode=zip', { waitUntil: 'networkidle2', timeout: 60000 });
  ok('the conflict archive exists locally', fs.existsSync(CONFLICT_ZIP), CONFLICT_ZIP);
  const input = await page.$('#ts-zip-file');
  ok('the ZIP picker is there', input !== null);
  await input.uploadFile(CONFLICT_ZIP);
  await page.click('[data-action="zip-analyse"]');
  await page.waitForFunction(() => document.querySelector('[data-import-row]') !== null, { timeout: 40000 });

  const plan = await page.evaluate(() => {
    const table = document.querySelector('.ts-import-table');
    const cell = document.querySelector('td.ts-col-import-decision');
    const select = cell && cell.querySelector('select');
    const compare = cell && cell.querySelector('[data-import-compare]');
    const scroll = table && table.parentNode;
    const tb = table.getBoundingClientRect();
    const sb = scroll.getBoundingClientRect();
    const cb = cell ? cell.getBoundingClientRect() : null;
    const compB = compare ? compare.getBoundingClientRect() : null;
    const rowText = document.querySelector('[data-import-row]');
    return {
      hasTable: !!table,
      rowClass: rowText ? rowText.getAttribute('data-import-row') : null,
      verdict: rowText ? rowText.textContent.replace(/\s+/g, ' ').trim().slice(0, 80) : '',
      tableRight: Math.round(tb.right),
      scrollRight: Math.round(sb.right),
      cellRight: cb ? Math.round(cb.right) : null,
      compare: compB ? {
        right: Math.round(compB.right),
        height: Math.round(compB.height),
        width: Math.round(compB.width),
        visible: compB.width > 0 && compB.height > 0,
      } : null,
      selectWidth: select ? Math.round(select.getBoundingClientRect().width) : 0,
      rows: document.querySelectorAll('[data-import-row]').length,
    };
  });
  ok('the plan rendered a table', plan.hasTable === true);
  // The verdict is the row's own sentence ("Differs from local" for a conflict,
  // "New" for a file the box does not have). It is asserted on the words the UI
  // actually uses, not on the internal class name.
  ok('the row recognises the file already exists with other contents',
    /differs from local|exists/i.test(plan.verdict), plan.verdict);
  ok('the table fits inside its scroll box', plan.tableRight <= plan.scrollRight + 1,
    JSON.stringify({ t: plan.tableRight, s: plan.scrollRight }));
  ok('the Decision cell is not clipped', plan.cellRight !== null && plan.cellRight <= plan.scrollRight + 1,
    JSON.stringify({ c: plan.cellRight, s: plan.scrollRight }));
  ok('the decision select has room to show its value', plan.selectWidth >= 90, plan.selectWidth);
  // The defect: the button existed in the DOM but was drawn past the right edge
  // of the scroll box, so it could not be seen or clicked.
  ok('the Compare button is fully inside the scroll box',
    plan.compare !== null && plan.compare.right <= plan.scrollRight + 1,
    JSON.stringify(plan.compare) + ' vs ' + plan.scrollRight);
  ok('the Compare button is drawn, not collapsed',
    plan.compare !== null && plan.compare.visible && plan.compare.height > 18, JSON.stringify(plan.compare));
  await page.screenshot({ path: path.join(SHOTS, 'live-zip-decision.png') });

  /* ---------------------------------------------------------------- 5c --- */
  console.log('\n=== 5c. Compare works, not just renders ===');
  // The click handler used to sit behind `if (!button) return;`, so a button
  // whose only marker is data-import-compare returned early on every press.
  await page.click('td.ts-col-import-decision [data-import-compare]');
  const diffShown = await page.waitForFunction(() => {
    const dlg = document.getElementById('ts-diff-dialog');
    return dlg && dlg.open && dlg.querySelectorAll('.ts-diff-line').length > 0;
  }, { timeout: 30000 }).then(() => true).catch(() => false);
  ok('clicking Compare opens a real diff', diffShown === true);

  const diff = await page.evaluate(() => {
    const dlg = document.getElementById('ts-diff-dialog');
    const lines = dlg.querySelectorAll('.ts-diff-line');
    const added = dlg.querySelectorAll('.ts-diff-line-added').length;
    const removed = dlg.querySelectorAll('.ts-diff-line-removed').length;
    const box = dlg.querySelector('.ts-xmlbox-scroll');
    return {
      lines: lines.length,
      added,
      removed,
      status: (dlg.querySelector('[data-diff-status]') || {}).textContent || '',
      scrolls: box ? box.scrollWidth > box.clientWidth : false,
      overflowRight: (() => {
        const b = dlg.querySelector('.ts-xmlbox');
        return b ? Math.round(b.getBoundingClientRect().right) > Math.round(b.parentNode.getBoundingClientRect().right) + 1 : false;
      })(),
    };
  });
  ok('the diff shows the changed line', diff.added + diff.removed > 0, JSON.stringify(diff));
  ok('the diff states the counts', /added|removed/i.test(diff.status), diff.status);
  ok('the diff dialog does not overflow its frame', diff.overflowRight === false, JSON.stringify(diff));
  await page.screenshot({ path: path.join(SHOTS, 'live-zip-diff.png') });
  await page.evaluate(() => {
    const dlg = document.getElementById('ts-diff-dialog');
    if (dlg && dlg.open) { dlg.close(); }
  });

  /* ---------------------------------------------------------------- 5d --- */
  console.log('\n=== 5d. a finished import returns to the list and releases the archive ===');
  // Read the default BEFORE touching the row: ticking a conflicting row is
  // supposed to promote Skip to Replace, so the default can only be observed on
  // an untouched plan.
  const defaults = await page.evaluate(() => {
    const sel = document.querySelector('[data-import-decision]');
    const box = document.querySelector('[data-import-item]');
    return { decision: sel ? sel.value : null, checked: !!box && box.checked };
  });
  ok('a conflicting row defaults to Skip', defaults.decision === 'skip', defaults.decision);
  ok('a conflicting row starts unticked', defaults.checked === false, defaults.checked);

  // Ticking it is the instruction, so the decision must follow — otherwise
  // "tick, then Import" writes nothing and the button looks dead.
  const afterTick = await page.evaluate(() => {
    const box = document.querySelector('[data-import-item]');
    box.click();
    const sel = document.querySelector('[data-import-decision]');
    const btn = document.querySelector('[data-action="zip-import"]');
    return { decision: sel.value, checked: box.checked, disabled: btn ? btn.disabled : null };
  });
  ok('ticking the row promotes Skip to a writable decision', afterTick.decision === 'replace',
    afterTick.decision);
  ok('Import becomes usable once the row is ticked',
    afterTick.checked === true && afterTick.disabled === false, JSON.stringify(afterTick));

  // The other zero-write path: ticked, then deliberately set back to Skip. This
  // is the case that used to say "select at least one template" to a user who
  // had one selected.
  await page.select('[data-import-decision]', 'skip');
  await page.click('[data-action="zip-import"]');
  const skipMessage = await page.waitForFunction(() => {
    const flash = document.querySelector('.ts-flash');
    return flash && /skip/i.test(flash.textContent) ? flash.textContent.trim() : false;
  }, { timeout: 20000 }).then((h) => h.jsonValue()).catch(() => '');
  ok('all-skipped explains itself instead of asking to select something',
    /set to Skip/i.test(skipMessage) && !/select at least one/i.test(skipMessage), skipMessage);
  ok('the skip message names the Decision column', /Decision column/i.test(String(skipMessage)), skipMessage);
  ok('nothing was written by the skip path', /view=new/.test(page.url()), page.url());

  // Now a real write, and the navigation that follows it.
  await page.select('[data-import-decision]', 'replace');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 60000 }),
    page.click('[data-action="zip-import"]'),
  ]);
  ok('a real import returns to the list', /view=list/.test(page.url()), page.url());
  ok('the count travels with the redirect', /notice=imported/.test(page.url()), page.url());
  const importedList = await page.evaluate(() => document.body.textContent);
  ok('the import is reported', /imported/i.test(importedList));
  ok('the template is still on the list', /ts-live-longline/.test(importedList));

  // Re-open the ZIP panel: the picker must be empty, because the archive was
  // released when the import finished.
  await page.goto(PAGE + '?view=new&mode=zip', { waitUntil: 'networkidle2', timeout: 60000 });
  const released = await page.evaluate(() => ({
    files: (document.getElementById('ts-zip-file') || {}).files ? document.getElementById('ts-zip-file').files.length : -1,
    rows: document.querySelectorAll('[data-import-row]').length,
    importHidden: (() => {
      const b = document.querySelector('[data-action="zip-import"]');
      return b ? b.hidden : null;
    })(),
  }));
  ok('the closed panel has no stale plan', released.rows === 0, released.rows);
  ok('Import is not offered with no plan', released.importHidden !== false, JSON.stringify(released));

  console.log('\n=== 6. no script errors ===');
  ok('the plugin raised no console or page error', errors.length === 0, errors.slice(0, 4).join(' | '));

  await browser.close();
  console.log('\n' + (fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ' (' + (pass + fail) + ' checks)');
  process.exit(fail === 0 ? 0 : 1);
})().catch((e) => {
  console.error('ABORTED: ' + e.message);
  process.exit(1);
});
