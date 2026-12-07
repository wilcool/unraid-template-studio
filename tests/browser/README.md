# Browser checks

Two scripts, because they answer different questions and one cannot replace the
other.

## `build-page.js` then `probe.js` — layout and markup

The full WebGUI document cannot be loaded headlessly: Unraid's own bundle scripts
terminate the renderer. So the plugin's `#ts-app` fragment is extracted from a
real authenticated `GET`, re-linked to the device's own `app.css`/`app.js` and
`black.css`, and measured in Chrome. This is what answers "is the chooser one
row of five cards", "is a `hidden` button really invisible", "does the create
form nest a form inside a form".

``` bash
# 1. capture the pages on the device (see DEVICE_TEST_7.4.1.md for the session
#    and Host rules — both matter, and getting them wrong looks like a product
#    failure rather than a harness failure)
#     ?view=new&mode={compose,xml,zip,git,manual} and ?view=list

# 2. place them under .workbuddy/pages/ and the downloaded assets under
#    .workbuddy/site/, then:
node tests/browser/build-page.js pages/zip.html probe-zip.html
node tests/browser/probe.js
```

`build-page.js` expects the working directory layout that
`docs/DEVICE_TEST_7.4.1.md` describes: `../site/styles/…`,
`../site/plugins/template-studio/assets/…`. Nothing under `.workbuddy/` is
committed.

## `browser-live.js` — the JavaScript

A captured page with no API behind it cannot prove the script works. This one
drives the **live** device over http with a real session cookie, uploads a real
archive through the real file input, clicks Analyse, and asserts the plan table
appeared, that exactly one request reached `api.php`, and that **no import
request was sent**. It also runs Preview XML on the Create page and checks the
typed value came back.

``` bash
TS_SID=<session id> node tests/browser/browser-live.js
```

It never presses Import, so it writes nothing. The write path belongs to
`tests/dev-harness/ts-import-http.sh`, and duplicating it here would only add a
second way to leave a file behind on flash.

## Why these are not in `tests/run.php`

They need a live Unraid box, a browser, and — for the live run — a session. The
offline suite must stay runnable on a laptop with no device and no network, so
the assertions that would need those are stated here and in
`tests/suites/phase4ui.php` in the form the offline run *can* check (the CSS
selector, the script call, the markup contract).

## Known noise

Unraid's shell logs `Permissions policy violation: unload is not allowed` on
every page it renders. It is not the plugin's and has no behavioural effect;
`browser-live.js` filters exactly that string so the check can still fail for a
real reason.

## `live-uipolish.js` — the five UI changes, on the box

Covers the round that removed "Apply fields", made the field panel a view of the
document, added sortable headings, unified every XML display and fixed the ZIP
plan's Decision column. It reports 67 checks and needs a live session.

``` bash
# 1. build and install the fixtures ON THE DEVICE
php -d auto_prepend_file= tests/dev-harness/make-live-fixtures.php

# 2. copy the conflict archive back (the new-row one is optional)
scp root@<server>:/tmp/ts-live-conflict.zip tests/browser/

# 3. run it
TS_SID=<session id> node tests/browser/live-uipolish.js
```

`make-live-fixtures.php` writes `ts-live-longline.xml` into the user root (its
longest Config line is 494 characters, which is what the horizontal-scroll check
measures) and two archives. Nothing is committed: the line length is part of the assertion, so a
committed template would drift the moment someone reformatted it, and the
repository tracks no binaries beyond the plugin icon. The script refuses to run
outside an Unraid template root, so point `TS_USER_ROOT` at a copy if you are
not on the box.

The **conflict** archive is the important one. A Compare button is rendered only
for a row whose file already exists with different contents, so an all-new
archive renders the select alone — and the defect this round fixed ("the
rightmost button is cut out and does nothing") is in that button. The harness
therefore reads the row's default decision and the button geometry on the
conflict plan, and uses the new-row archive only for the write path.

Remove the fixtures when done: `rm /boot/config/plugins/dockerMan/templates-user/ts-live-*.xml`.

Two things the script is careful about, because both produced false failures:

- **It writes a fresh value on every run.** Writing a value the file already
  holds is not an edit — `setValue` returns early when the document would not
  change — so a fixed string made the "unsaved" check fail on the second run,
  which is the opposite of the defect it is looking for.
- **It reads the badge by waiting, not by sampling.** The dirty state arrives
  with the coalesced `fields-sync` request (~220 ms), not on the keystroke.

The harness leaves `ts-live-longline.xml` in place (it is the fixture, and the
import replaces that same file), which the cleanup line above removes.
