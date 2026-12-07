# Community Applications screenshots

The images in [`../screenshots/`](../screenshots) are the four screenshots the
Community Applications listing shows for Template Studio. They live in this
repository — not in a CDN or an attachment upload — because
[`plugins/template-studio.xml`](../../plugins/template-studio.xml) references
them by GitHub Raw URL, and a listing whose images 404 renders as four empty
boxes in the CA card.

This file documents how to replace them. It does not repeat the plugin's
feature documentation; see the root [`README.md`](../../README.md) for that.

## The four screenshots

Order matters: `<Screenshot>` elements are shown in document order, and the
sequence follows the workflows a new user meets first.

| # | Filename | Feature shown |
| --- | --- | --- |
| 01 | `01-template-list.png` | **Template List** — dashboard counts, search and origin/status filters, the template table and its row actions |
| 02 | `02-template-editor.png` | **Template Editor** — metadata summary and the field editor for metadata plus Config entries |
| 03 | `03-template-add.png` | **Template Add** — the "Add Template" page and its five-way chooser |
| 04 | `04-template-create-manually.png` | **Template Create Manually** — the manual creation form (filename, fields, Config entries) |

## Authoring rules

- **No resizing.** Commit the capture exactly as the browser produced it: do not
  crop it and do not downscale it. CA scales the image to the card itself, so
  the file only has to be the real screen.
- **Formats:** PNG or JPG. PNG is preferred for interface captures — the flat
  backgrounds compress well and stay crisp.
- **Show the real interface.** A mock-up, a wireframe, or a screenshot of a
  design file is a false promise about what the plugin looks like. Capture the
  actual Unraid WebGUI with the plugin installed.
- **Hide sensitive data.** Passwords, API tokens, WebUI credentials, private IP
  addresses, and personal paths must be masked or replaced with the
  documentation placeholders (`http://[IP]:[PORT:8080]`) before the file is
  committed. Unraid's own screenshots in the WebGUI show `[IP]`/`[PORT:…]`
  placeholders for the same reason.
- **Keep the filenames unchanged when replacing an image.** The XML references
  these exact paths; renaming a file breaks the listing until the XML is edited
  and rebuilt. Replace the bytes, not the name.
- **Use a readable theme.** The current set was captured on the dark theme.
  Either theme is acceptable; consistency across the four is what matters.

## After replacing an image

The URLs point at `main`, so the new image appears once the release PR has
merged. Nothing in the plugin build depends on these files: `make-plg.sh`
embeds `plugin/source/` only, so a screenshot change needs no `.plg` rebuild —
but it does need the four paths above to keep resolving.
