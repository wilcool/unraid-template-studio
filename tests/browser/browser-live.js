/*
 * Browser acceptance run against the LIVE device, not a captured page.
 *
 * The captured-page probe proves the CSS and the markup. It cannot prove the
 * JavaScript: `analyseZip` reads the file with FileReader, base64-encodes it and
 * posts it, and none of that runs on a file:// copy with no API behind it.
 *
 * So this drives the real WebGUI over http with a real session cookie, uploads
 * a real archive through the real file input, and waits for the real plan table.
 * It never presses Import, so no template is written: the write path is covered
 * by ts-import-http.sh, and repeating it here in a browser would only add a
 * second way to leave a file behind.
 *
 * Usage: node browser-live.js
 *   Requires a selftest zip at .workbuddy/tools/fixture.zip (built below).
 */
'use strict';

const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ORIGIN = 'http://192.168.2.6';
const COOKIE_NAME = 'unraid_b332540ec691cab839bff5870721d006';
const COOKIE_VALUE = process.env.TS_SID || '';
const SHOTS = path.join(__dirname, '..');

let pass = 0;
let fail = 0;

function ok(label, cond, detail) {
  if (cond) { pass++; console.log('PASS  ' + label); }
  else { fail++; console.log('FAIL  ' + label + (detail !== undefined ? '  <' + detail + '>' : '')); }
}

