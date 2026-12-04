# Internal Data Model

## 1. Purpose

The internal model provides a stable representation for visual editing
and validation. It must not be treated as the native Unraid XML schema.

## 2. Top-level model

``` json
{
  "schemaVersion": 1,
  "id": "stable-internal-id",
  "source": {
    "filename": "photix.xml",
    "sha256": "source-file-hash",
    "mode": "round-trip"
  },
  "container": {
    "name": "photix",
    "repository": "ghcr.io/example/photix:latest",
    "registry": "",
    "network": "bridge",
    "privileged": false,
    "overview": "Photo application",
    "category": "",
    "webui": "http://[IP]:[PORT:3000]"
  },
  "configs": [],
  "extensions": {
    "preservationRequired": true
  }
}
```

## 3. Config entry

``` json
{
  "id": "uuid",
  "order": 10,
  "name": "Application Data",
  "target": "/app/data",
  "default": "/mnt/user/appdata/photix",
  "value": "/mnt/user/appdata/photix",
  "mode": "rw",
  "description": "Persistent application data",
  "type": "Path",
  "display": "always",
  "required": true,
  "mask": false,
  "extras": {}
}
```

`default` is the Config attribute; `value` is the element text, which Unraid
treats as the current value. They are separate because a user's current value
may differ from the template default (PHASE0_REPORT F1). `hasTextValue`
records whether the element used the text form at all, so the serializer can
restore both forms.

## 4. Supported field types

MVP UI supports: - Path - Port - Variable - Device

The serializer must preserve additional type values found in imported
XML even if the visual editor does not support editing them.

## 5. Field semantics

-   `id`: plugin-internal stable identifier; not necessarily emitted to
    XML.
-   `order`: ordering in the visual builder; serializer must preserve
    intended Config order.
-   `name`: display label.
-   `target`: container path, port target or environment variable name
    according to type.
-   `default`: default value represented as text.
-   `mode`: type-specific mode string.
-   `description`: human-readable help.
-   `type`: native template field type.
-   `display`: known visibility value, subject to target-version
    verification.
-   `required`: native required behavior where supported.
-   `mask`: UI masking behavior where supported; not encryption.

## 6. Sensitive values

The model must distinguish: - Template default value - User's runtime
container value - Masked display value

Template Studio manages template XML, not a secure secret vault. It must
not claim that `Mask=true` encrypts a value. Secret defaults should
generally be blank or placeholders. Secret values must be excluded from
logs, telemetry and diff summaries.

## 7. Unknown fields and extensions

Unknown XML content must be stored in a preservation layer, not
discarded. Do not serialize arbitrary user-supplied JSON extras into XML
without explicit mapping rules.

## 8. Validation rules

-   `schemaVersion` must be supported.
-   Config IDs must be unique internally.
-   Config order must be deterministic.
-   Type must be non-empty for editable Config entries.
-   Required known fields must be checked according to the selected
    validation profile.
-   A model generated from XML must retain source hash and preservation
    status.
