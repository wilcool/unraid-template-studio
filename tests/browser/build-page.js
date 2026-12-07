/*
 * Turn a captured Unraid page into something a local Chrome can open.
 *
 * The full WebGUI document cannot run headlessly: its own bundle scripts
 * (dynamix.js and the Vue components) tear down the renderer before a probe can
 * read the DOM. What this does instead is keep the #ts-app fragment and the
 * real stylesheets, drop the scripts that need the live WebGUI, and point the
 * asset URLs at the downloaded copies. The result is the plugin's own markup
 * rendered with the plugin's own CSS under black.css — which is what the layout
 * questions are actually about.
 *
 * Usage: node build-page.js <captured.html> <out.html> [inject.js]
 */
'use strict';

const fs = require('fs');
const path = require('path');

const [, , src, out, inject] = process.argv;

let html = fs.readFileSync(src, 'utf8');

// 1. Pull out the #ts-app element and nothing else from the WebGUI body.
const start = html.indexOf('<div id="ts-app"');
if (start === -1) {
  throw new Error('no #ts-app in ' + src);
}
// The plugin's own markup is balanced against this closing </div> at column 0.
let depth = 0;
let i = start;
let end = -1;
const tagRe = /<(\/?)div\b[^>]*?(\/?)>/g;
tagRe.lastIndex = start;
let m;
while ((m = tagRe.exec(html)) !== null) {
  if (m[2] === '/') { continue; }         // self-closing
  if (m[1] === '/') { depth--; } else { depth++; }
  if (depth === 0) { end = m.index + m[0].length; break; }
}
if (end === -1) {
  throw new Error('unbalanced #ts-app in ' + src);
}
const app = html.slice(start, end);

// 2. Collect the stylesheets the page actually declared, in order.
const sheets = [];
const linkRe = /<link[^>]*rel="stylesheet"[^>]*href="([^"]+)"[^>]*>/g;
let l;
while ((l = linkRe.exec(html)) !== null) {
  const href = l[1];
  let local = null;
  if (href.startsWith('/plugins/template-studio/assets/')) {
    local = 'plugins/template-studio/assets/' + href.slice('/plugins/template-studio/assets/'.length).replace(/\?.*$/, '');
  } else if (href.startsWith('/webGui/styles/')) {
    local = 'styles/' + href.slice('/webGui/styles/'.length).replace(/^themes\//, '').replace(/\?.*$/, '');
  }
  if (local !== null && fs.existsSync(path.join(__dirname, '..', 'site', local))) {
    sheets.push(local);
  }
}

const scripts = ['plugins/template-studio/assets/js/app.js'];
const injected = inject ? fs.readFileSync(inject, 'utf8') : '';

const page = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Template Studio — layout probe</title>
${sheets.map((s) => `<link rel="stylesheet" href="site/${s}">`).join('\n')}
<style>
  /* The WebGUI supplies a page frame; reproduce only its box so the plugin's
     own .ts container is measured at the width it gets on the device. */
  html, body { margin: 0; padding: 0; background: #1d1d1d; }
  #displaybox { width: 100%; }
  #displaybox > .content { padding: 0; }
  #probe-frame { width: 1180px; margin: 0 auto; }
</style>
</head>
<body>
<div id="displaybox"><div class="content"><div id="probe-frame">
${app}
</div></div></div>
${scripts.map((s) => `<script src="site/${s}"></script>`).join('\n')}
<script>
${injected}
</script>
</body>
</html>
`;

fs.writeFileSync(out, page);
console.log('wrote ' + out + ' (' + page.length + ' bytes, ' + sheets.length + ' sheets)');
