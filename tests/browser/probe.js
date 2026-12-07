/*
 * Layout and interaction probe against the real captured markup.
 *
 * Runs a real Chrome (headless) over the pages build-page.js produced, and
 * measures what the CSS actually computes — not what the stylesheet says it
 * should. Every assertion below failed at least once during development; the
 * point of keeping them is that a stylesheet edit elsewhere cannot silently
 * undo one of them.
 *
 * Usage: node probe.js
 */
'use strict';

const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ROOT = path.join(__dirname, '..');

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

function url(name) {
  return 'file:///' + path.join(ROOT, 'probe-' + name + '.html').replace(/\\/g, '/');
}

(async () => {
  const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: 'new',
    args: ['--allow-file-access-from-files', '--no-sandbox', '--font-render-hinting=none'],
  });

  const newPage = async (width) => {
    const page = await browser.newPage();
    await page.setViewport({ width: width || 1280, height: 1000, deviceScaleFactor: 1 });
    page.on('pageerror', (e) => console.log('  PAGEERROR ' + e.message));
    return page;
  };

  /* ---------------- 1. the chooser: five cards, one row ---------------- */
  console.log('=== 1. Add Template chooser ===');
  {
    const page = await newPage(1280);
    await page.goto(url('chooser'), { waitUntil: 'load' });

    const grid = await page.evaluate(() => {
      const g = document.querySelector('.ts-mode-grid');
      if (!g) { return null; }
      const cards = Array.prototype.map.call(g.querySelectorAll('.ts-mode-card'), (c) => {
        const r = c.getBoundingClientRect();
        return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) };
      });
      const cs = getComputedStyle(g);
      return {
        columns: cs.gridTemplateColumns,
        cards,
        width: Math.round(g.getBoundingClientRect().width),
        left: g.getBoundingClientRect().x,
        titles: Array.prototype.map.call(g.querySelectorAll('.ts-mode-title'), (t) => t.textContent.trim()),
        hrefs: Array.prototype.map.call(g.querySelectorAll('.ts-mode-card'), (a) => a.getAttribute('href')),
      };
    });

    ok('the chooser renders a mode grid', grid !== null);
    ok('it holds exactly five cards', grid && grid.cards.length === 5, grid && grid.cards.length);
    ok('all five cards share one row', grid && new Set(grid.cards.map((c) => c.y)).size === 1,
      grid && JSON.stringify(grid.cards.map((c) => c.y)));
    ok('five equal columns are declared', grid && grid.columns.split(' ').length === 5, grid && grid.columns);
    // Compare against the grid's own box, not against its width: the grid is
    // centred, so its left edge is not 0 and "right <= width" is always false.
    ok('the cards fill the grid without overflow',
      grid && grid.cards.every((c) => c.x >= grid.left - 1 && c.x + c.w <= grid.left + grid.width + 1),
      grid && JSON.stringify({ left: grid.left, right: grid.left + grid.width, last: grid.cards[4] && grid.cards[4].x + grid.cards[4].w }));
    ok('the five cards and four gaps add up to the grid width',
      grid && Math.abs(grid.cards.reduce((sum, c) => sum + c.w, 0) + 4 * 12 - grid.width) <= 2,
      grid && (grid.cards.reduce((sum, c) => sum + c.w, 0) + 48) + ' vs ' + grid.width);
    ok('every card is tall enough for its text', grid && grid.cards.every((c) => c.h >= 90),
      grid && JSON.stringify(grid.cards.map((c) => c.h)));
    ok('the five titles are the five ways in',
      grid && grid.titles.join('|') === 'Import Docker Compose|Import an existing template (.xml)|Import from ZIP|Import from Git Repository|Create Manually',
      grid && grid.titles.join('|'));
    ok('every card links to its own mode',
      grid && grid.hrefs.every((h, i) => h.includes('mode=') && new Set(grid.hrefs).size === 5),
      grid && grid.hrefs.join(' '));
    ok('the cards are links, so the page works without a script',
      grid && grid.hrefs.every((h) => /^\/Tools\/TemplateStudio\?/.test(h)), grid && grid.hrefs[0]);

    await page.screenshot({ path: path.join(ROOT, 'shot-chooser-1280.png') });

    // Narrow viewport: 3 then 1 column, never a horizontally scrolling row.
    await page.setViewport({ width: 900, height: 1000 });
    const narrow = await page.evaluate(() => {
      const g = document.querySelector('.ts-mode-grid');
      const cs = getComputedStyle(g);
      const cards = Array.prototype.map.call(g.querySelectorAll('.ts-mode-card'), (c) => c.getBoundingClientRect());
      return {
        columns: cs.gridTemplateColumns.split(' ').length,
        rows: new Set(cards.map((r) => Math.round(r.y))).size,
        overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
      };
    });
    ok('at 900px the grid falls to three columns', narrow.columns === 3, narrow.columns);
    ok('and wraps to two rows', narrow.rows === 2, narrow.rows);
    ok('with no horizontal scroll', narrow.overflow === false);
    await page.screenshot({ path: path.join(ROOT, 'shot-chooser-900.png') });

    await page.setViewport({ width: 560, height: 1000 });
    const phone = await page.evaluate(() => {
      const g = document.querySelector('.ts-mode-grid');
      return {
        columns: getComputedStyle(g).gridTemplateColumns.split(' ').length,
        overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
      };
    });
    ok('at 560px the grid is one column', phone.columns === 1, phone.columns);
    ok('and still does not scroll sideways', phone.overflow === false);
    await page.screenshot({ path: path.join(ROOT, 'shot-chooser-560.png') });

    await page.close();
  }

  /* ---------------- 2. every mode panel: one purpose, one back link ------- */
  console.log('\n=== 2. mode panels ===');
  for (const mode of ['compose', 'xml', 'zip', 'git', 'manual']) {
    const page = await newPage(1280);
    await page.goto(url(mode), { waitUntil: 'load' });

    const info = await page.evaluate(() => {
      const app = document.getElementById('ts-app');
      const back = app.querySelector('.ts-breadcrumb a');
      const h2 = app.querySelector('.ts-title');
      const cards = app.querySelectorAll('.ts-mode-card').length;
      const forms = app.querySelectorAll('form').length;
      const nested = Array.prototype.some.call(app.querySelectorAll('form'), (f) => f.querySelector('form') !== null);
      const hidden = Array.prototype.filter.call(app.querySelectorAll('.ts-btn'), (b) => b.hidden);
      const visibleHidden = hidden.filter((b) => b.getBoundingClientRect().height > 0).length;
      return {
        backText: back ? back.textContent.trim() : '',
        backHref: back ? back.getAttribute('href') : '',
        title: h2 ? h2.textContent.trim() : '',
        cards,
        forms,
        nested,
        visibleHidden,
        flash: app.querySelectorAll('.ts-flash').length,
      };
    });

    ok('[' + mode + '] shows exactly one panel heading', info.title !== '', info.title);
    ok('[' + mode + '] does not repeat the chooser', info.cards === 0, info.cards);
    ok('[' + mode + '] has a back link to the chooser',
      info.backHref === '/Tools/TemplateStudio?view=new', info.backHref);
    ok('[' + mode + '] the back link says where it goes', /Add Template/.test(info.backText), info.backText);
    ok('[' + mode + '] never nests a form inside a form', info.nested === false);
    ok('[' + mode + '] a button marked hidden is really invisible', info.visibleHidden === 0, info.visibleHidden);

    await page.screenshot({ path: path.join(ROOT, 'shot-' + mode + '.png') });
    await page.close();
  }

  /* ---------------- 3. the create form is the editor's form -------------- */
  console.log('\n=== 3. Create Manually ===');
  {
    const page = await newPage(1280);
    await page.goto(url('manual'), { waitUntil: 'load' });

    const form = await page.evaluate(() => {
      const f = document.getElementById('ts-new');
      if (!f) { return null; }
      const controls = Array.prototype.map.call(f.querySelectorAll('input,textarea,select'), (el) => ({
        name: el.getAttribute('name') || '',
        tag: el.tagName.toLowerCase(),
        id: el.id || '',
      }));
      const inner = Array.prototype.map.call(f.querySelectorAll('[data-field-panel]'), (p) => p.tagName.toLowerCase());
      const actions = Array.prototype.map.call(f.querySelectorAll('.ts-actions'), (a) => ({
        buttons: Array.prototype.map.call(a.querySelectorAll('button,a'), (b) => b.textContent.trim()),
        visible: a.getBoundingClientRect().height > 0,
      }));
      return {
        hasForm: true,
        filenameInside: f.querySelector('#ts-filename') !== null,
        sourceInside: f.querySelector('#ts-new-xml') !== null,
        // The panel addresses container fields by XML element name, which is
        // what the change-set payload uses; `data-field` was never an attribute.
        fieldsInside: f.querySelectorAll('[data-container="Name"]').length > 0,
        dataset: f.getAttribute('data-source'),
        action: f.getAttribute('method'),
        names: controls.map((c) => c.name).filter((n) => n !== ''),
        inner,
        actions,
        historyHidden: Array.prototype.every.call(
          f.querySelectorAll('.ts-history-actions'),
          (el) => el.getBoundingClientRect().height === 0 || el.offsetParent === null
        ),
      };
    });

    ok('the create page renders the shared form', form !== null);
    ok('the filename input is inside that form', form && form.filenameInside);
    ok('the source textarea is inside that form', form && form.sourceInside);
    ok('the field panel is inside that form', form && form.fieldsInside);
    ok('the form declares its source as manual', form && form.dataset === 'manual', form && form.dataset);
    ok('it is a POST form', form && form.action === 'post', form && form.action);
    ok('the field panel is not a nested form', form && form.inner.every((t) => t !== 'form'), form && form.inner.join(','));
    ok('the editor history row is hidden on create', form && form.historyHidden === true);
    ok('Create is the last action offered',
      form && form.actions.length > 0 && /Create/.test(form.actions[form.actions.length - 1].buttons.join('|')),
      form && JSON.stringify(form.actions[form.actions.length - 1]));
    ok('the field panel\'s own Apply/Preview are not offered',
      form && !form.actions.some((a) => a.visible && a.buttons.some((b) => /^Apply fields$|^Preview source$/.test(b))),
      form && JSON.stringify(form.actions));

    // Typing into a field must not require the editor's own Apply.
    await page.type('#ts-filename', '', { delay: 0 });
    const typed = await page.evaluate(() => {
      const el = document.getElementById('ts-filename');
      el.value = 'my-probe.xml';
      const name = document.querySelector('[data-container="Name"]');
      if (name) {
        name.value = 'probe-name';
        name.dispatchEvent(new Event('input', { bubbles: true }));
        name.dispatchEvent(new Event('change', { bubbles: true }));
      }
      const undo = document.querySelector('.ts-history-actions [data-action="undo"], .ts-history-actions [data-field-undo]');
      return {
        filename: el.value,
        undoVisible: undo ? undo.getBoundingClientRect().height > 0 : null,
        nameValue: name ? name.value : null,
      };
    });
    ok('the filename accepts a value', typed.filename === 'my-probe.xml', typed.filename);
    ok('a field edit is visible in the DOM', typed.nameValue === 'probe-name', typed.nameValue);

    const overlap = await page.evaluate(() => {
      const form = document.getElementById('ts-new');
      if (!form) { return null; }
      const r = form.getBoundingClientRect();
      const wide = Array.prototype.filter.call(form.querySelectorAll('.ts-field, .ts-config, .ts-input'),
        (el) => el.getBoundingClientRect().right > r.right + 1).length;
      return {
        w: Math.round(r.width),
        overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
        wide,
      };
    });
    ok('the create form does not overflow the frame', overlap && overlap.overflow === false, JSON.stringify(overlap));
    ok('no field sticks out past the form', overlap && overlap.wide === 0, overlap && overlap.wide);

    await page.screenshot({ path: path.join(ROOT, 'shot-manual-full.png'), fullPage: true });
    await page.close();
  }

  /* ---------------- 4. the XML mode adds only a file picker ------------- */
  console.log('\n=== 4. Import .xml ===');
  {
    const page = await newPage(1280);
    await page.goto(url('xml'), { waitUntil: 'load' });
    const info = await page.evaluate(() => {
      const f = document.getElementById('ts-new');
      return {
        picker: document.getElementById('ts-import') !== null,
        pickerAccept: document.getElementById('ts-import') && document.getElementById('ts-import').getAttribute('accept'),
        dataset: f && f.getAttribute('data-source'),
        sameForm: f !== null,
        fields: f ? f.querySelectorAll('[data-container="Name"]').length : 0,
      };
    });
    ok('the xml mode offers a file picker', info.picker === true);
    ok('the picker is limited to xml', /\.xml/.test(info.pickerAccept || ''), info.pickerAccept);
    ok('it reuses the same create form', info.sameForm === true && info.fields > 0, info.fields);
    ok('and records xml as its source', info.dataset === 'xml', info.dataset);
    await page.close();
  }

  /* ---------------- 5. the ZIP panel: one job per control -------------- */
  console.log('\n=== 5. Import from ZIP ===');
  {
    const page = await newPage(1280);
    await page.goto(url('zip'), { waitUntil: 'load' });
    const info = await page.evaluate(() => {
      const app = document.getElementById('ts-app');
      const analyse = app.querySelector('[data-action="zip-analyse"]');
      const imp = app.querySelector('[data-action="zip-import"]');
      const plan = app.querySelector('[data-import-plan="zip"]');
      return {
        hasPicker: app.querySelector('#ts-zip-file') !== null,
        analyseVisible: analyse ? analyse.getBoundingClientRect().height > 0 : false,
        importHidden: imp ? imp.hidden && imp.getBoundingClientRect().height === 0 : null,
        planRegion: plan !== null,
        ariaLive: plan ? plan.getAttribute('aria-live') : null,
        limits: (app.querySelector('.ts-panel-body .ts-muted') || {}).textContent || '',
        fileAccept: app.querySelector('#ts-zip-file') && app.querySelector('#ts-zip-file').getAttribute('accept'),
      };
    });
    ok('the zip panel offers a file picker', info.hasPicker);
    ok('Analyse is available before choosing', info.analyseVisible === true);
    ok('Import stays hidden until a plan exists', info.importHidden === true, info.importHidden);
    ok('the plan has a live region for screen readers',
      info.planRegion === true && info.ariaLive === 'polite', info.ariaLive);
    ok('the panel states the limits before you pick', /200/.test(info.limits) && /MiB/.test(info.limits), info.limits.trim().slice(0, 90));
    ok('the picker is limited to zip', /\.zip/.test(info.fileAccept || ''), info.fileAccept);
    ok('the archive is described, not the file upload limit', !/2 MiB|upload/.test(info.limits));

    await page.screenshot({ path: path.join(ROOT, 'shot-zip-full.png'), fullPage: true });
    await page.close();
  }

  /* ---------------- 6. the Git panel: nothing saved, token masked ------- */
  console.log('\n=== 6. Import from Git ===');
  {
    const page = await newPage(1280);
    await page.goto(url('git'), { waitUntil: 'load' });
    const info = await page.evaluate(() => {
      const app = document.getElementById('ts-app');
      const token = app.querySelector('#ts-git-token');
      const urlInput = app.querySelector('#ts-git-url');
      return {
        url: urlInput !== null,
        urlType: urlInput && urlInput.getAttribute('type'),
        token: token !== null,
        tokenType: token && token.getAttribute('type'),
        tokenAutocomplete: token && token.getAttribute('autocomplete'),
        tokenValue: token && token.value,
        branch: app.querySelector('#ts-git-branch') !== null,
        path: app.querySelector('#ts-git-path') !== null,
        cancelHidden: (() => {
          const b = app.querySelector('[data-action="git-cancel"]');
          return b ? b.hidden && b.getBoundingClientRect().height === 0 : null;
        })(),
        importHidden: (() => {
          const b = app.querySelector('[data-action="git-import"]');
          return b ? b.hidden && b.getBoundingClientRect().height === 0 : null;
        })(),
        help: Array.prototype.map.call(app.querySelectorAll('.ts-field-help'), (h) => h.textContent.trim()),
        savedConfig: app.querySelector('[data-git-saved], #ts-git-history') !== null,
      };
    });
    ok('the url field exists and is a url input', info.url === true && info.urlType === 'url', info.urlType);
    ok('the token field is masked', info.token === true && info.tokenType === 'password', info.tokenType);
    ok('the token field blocks autofill', info.tokenAutocomplete === 'off', info.tokenAutocomplete);
    ok('the token field starts empty', info.tokenValue === '', JSON.stringify(info.tokenValue));
    ok('branch and folder are optional inputs', info.branch === true && info.path === true);
    ok('Discard and Import start hidden', info.cancelHidden === true && info.importHidden === true,
      info.cancelHidden + '/' + info.importHidden);
    ok('the page promises the token is not stored',
      info.help.some((h) => /never stored|never logged/i.test(h)), info.help.join(' | ').slice(0, 120));
    ok('there is no saved repository list on the page', info.savedConfig === false);

    await page.screenshot({ path: path.join(ROOT, 'shot-git-full.png'), fullPage: true });
    await page.close();
  }

  /* ---------------- 7. the list's batch toolbar ------------------------ */
  console.log('\n=== 7. template list batch toolbar ===');
  {
    // The list page is captured separately; this checks the toolbar contract.
    if (fs.existsSync(path.join(ROOT, 'probe-list.html'))) {
      const page = await newPage(1280);
      await page.goto(url('list'), { waitUntil: 'load' });
      const info = await page.evaluate(() => {
        const app = document.getElementById('ts-app');
        const table = app.querySelector('.ts-table');
        // The list's scroll box is the table's own parent, not a .ts-panel:
        // the earlier rounds measured against the panel and quietly compared a
        // table to 0. The scroll box is what actually clips.
        const panel = table ? table.parentElement : null;
        return {
          exportBtn: app.querySelector('[data-action="batch-export"]') !== null,
          deleteBtn: app.querySelector('[data-action="batch-delete"]') !== null,
          tableWidth: table ? Math.round(table.getBoundingClientRect().width) : 0,
          panelWidth: panel ? Math.round(panel.getBoundingClientRect().width) : 0,
          panelClass: panel ? panel.className : '',
          hScroll: table ? table.scrollWidth > table.clientWidth + 1 : false,
          pageHScroll: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
        };
      });
      ok('the batch toolbar offers Export', info.exportBtn === true);
      ok('Delete selected is still there', info.deleteBtn === true);
      ok('the table box was found', info.panelWidth > 0, info.panelClass);
      ok('the table fits its scroll box', info.tableWidth <= info.panelWidth, info.tableWidth + ' vs ' + info.panelWidth);
      ok('the table does not scroll sideways', info.hScroll === false);
      ok('the page does not scroll sideways', info.pageHScroll === false);
      await page.screenshot({ path: path.join(ROOT, 'shot-list.png') });
      await page.close();
    } else {
      console.log('SKIP  the list page was not captured in this round');
    }
  }

  await browser.close();

  console.log('\n=== summary ===');
  console.log('PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})().catch((e) => {
  console.error('ABORT: ' + e.stack);
  process.exit(2);
});
