# Architecture Specification

## 1. Principles

-   Native plugin, not a separate Docker service.
-   Keep the MVP dependency footprint small.
-   Treat the XML file as the persisted source of truth.
-   Use a typed internal document model for editing.
-   Preserve unknown XML nodes and attributes.
-   Separate UI, application services, filesystem access and XML
    processing.
-   Never execute commands or container actions from template content.

## 2. Runtime components

### WebGUI frontend

HTML, CSS and JavaScript served through the Unraid plugin page. It
provides navigation, template list, visual builder, XML editor,
validation and dialogs.

### PHP application layer

Handles authorization, request validation, application workflows, error
mapping and response serialization.

### Domain services

-   TemplateCatalog: list and locate managed templates.
-   TemplateParser: parse XML into a model plus preservation metadata.
-   TemplateSerializer: serialize the model while preserving unknown
    content.
-   TemplateValidator: syntax and semantic validation.
-   TemplateWriter: safe writes and conflict checks.
-   BackupManager: snapshots, retention and restore.
-   ImportExportService: XML import/export and ZIP packaging.
-   DiffService: compare versions.

### Filesystem adapter

The only module allowed to read or write managed template and backup
files. It enforces allowlisted roots and canonical paths.

## 3. Proposed filesystem layout

``` text
/boot/config/plugins/dockerMan/templates-user/
    user-template-1.xml
    user-template-2.xml

/boot/config/plugins/template-studio/
    settings.json
    metadata/
        catalog.json
    backups/
        <template-id>/
            <timestamp>-<hash>.xml
    logs/
        operations.jsonl
```

The plugin must verify actual paths and permissions on the target Unraid
version. Do not assume a directory exists; create it only after
validating the installation environment.

## 4. Request flow

Example save flow:

1.  Frontend submits template ID, document revision/hash and serialized
    model or XML.
2.  Backend authenticates the request and validates CSRF protection.
3.  Backend resolves the template ID through the catalog; it does not
    accept an arbitrary filesystem path.
4.  Backend checks the current file hash against the revision supplied
    by the client.
5.  Parser/validator checks the proposed document.
6.  BackupManager snapshots the original file.
7.  TemplateWriter writes a temporary file in the same filesystem
    directory.
8.  The temporary file is parsed again and validated.
9.  The writer atomically renames the temporary file over the
    destination.
10. Audit log records success without secret values.
11. Backend returns the new revision/hash.

## 5. Internal document model

The model contains: - schemaVersion - stable internal ID - source
filename - known Container properties - ordered Config entries - unknown
XML preservation representation - source hash and source format metadata

The model is an editing representation, not a replacement for the native
XML format.

## 6. Unknown XML preservation

A parser that converts XML into a simplified JSON object and discards
unrecognized nodes is not acceptable.

Preferred approach: - Retain the original DOM document. - Associate
editable model fields with corresponding DOM nodes. - Apply changes to
known nodes in the retained DOM. - Preserve unknown elements,
attributes, namespaces, comments and ordering where possible. - If a
structure cannot be safely mapped, mark the document as source-only or
require explicit confirmation before any lossy transformation.

## 7. Frontend state

The editor should track: - current document model - original
revision/hash - dirty state - validation results - active mode
(visual/source/preview) - undo/redo history - save state -
unsupported-feature warnings

Mode switching must not implicitly save. Unsaved changes must remain in
the shared editor state.

## 8. Plugin integration

Use documented Unraid plugin mechanisms and page conventions for the
supported target version. Do not patch Docker Manager core files or
depend on undocumented internal JavaScript APIs.

The plugin should be installable and removable through a PLG package.
Uninstall must not delete user templates or backups unless the user
explicitly requests a separate data purge.

## 9. Dependency policy

MVP dependencies: - PHP runtime provided by Unraid - PHP DOM extension,
verify availability - JavaScript editor library bundled locally - No
runtime package download required - No database, Redis, Node.js server
or Docker Socket

Third-party assets must be version-pinned and their licenses included.
