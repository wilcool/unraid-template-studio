# Unraid XML Specification and Compatibility Notes

## 1. Scope

This document defines the plugin's XML handling strategy. It is not a
complete official Unraid XML schema. Exact element names, attributes and
accepted values must be verified against templates shipped with each
supported Unraid release.

## 2. Root structure

A commonly encountered user template uses a `Container` root element and
elements such as `Name`, `Repository`, `Network`, `Privileged`,
`Overview`, `Category`, `WebUI`, `Config` and `ExtraParams`.

Example only:

``` xml
<?xml version="1.0"?>
<Container version="2">
  <Name>example-app</Name>
  <Repository>example/image:latest</Repository>
  <Network>bridge</Network>
  <Privileged>false</Privileged>
  <Overview>Example application</Overview>
  <WebUI>http://[IP]:[PORT:8080]</WebUI>
  <Config
    Name="Application Data"
    Target="/app/data"
    Default="/mnt/user/appdata/example-app"
    Mode="rw"
    Description="Persistent data"
    Type="Path"
    Display="always"
    Required="true"
    Mask="false"/>
</Container>
```

Do not use this example as a guarantee that every attribute is accepted
in every Unraid version.

## 3. Common Config types

  -----------------------------------------------------------------------
  Type                    Typical purpose         Notes
  ----------------------- ----------------------- -----------------------
  Path                    Host/container path     Validate path and mode
                          mapping                 

  Port                    Port mapping            Distinguish host and
                                                  container port
                                                  semantics

  Variable                Environment variable    Target commonly
                                                  represents variable
                                                  name

  Device                  Host device mapping     Do not infer hardware
                                                  availability
  -----------------------------------------------------------------------

Other types may exist. Preserve unknown types.

## 4. Display and Mask

`Display` and `Mask` are commonly used template attributes. Their exact
accepted values and UI behavior must be verified against templates and
native UI behavior for each supported release.

Mask is presentation behavior, not encryption. Do not rely on it to
protect secrets stored in plaintext XML.

## 5. WebUI

The WebUI field commonly uses Unraid substitution tokens such as `[IP]`
and `[PORT:<container-port>]`. Preserve tokens exactly. Do not rewrite
or URL-encode them.

The plugin's preview may show an illustrative resolved URL, but it must
not claim the URL is reachable without runtime verification.

## 6. Parser rules

-   Disable external entity resolution.
-   Do not load external DTDs or schemas from the network.
-   Reject malformed XML.
-   Apply upload size and nesting-depth limits.
-   Preserve comments, unknown elements, unknown attributes and
    namespaces where feasible.
-   Do not normalize away significant text or token strings.
-   Do not silently remove empty or unfamiliar nodes.

## 7. Serializer rules

-   Preserve document semantics.
-   Preserve Config ordering.
-   Preserve unknown nodes and attributes.
-   Escape XML text and attribute values correctly.
-   Keep WebUI substitution tokens unchanged.
-   Write UTF-8 XML.
-   Reparse serialized output before committing.
-   Never emit internal-only model fields such as UUIDs unless a
    verified XML extension is defined.

### 7.1 Known-normalised constructs

Round-trip is semantically lossless, not byte-identical. libxml rewrites
the following, and tests accept them:

-   Character references: `&#13;` becomes `&#xD;`; `&quot;` in text
    becomes a literal `"` (still escaped where required).
-   XML declaration spacing/newlines.
-   Attribute values are always double-quoted; empty elements may be
    written self-closing.

Everything else — element order, comments, CDATA, processing
instructions, namespaces, attribute order, text content, entity
references in source-only mode — is preserved. The round-trip test
asserts that parse → serialize → parse yields an identical model for
every fixture in the corpus.

## 8. Validation profiles

### Basic

XML is well-formed and has the expected root element.

### Compatibility

Checks known elements and common field semantics against a versioned
compatibility profile.

### Strict

Applies additional project rules, such as non-empty name and repository,
unique container port targets where applicable, and valid field
combinations. Strict rules must be clearly identified as Template Studio
policy, not official Unraid requirements.

## 9. Compatibility test corpus

Maintain anonymized fixture templates from: - Clean user-created
templates - Templates with Path, Port, Variable and Device fields -
Templates containing unknown elements and attributes - Templates with
comments and namespaces - Templates from each supported Unraid release

Do not commit real credentials, subscription URLs, tokens or private
registry credentials to fixtures.