(async () => {
  if (!COOKIE_VALUE) {
    console.error('ABORT: set TS_SID to a live session id');
    process.exit(2);
  }

  const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: 'new',
    args: ['--no-sandbox', '--disable-dev-shm-usage'],
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 1280, height: 1000 });

  const network = [];
  page.on('request', (r) => network.push(r.method() + ' ' + r.url().split('?')[0]));
  // Unraid's own WebGUI scripts log a permissions-policy warning about
  // `unload` on every page it renders. It is not the plugin's, has no effect on
  // behaviour, and filtering it here keeps this check able to fail for a real
  // reason. Everything else still counts.
  const SHELL_NOISE = /Permissions policy violation/i;
  const consoleErrors = [];
  page.on('console', (m) => {
    if (m.type() === 'error' && !SHELL_NOISE.test(m.text())) { consoleErrors.push(m.text()); }
  });
  page.on('pageerror', (e) => {
    if (!SHELL_NOISE.test(e.message)) { consoleErrors.push('PAGEERROR ' + e.message); }
  });

  await browser.setCookie({ name: COOKIE_NAME, value: COOKIE_VALUE, domain: '192.168.2.6', path: '/' });

  console.log('=== 1. the chooser, on the device ===');
  await page.goto(ORIGIN + '/Tools/TemplateStudio?view=new', { waitUntil: 'networkidle2', timeout: 60000 });
  const chooser = await page.evaluate(() => {
    const g = document.querySelector('.ts-mode-grid');
    if (!g) { return null; }
    const cards = Array.prototype.map.call(g.querySelectorAll('.ts-mode-card'), (c) => {
      const r = c.getBoundingClientRect();
      return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height), text: c.textContent.trim().slice(0, 40) };
    });
    return {
      cards,
      gridLeft: Math.round(g.getBoundingClientRect().x),
      gridWidth: Math.round(g.getBoundingClientRect().width),
      rows: new Set(cards.map((c) => c.y)).size,
      titles: Array.prototype.map.call(g.querySelectorAll('.ts-mode-title'), (t) => t.textContent.trim()),
      pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    };
  });
  ok('the live chooser renders five cards', chooser && chooser.cards.length === 5, chooser && chooser.cards.length);
  ok('they fit on one row inside the panel', chooser && chooser.rows === 1, chooser && chooser.rows);
  ok('none overflows the grid', chooser && chooser.cards.every((c) => c.x + c.w <= chooser.gridLeft + chooser.gridWidth + 1),
    chooser && JSON.stringify({ right: chooser.gridLeft + chooser.gridWidth, last: chooser.cards[4].x + chooser.cards[4].w }));
  ok('the page does not scroll sideways', chooser && chooser.pageOverflow === false);
  ok('the nav is back to three items', await page.evaluate(() => document.querySelectorAll('.ts-nav a').length === 3));
  const navText = await page.evaluate(() => Array.prototype.map.call(document.querySelectorAll('.ts-nav a'), (a) => a.textContent.trim()).join('|'));
  ok('no Share or Repository entry survives in the nav', !/Share|Repositor/i.test(navText), navText);
  await page.screenshot({ path: path.join(SHOTS, 'live-chooser.png') });

  console.log('\n=== 2. a card is a real link ===');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 60000 }),
    page.click('.ts-mode-card:nth-child(3)'),
  ]);
  const zipUrl = page.url();
  ok('the ZIP card navigates to its own mode', /view=new/.test(zipUrl) && /mode=zip/.test(zipUrl), zipUrl);
  const back = await page.evaluate(() => {
    const a = document.querySelector('.ts-breadcrumb a');
    return a ? { text: a.textContent.trim(), href: a.getAttribute('href') } : null;
  });
  ok('the panel offers a back link to the chooser', back && back.href === '/Tools/TemplateStudio?view=new', back && JSON.stringify(back));

  console.log('\n=== 3. Analyse, driven through the real file input ===');
  const fixture = path.join(__dirname, 'fixture.zip');
  if (!fs.existsSync(fixture)) {
    console.log('SKIP  no fixture.zip; build one first');
  } else {
    network.length = 0;
    const input = await page.$('#ts-zip-file');
    ok('the ZIP file input exists', input !== null);
    await input.uploadFile(fixture);

    await page.click('[data-action="zip-analyse"]');
    // The plan arrives by fetch; wait for the row it must produce.
    await page.waitForFunction(() => document.querySelector('[data-import-row]') !== null, { timeout: 30000 });

    const plan = await page.evaluate(() => {
      // data-import-row is the filename (the identity of the entry);
      // data-import-name is the template's <Name>, lowercased, and exists only
      // so the filter box can match what the user reads on screen.
      const rows = Array.prototype.map.call(document.querySelectorAll('[data-import-row]'), (r) => ({
        name: r.getAttribute('data-import-row'),
        search: r.getAttribute('data-import-name'),
        text: r.textContent.replace(/\s+/g, ' ').trim().slice(0, 120),
      }));
      const imp = document.querySelector('[data-action="zip-import"]');
      return {
        rows,
        importVisible: imp ? imp.getBoundingClientRect().height > 0 : false,
        summary: (document.querySelector('[data-import-plan="zip"]') || {}).textContent || '',
      };
    });
    ok('the plan lists the archive entry', plan.rows.length === 1, plan.rows.length);
    ok('the row names the file', plan.rows[0].name === 'ts-live-probe.xml', plan.rows[0] && plan.rows[0].name);
    ok('the row carries the template name for filtering', plan.rows[0].search === 'live-probe', plan.rows[0] && plan.rows[0].search);
    ok('the row states the verdict', /new|existing|identical|conflict/i.test(plan.rows[0].text), plan.rows[0] && plan.rows[0].text);
    ok('Import becomes available once a plan exists', plan.importVisible === true);
    ok('the plan went over the wire to api.php', network.some((r) => r.includes('api.php')), network.join(','));

    const filter = await page.evaluate(() => {
      const box = document.querySelector('[data-import-search]');
      const r = box.getBoundingClientRect();
      return {
        width: Math.round(r.width),
        height: Math.round(r.height),
        label: box.getAttribute('aria-label') || '',
        placeholder: box.getAttribute('placeholder') || '',
      };
    });
    // Measured: with the wrapper unsized this field rendered 84px wide next to
    // "Select all importable" and carried no hint at all.
    ok('the filter box is wide enough to type in', filter.width >= 180, filter.width);
    ok('the filter box has a visible hint', filter.placeholder !== '', JSON.stringify(filter.placeholder));
    ok('the filter box is described for screen readers', filter.label !== '', filter.label);

    // The filter must actually hide rows, and must match the filename too.
    await page.type('[data-import-search]', 'zzz-no-such-template');
    const hiddenNone = await page.evaluate(() =>
      Array.prototype.filter.call(document.querySelectorAll('[data-import-row]'), (r) => r.hidden).length);
    ok('a non-matching filter hides every row', hiddenNone === 1, hiddenNone);

    await page.evaluate(() => {
      const box = document.querySelector('[data-import-search]');
      box.value = '';
      box.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await page.type('[data-import-search]', 'ts-live-probe');
    const shownByFile = await page.evaluate(() =>
      Array.prototype.filter.call(document.querySelectorAll('[data-import-row]'), (r) => !r.hidden).length);
    ok('filtering by the filename keeps the row', shownByFile === 1, shownByFile);

    await page.screenshot({ path: path.join(SHOTS, 'live-zip-filter.png') });

    // The WebGUI shell makes its own POST /graphql calls; counting those as
    // "the plugin sent two requests" would be a measurement artefact.
    const posts = network.filter((r) => r.indexOf('POST') === 0 && r.includes('api.php'));
    ok('exactly one analysis request was sent', posts.length === 1, posts.join(','));
    ok('nothing was written: no import request went out', !network.some((r) => r.includes('zip-import')), network.join(','));

    await page.screenshot({ path: path.join(SHOTS, 'live-zip-plan.png'), fullPage: true });
  }

  console.log('\n=== 4. Create Manually is usable, not just rendered ===');
  await page.goto(ORIGIN + '/Tools/TemplateStudio?view=new&mode=manual', { waitUntil: 'networkidle2', timeout: 60000 });
  const manual = await page.evaluate(() => {
    const f = document.getElementById('ts-new');
    return {
      form: f !== null,
      filename: !!document.getElementById('ts-filename'),
      fields: f ? f.querySelectorAll('[data-container="Name"]').length : 0,
      source: !!document.getElementById('ts-new-xml'),
      create: !!f && !!f.querySelector('[data-action="create"]'),
      nested: f ? Array.prototype.some.call(f.querySelectorAll('form'), (x) => x.querySelector('form') !== null) : null,
      buttons: Array.prototype.map.call(f ? f.querySelectorAll('[data-action]') : [], (b) => b.getAttribute('data-action')),
    };
  });
  ok('the manual page carries the editor form', manual.form === true);
  ok('with a filename input', manual.filename === true);
  ok('and the container field panel', manual.fields > 0, manual.fields);
  ok('and the source editor', manual.source === true);
  ok('and a Create button', manual.create === true);
  ok('without nesting one form in another', manual.nested === false);
  ok('the panel does not offer its own Apply', !manual.buttons.includes('apply'), manual.buttons.join(','));

  // Typing into a field and previewing must produce XML without writing.
  network.length = 0;
  await page.evaluate(() => {
    const el = document.querySelector('[data-container="Name"]');
    el.value = 'live-probe-name';
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
    document.getElementById('ts-filename').value = 'ts-live-preview.xml';
  });
  await page.click('[data-action="create-preview"]');
  await page.waitForResponse((r) => r.url().includes('create-preview'), { timeout: 30000 }).catch(() => null);

  const preview = await page.evaluate(() => {
    const flash = document.getElementById('ts-flash-editor');
    const dlg = document.getElementById('ts-diff-dialog') || document.getElementById('ts-dialog');
    return {
      flash: flash ? flash.textContent.trim() : '',
      dialogOpen: dlg ? (dlg.open === true || dlg.hasAttribute('open')) : false,
      body: document.body.innerText.includes('live-probe-name'),
    };
  });
  ok('Preview XML reports a result', preview.flash !== '' || preview.dialogOpen === true,
    preview.flash + ' open=' + preview.dialogOpen);
  ok('the previewed name reached the server and came back', preview.body === true);
  ok('Preview wrote nothing to flash', !network.some((r) => r.indexOf('POST') === 0 && /(^|\s)create$/.test(r.split('?')[0])),
    network.filter((r) => r.indexOf('POST') === 0).join(','));

  await page.screenshot({ path: path.join(SHOTS, 'live-manual.png'), fullPage: true });

  console.log('\n=== 5. no script errors on the pages exercised ===');
  ok('no console error or page error was raised', consoleErrors.length === 0, consoleErrors.slice(0, 3).join(' | '));

  await browser.close();
  console.log('\n=== summary ===');
  console.log('PASS=' + pass + ' FAIL=' + fail);
  process.exit(fail === 0 ? 0 : 1);
})().catch((e) => { console.error('ABORT: ' + e.stack); process.exit(2); });
