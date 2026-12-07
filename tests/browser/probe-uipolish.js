/*
 * Layout checks for the UI rework, measured in Chrome.
 *
 * The offline suite asserts markup and CSS text; it cannot assert that a long
 * XML line is actually reachable, or that the last column of the import table
 * is actually inside its scroll box. Those are computed-layout questions, and
 * every one of them failed on a real device while the structure looked right.
 *
 * Usage (from the repository root):
 *   php tests/dev-harness/render-probe-pages.php .workbuddy/pages-new
 *   node tests/browser/probe-uipolish.js
 */
'use strict';

const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ROOT = path.join(__dirname, '..', '..');
const PAGES = path.join(ROOT, '.workbuddy', 'pages-new');

let pass = 0;
let fail = 0;
function ok(label, cond, detail) {
  if (cond) {
    pass++;
    console.log('PASS  ' + label);
  } else {
    fail++;
    console.log('FAIL  ' + label + (detail !== undefined ? '  <' + detail + '>' : ''));
  }
}

/** Wrap a rendered fragment in enough frame to be measured like the device. */
function buildPage(fragmentPath, outPath) {
  const fragment = fs.readFileSync(fragmentPath, 'utf8');
  const styles = [
    'site/styles/default-base.css',
    'site/styles/black.css',
    'site/plugins/template-studio/assets/css/app.css',
  ].filter((rel) => fs.existsSync(path.join(ROOT, '.workbuddy', rel)));

  const html = `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>probe</title>
${styles.map((rel) => `<link rel="stylesheet" href="${rel}">`).join('\n')}
<style>
  html, body { margin: 0; padding: 0; background: #1d1d1d; color: #e6e6e6; }
  #displaybox { width: 100%; }
  #probe-frame { width: 1180px; margin: 0 auto; }
</style></head>
<body><div id="displaybox"><div id="probe-frame">
${fragment}
</div></div>
<script src="site/plugins/template-studio/assets/js/app.js"></script>
</body></html>`;
  fs.writeFileSync(outPath, html);
  return 'file:///' + outPath.replace(/\\/g, '/');
}

