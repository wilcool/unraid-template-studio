# XML Fixture Corpus

Test inputs for parser, serializer, validator and writer work (Phase 1+).
Per `docs/XML_SPEC.md` §9: no real credentials, tokens or private registry
credentials. All files are synthetic except `real-world/`, which is copied
verbatim from public template repositories and contains no secrets.

## Synthetic fixtures

| File | Purpose |
| --- | --- |
| `clean-multi-config.xml` | One Path, Port, Variable and Device entry; the baseline happy path |
| `path-only.xml` | Only `Type="Path"`, including `Mode="ro"` |
| `port-only.xml` | Only `Type="Port"`, tcp and udp |
| `variable-only.xml` | Only `Type="Variable"`, includes `Mask="true"` |
| `device-only.xml` | Only `Type="Device"` |
| `config-text-values.xml` | Config nodes carry BOTH attributes and text content (Unraid reads text as the current value); masked value placeholder |
| `unknown-elements-attributes.xml` | Vendor elements (`Beta`, `PrivilegedReq`, `ExtraParams`, `Shell`, `GitHub`, `ReadMe`, `Donate*`, `Date`, `Changes`) and an unknown `Custom` attribute |
| `comments-namespaces.xml` | Comments, CDATA, processing instruction, entity references, `&#13;`, foreign namespace |
| `empty-template.xml` | Empty `Name`/`Repository`, self-closing `Config` |
| `non-ascii-unicode.xml` | CJK name, full-width punctuation, emoji, an escaped `&` and a multi-line `Description`; guards literal UTF-8 output (no character references) through a save |
| `large-500-configs.xml` | 500 Config entries (~80 KB) for performance and UI-freeze testing |
| `malformed-unclosed.xml` | Unclosed element; must be rejected, never written |
| `xxe-probe.xml` | Local-file external entity; must not resolve (`/etc/passwd` contents must never appear) |
| `xxe-network-probe.xml` | Network external entity; must not be fetched (`LIBXML_NONET`) |

## Real-world fixtures (`real-world/`)

| File | Source | Notes |
| --- | --- | --- |
| `airtrail.xml` | `github.com/johanohly/AirTrail` `docker/unraid/airtrail.xml` | Multi-entry, masked `DB_URL` default is a placeholder (`change-me`) |
| `airtrail-db.xml` | same repo, `airtrail-db.xml` | No published port; empty masked password default |
| `plex.xml` | `github.com/binhex/docker-templates` `binhex/plex.xml` | `Network=host`, many `Variable` entries, vendor elements, `Donate*` |

Provenance URLs are recorded above so the corpus can be refreshed. If a
source template ever gains a real secret, remove it or replace the value
with a placeholder before committing.

## Observed facts these fixtures encode

1. `Config` elements usually carry a text node mirroring `Default`; some
   are self-closing with no text node. Both forms must round-trip.
2. `Display` observed values: `always`, `advanced` (docs also mention
   `hidden`; not observed in samples — verify on-device).
3. `Mode` observed values: `tcp`, `udp`, `rw`, `ro`, and empty string.
4. `Category` is a colon-terminated, space-separated list
   (e.g. `Productivity: Tools:`, `MediaApp:Video MediaServer:Video`).
5. Root element is `Container` with `version="2"`.
6. `Overview` uses `&#13;` entities for line breaks; they must survive
   round-trip.
