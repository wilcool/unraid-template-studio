---
name: unraid-template-xml
description: Read, edit, generate, validate, import, export, compare and migrate Unraid Docker template XML while preserving semantics and compatibility.
---

# Unraid Docker Template XML

## Mission

对 Unraid Docker template XML 做保守、可验证的处理。核心原则是**语义保真**：不丢失未知字段，不擅自改写用户配置，不把 Compose 或 JSON 当作官方模板格式的替代品。

## Source of truth

- Unraid Docker template XML is the canonical format for this project’s template persistence and interchange unless the repository explicitly documents otherwise.
- Do not introduce JSON import/export solely for symmetry. If the product decision is XML + Git synchronization, preserve that decision.
- Docker Compose import is an adapter from Compose to Unraid template XML, not a one-to-one format conversion.

## Before changing XML behavior

1. Inspect real template XML fixtures in the repository.
2. Inspect current parser, serializer, validation rules and round-trip tests.
3. Identify which fields are known, unknown, optional, repeated or order-sensitive.
4. Check whether Unraid interprets element order, empty values, attributes or CDATA specially.
5. Confirm the supported template schema against actual Unraid examples and current official documentation where available.

Never infer a required field from one sample alone. Maintain a fixture set covering different template shapes.

## Parsing and serialization

- Use a real XML parser; do not parse XML with regular expressions.
- Disable external entity resolution and network access where supported by the parser.
- Reject malformed XML with a useful, non-sensitive error.
- Preserve unknown elements/attributes where feasible. If the current data model cannot preserve them, report the limitation and avoid destructive round trips.
- Preserve meaningful empty elements, attributes, CDATA/text content and repeated values.
- Escape XML text and attribute values correctly.
- Do not reorder elements unless ordering is known to be semantically irrelevant.
- Do not normalize values in ways that change Docker behavior (for example, path, port, environment-variable or privilege semantics).
- Keep deterministic output where possible to make Git diffs useful, while preserving semantics.

## Validation layers

Separate these concerns:
1. XML well-formedness.
2. Unraid template structural expectations.
3. Field-level validation (type, requiredness, value format).
4. Cross-field validation (for example, conflicting port mappings).
5. Runtime/deployment validation (which may require Docker/Unraid and must not be simulated as a guaranteed result).

Validation should explain:
- location (element/field; line and column if parser provides them);
- what is wrong;
- why it matters;
- how to correct it.

Do not silently “fix” user input during validation. Offer explicit repair operations separately.

## Compose import

Compose is a graph of services and related resources; an Unraid template generally represents an individual container. Never flatten a multi-service Compose project into one container template.

For multi-service input:
- Parse the Compose document and identify all services.
- Preserve service identity and dependencies (`depends_on`) in an import plan.
- Explain that dependencies/order are not automatically equivalent to an Unraid template relationship.
- Identify networks, named/anonymous volumes, bind mounts, secrets, configs, profiles, health checks, restart policies, environment interpolation, build directives and unsupported extensions.
- For each service, produce a separate proposed Unraid template or a clear unsupported-feature report.
- Preserve references between services as documentation/metadata where the target format cannot represent them.
- Do not auto-start, create containers or mutate Docker state as part of import preview.
- Require user confirmation before writing/importing templates.
- If a feature cannot be mapped without behavior loss, flag it rather than inventing an approximation.

Compose import should have a preview/report stage:
- service list and relationships;
- generated template count;
- mapped fields;
- ignored/unsupported fields;
- unresolved variables and external resources;
- warnings requiring user action.

## Import/export and Git synchronization

- Export should produce valid XML and be deterministic.
- Import should validate before writing.
- Detect duplicate names/identifiers and define conflict behavior explicitly.
- Never overwrite an existing template silently.
- Git synchronization is a repository operation: distinguish local file export from remote push/pull. Never push credentials or private values.
- If Git integration is implemented, use explicit repository/branch/commit context and safe conflict handling.

## Testing matrix

At minimum, test:
- minimal template;
- typical template with ports, paths, variables and device mappings;
- multiple/repeated elements;
- empty optional elements;
- XML entities and non-ASCII text;
- malformed XML;
- unknown elements/attributes;
- large but permitted input;
- round-trip parse → serialize → parse;
- duplicate/conflicting template names;
- Compose with one service;
- Compose with multiple dependent services;
- Compose with unsupported features and interpolation.

A round-trip test should compare semantic structure, not only byte-for-byte formatting, unless canonical formatting is the explicit requirement.