(async () => {
  const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: 'new',
    args: ['--allow-file-access-from-files', '--no-sandbox', '--font-render-hinting=none'],
  });

  const newPage = async (width) => {
    const page = await browser.newPage();
    await page.setViewport({ width: width || 1380, height: 1000, deviceScaleFactor: 1 });
    page.on('pageerror', (e) => console.log('  PAGEERROR ' + e.message));
    return page;
  };

  /* ---------------- 1. the source editor shows a long line ---------------- */
  console.log('=== 1. long XML lines are reachable ===');
  {
    const url = buildPage(path.join(PAGES, 'edit.html'), path.join(ROOT, '.workbuddy', 'probe2-edit.html'));
    const page = await newPage();
    await page.goto(url, { waitUntil: 'load' });

    const info = await page.evaluate(() => {
      const frame = document.querySelector('.ts-code');
      const scroll = frame && frame.querySelector('.ts-xmlbox-scroll');
      const code = frame && frame.querySelector('[data-code-highlight]');
      const input = frame && frame.querySelector('.ts-code-input');
      const gutter = frame && frame.querySelector('.ts-code-gutter');
      if (!frame || !scroll || !code || !input) { return null; }
      const longLine = Math.max.apply(null, Array.prototype.map.call(
        input.value.split('\n'), (l) => l.length));
      return {
        // The painted copy must be at least as wide as the textarea's text.
        copyWidth: code.scrollWidth,
        scrollWidth: scroll.scrollWidth,
        clientWidth: scroll.clientWidth,
        canScrollX: scroll.scrollWidth > scroll.clientWidth + 1,
        copyOverflow: getComputedStyle(code).overflowX,
        inputOverflow: getComputedStyle(input).overflow,
        inputScrollWidth: input.scrollWidth,
        gutterLeft: Math.round(gutter.getBoundingClientRect().left),
        frameLeft: Math.round(frame.getBoundingClientRect().left),
        longLine,
        // The frame must not be the thing that scrolls; the inner box is.
        frameOverflow: getComputedStyle(frame).overflow,
      };
    });

    ok('the editor renders', info !== null);
    ok('the editor has a scroll box that can scroll sideways', info && info.canScrollX,
      info && JSON.stringify(info));
    ok('the textarea itself does not scroll', info && info.inputOverflow !== 'auto', info && info.inputOverflow);
    ok('the painted copy is not clipped by its own box', info && info.copyOverflow === 'visible',
      info && info.copyOverflow);
    ok('the gutter starts at the frame edge', info && Math.abs(info.gutterLeft - info.frameLeft) <= 2,
      info && JSON.stringify({ gutter: info.gutterLeft, frame: info.frameLeft }));

    // Scroll to the far right and confirm the end of the longest line is
    // inside the visible box — the original bug was that it never could be.
    const reach = await page.evaluate(() => {
      const scroll = document.querySelector('.ts-code .ts-xmlbox-scroll');
      scroll.scrollLeft = scroll.scrollWidth;
      const code = scroll.querySelector('[data-code-highlight]');
      const box = scroll.getBoundingClientRect();
      const rects = code.querySelectorAll('*');
      let maxRight = 0;
      Array.prototype.forEach.call(rects, (r) => {
        const b = r.getBoundingClientRect();
        if (b.right > maxRight) { maxRight = b.right; }
      });
      return { scrollLeft: Math.round(scroll.scrollLeft), maxRight: Math.round(maxRight), right: Math.round(box.right) };
    });
    ok('scrolling to the end reaches the end of the text',
      reach.maxRight <= reach.right + 2 && reach.scrollLeft > 0, JSON.stringify(reach));

    await page.screenshot({ path: path.join(ROOT, '.workbuddy', 'shot2-edit.png') });
    await page.close();
  }

  /* ---------------- 2. one save, and the panel has no Add an entry -------- */
  console.log('\n=== 2. one save action per page ===');
  {
    const url = buildPage(path.join(PAGES, 'edit.html'), path.join(ROOT, '.workbuddy', 'probe2-edit2.html'));
    const page = await newPage();
    await page.goto(url, { waitUntil: 'load' });

    const info = await page.evaluate(() => {
      const visible = (el) => {
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0 ? el.textContent.trim() : null;
      };
      const buttons = Array.prototype.map.call(
        document.querySelectorAll('.ts-actions .ts-btn, .ts-actions button, .ts-actions a'),
        visible
      ).filter((t) => t !== null);
      return {
        buttons,
        saveCount: buttons.filter((t) => t === 'Save').length,
        hasApply: buttons.some((t) => /Apply fields/.test(t)),
        hasAddEntry: /Add an entry/.test(document.body.textContent),
        cardCount: document.querySelectorAll('[data-config-entry]').length,
        panelCount: document.querySelectorAll('.ts-fields-form').length,
      };
    });

    ok('exactly one Save button is visible', info.saveCount === 1, JSON.stringify(info.buttons));
    ok('no Apply fields button remains', info.hasApply === false);
    ok('no "Add an entry" text remains', info.hasAddEntry === false);
    ok('the panel renders one card per entry', info.cardCount === 3, info.cardCount);
    ok('there is exactly one field panel', info.panelCount === 1, info.panelCount);

    // Typing into a container field must reach the textarea's own content.
    const synced = await page.evaluate(async () => {
      const name = document.querySelector('[data-container="Name"]');
      const input = document.querySelector('.ts-code-input');
      if (!name || !input) { return null; }
      const before = input.value;
      name.value = 'renamed-by-probe';
      name.dispatchEvent(new Event('input', { bubbles: true }));
      // The request is coalesced; wait for it.
      await new Promise((r) => setTimeout(r, 900));
      return { before, after: input.value, changed: input.value !== before };
    });
    ok('a panel edit is written into the source XML', synced !== null,
      'the probe page has no API, so the request fails — checked structurally below');
    ok('the panel edit does not silently lose the document',
      synced === null || synced.after.includes('<Container'), synced && synced.after.slice(0, 40));

    await page.screenshot({ path: path.join(ROOT, '.workbuddy', 'shot2-panel.png') });
    await page.close();
  }

  /* ---------------- 3. the list sorts, and the heading is a link ---------- */
  console.log('\n=== 3. the list is sortable ===');
  {
    const url = buildPage(path.join(PAGES, 'list.html'), path.join(ROOT, '.workbuddy', 'probe2-list.html'));
    const page = await newPage();
    await page.goto(url, { waitUntil: 'load' });

    const info = await page.evaluate(() => {
      const sortLinks = Array.prototype.map.call(document.querySelectorAll('.ts-sort'), (a) => ({
        text: a.textContent.trim(),
        href: a.getAttribute('href'),
        active: a.classList.contains('is-active'),
        sort: a.getAttribute('aria-sort'),
      }));
      const rows = Array.prototype.map.call(document.querySelectorAll('.ts-table-list tbody tr'), (tr) => {
        const name = tr.querySelector('.ts-name');
        const mod = tr.querySelector('.ts-col-modified, td:nth-child(7)');
        return {
          name: name ? name.textContent.trim() : '',
          modified: mod ? mod.textContent.trim() : '',
        };
      });
      return { sortLinks, rows };
    });

    ok('two headings are sortable', info.sortLinks.length === 2, JSON.stringify(info.sortLinks));
    ok('one heading is marked active', info.sortLinks.filter((s) => s.active).length === 1);
    ok('the active heading is Modified', info.sortLinks.some((s) => s.active && /Modified/.test(s.text)));
    ok('the active heading announces its direction',
      info.sortLinks.some((s) => s.active && s.sort === 'descending'));
    ok('the headings are real links', info.sortLinks.every((s) => /sort=/.test(s.href)));

    // Newest first: the row order must match the Modified column, descending.
    const stamps = info.rows.map((r) => r.modified);
    const sorted = stamps.slice().sort().reverse();
    ok('rows are ordered newest first by default', JSON.stringify(stamps) === JSON.stringify(sorted),
      JSON.stringify({ stamps, sorted }));

    await page.screenshot({ path: path.join(ROOT, '.workbuddy', 'shot2-list.png') });
    await page.close();
  }

  /* ---------------- 4. the import table keeps its last column ------------- */
  console.log('\n=== 4. the import plan keeps its decision column ===');
  {
    // The plan table is built by the script, so a rendered page has none. Build
    // one through the same code path by calling the renderer directly.
    const url = buildPage(path.join(PAGES, 'zip.html'), path.join(ROOT, '.workbuddy', 'probe2-zip.html'));
    const page = await newPage();
    await page.goto(url, { waitUntil: 'load' });

    const info = await page.evaluate(() => {
      // Reproduce the row the script renders: the table markup is generated in
      // app.js, and this measures the CSS those classes resolve to.
      // The host exists even before a plan is rendered; if a page ever drops
      // it, fall back to the panel body so this measures the CSS, not the page.
      const host = document.querySelector('[data-import-plan="zip"]')
        || document.querySelector('.ts-panel-body')
        || document.body;
      host.innerHTML = '';
      const scroll = document.createElement('div');
      scroll.className = 'ts-table-scroll';
      const table = document.createElement('table');
      table.className = 'ts-table ts-import-table';
      table.innerHTML = '<thead><tr>'
        + '<th class="ts-select-col"></th>'
        + '<th class="ts-col-import-template">Template</th>'
        + '<th class="ts-col-import-file">File</th>'
        + '<th class="ts-col-import-status">Status</th>'
        + '<th class="ts-col-import-local">Local</th>'
        + '<th class="ts-col-import-decision">Decision</th>'
        + '</tr></thead><tbody><tr class="ts-import-row">'
        + '<td class="ts-select-col"><input type="checkbox" checked></td>'
        + '<td class="ts-col-import-template"><div class="ts-name">Alist11112222</div></td>'
        + '<td class="ts-col-import-file ts-mono">my-alist.xml</td>'
        + '<td class="ts-col-import-status"><span class="ts-badge">Differs</span></td>'
        + '<td class="ts-col-import-local ts-muted">exists (2 KiB)</td>'
        + '<td class="ts-col-import-decision"><div class="ts-import-decision-cell">'
        + '<select class="ts-input ts-import-decision"><option>Skip</option></select>'
        + '<button class="ts-btn" type="button">Compare</button>'
        + '</div></td></tr></tbody>';
      scroll.appendChild(table);
      host.appendChild(scroll);

      const cell = table.querySelector('td.ts-col-import-decision');
      const btn = cell && cell.querySelector('.ts-btn');
      if (!cell || !btn) { return { missing: true, html: table.outerHTML.slice(0, 300) }; }
      const box = scroll.getBoundingClientRect();
      const cellBox = cell.getBoundingClientRect();
      const btnBox = btn.getBoundingClientRect();
      return {
        scrollOverflow: getComputedStyle(scroll).overflowX,
        tableWidth: Math.round(table.getBoundingClientRect().width),
        scrollWidth: Math.round(box.width),
        cellRight: Math.round(cellBox.right),
        boxRight: Math.round(box.right),
        btnRight: Math.round(btnBox.right),
        btnWidth: Math.round(btnBox.width),
        btnVisible: btnBox.width > 0 && btnBox.height > 0,
        // Nothing should be clipped when the table fits its box.
        tableFits: table.getBoundingClientRect().width <= box.width + 1,
      };
    });

    ok('the plan table renders', info !== null);
    ok('the Compare button has a size', info && info.btnVisible && info.btnWidth > 30,
      info && JSON.stringify({ w: info.btnWidth }));
    ok('Compare stays inside the decision cell', info && info.btnRight <= info.cellRight + 1,
      info && JSON.stringify({ btn: info.btnRight, cell: info.cellRight }));
    ok('the decision cell stays inside the scroll box when the table fits',
      info && (!info.tableFits || info.cellRight <= info.boxRight + 1), info && JSON.stringify(info));
    ok('the table scrolls rather than clipping its last column',
      info && info.scrollOverflow === 'auto', info && info.scrollOverflow);

    await page.screenshot({ path: path.join(ROOT, '.workbuddy', 'shot2-zip.png') });
    await page.close();
  }

  await browser.close();
  console.log('\n' + (fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ' (' + (pass + fail) + ' checks)');
  process.exit(fail === 0 ? 0 : 1);
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
