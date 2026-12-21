# Landing Page Architecture

## Read when

- Work touches filesystem landing-page folders, discovery, metadata validation, or rendering contracts.

## Source of truth for

- Landing-page folder contract.
- Landing-page discovery and metadata model.
- The boundary between page-local presentation and centralized business logic.

## Not here

- Production runtime checks, multi-domain operations, gallery behavior, and deployment rollback: see `../operations/landing-page-runtime.md`.
- Landing KPI, Statistics UI, and daily summary analytics: see `../operations/landing-funnel-analytics.md`.
- Provider setup details: see `../integrations/INDEX.md`.

This document defines the active architecture for landing pages in this project.

Landing pages use a filesystem-based structure that is easier to design, maintain, review, and extend. Pages are self-contained at the folder level, while flow and country-specific integration behavior remains explicit and documented.

This file is the source of truth for:

- how landing pages are stored
- how landing pages are discovered
- how landing pages are linked to flows and integrations
- which files are required in each landing-page folder
- how related integration documentation is organized
- which runtime configuration remains supported

---

## Architecture Rationale

Central landing-page definitions mixed page structure and business mapping into bootstrap configuration.

This caused several problems:

- page structure and business mapping are mixed into bootstrap configuration
- changing a landing page requires editing central configuration instead of local page files
- adding a new landing page is harder than it needs to be
- landing-page ownership is unclear because assets, routing, and integration details are not grouped together
- country-specific and provider-specific setup details are harder to connect to the actual landing-page implementation

The folder-per-landing-page model keeps those concerns local so each landing page can be added or updated with minimal central changes.

---

## Goals

### Primary goals

- Keep landing-page definitions out of `wp-config.php`
- Use one folder per landing-page version
- Keep HTML and CSS local to the landing-page folder
- Add a small metadata file per landing page that links the page to the required flow
- Preserve compatibility with existing request and flow resolution logic wherever practical
- Keep deployment simple and dependency-light
- Make it easy for non-core developers to create a new landing page by copying an existing folder

### Non-goals

- Moving media assets into landing-page folders
- Replacing existing provider or billing integrations
- Introducing a CMS for landing-page management
- Adding external services or runtime network dependencies
- Inventing undocumented provider or callback values

---

## Target Repository Structure

```text
/architecture
  landing-page-architecture.md

/integrations
  /nth/fr/one-off/fr-one-off-nth-api.md
  /dimoco/at/subscription/at-subscription-dimoco-api.md
  /...

/operations
  landing-page-runtime.md
  ...

/landing-pages
  /FR
    /MyJoyplay
      /lp2-fr
        index.html
        styles.css
        integration.php
        README.md          # optional, human notes only
```

### Notes

- Each landing-page folder represents one concrete landing-page version.
- Media files are not stored in the folder unless there is an explicit future exception.
- Media can be referenced by URL or by existing shared asset paths.
- `README.md` at repository root remains the human entry-point document and should link to the documentation index.

---

## Landing-Page Folder Contract

Each landing page lives under `/landing-pages/<country>/<offer>/<page>/`. The country folder uses an uppercase country code such as `FR`. The offer folder uses a readable offer name such as `MyJoyplay`. The final folder identifies the page. `integration.php` supplies the configured country, service and flow.

### Required files

Every landing-page folder must contain:

- `index.html`
- `styles.css`
- `integration.php`

These three files are the minimum contract for a valid landing page:

- `index.html` contains the landing-page markup
- `styles.css` contains landing-page-local styles
- `integration.php` contains the metadata that links the landing page to the correct flow and integration documentation

### Optional files

A landing-page folder may also contain:

- `README.md` for landing-page-specific human notes for designers or developers
- additional local static files only if explicitly approved by project conventions

By default, media should not be stored in the landing-page folder. Media can remain external and be referenced from `index.html`.

### Folder naming convention

Landing-page folders must follow this format:

```text
lp<version>-<country>
```

Test or variant pages may append a lowercase, hyphen-separated suffix:

```text
lp<version>-<country>-<variant>
```

Examples:

- `lp2-fr`
- `lp14-at`
- `lp17-gr`
- `lp4-fr-img-preload-test`

### Naming rules

- the `lp` prefix is required
- `<version>` must be numeric
- `<country>` should be a lowercase country code
- optional variant suffixes must use lowercase letters, numbers, and hyphens
- the folder name must be stable once used in production
- the folder name is the landing-page key and must match the metadata `key`

The folder name is not just descriptive. It is an identifier used by the registry and resolution logic.

---

## Metadata Format

Each landing page must include a lightweight integration metadata file named `integration.php`.

The preferred format is a PHP file that returns an array.

### Metadata Format example

```php
<?php

return [
    'key' => 'lp2-fr',
    'country' => 'FR',
    'locale' => 'fr',
    'flow' => 'nth-fr-one-off',
    'provider' => 'nth',
    'service_type' => 'premium_sms',
    'business_number' => '84072',
    'keyword' => 'Jplay*',
    'documentation' => '/integrations/nth/fr/one-off/fr-one-off-nth-api.md',
    'title' => 'France One-off LP2',
    'active' => true,
];
```

### Why `integration.php`

A PHP array file is the preferred default because it:

- fits naturally into the existing WordPress / PHP stack
- avoids adding JSON or YAML parsing dependencies
- is easy to load during bootstrap
- allows strict validation with minimal code

### Required metadata fields

Each `integration.php` file must define at minimum:

- `key`  
  Unique landing-page key. Must match the folder name exactly.
- `country`  
  Uppercase country code, for example `FR`.
- `flow`  
  Canonical flow identifier, for example `nth-fr-one-off`.
- `provider`  
  Provider or integration key, for example `nth` or `dimoco`.
- `documentation`  
  Path to the country-specific or flow-specific integration document.

### Recommended metadata fields

These are not always mandatory, but should be included when known:

- `locale`
- `service_type`
- `business_number`
- `keyword`
- `asset_base_url` only when a page must override the default shared media folder
- `title`
- `active`

### Browser favicon metadata

`favicon` is optional presentation metadata, for example:

```php
'favicon' => 'favicons/lp5-fr/favicon-v4.png',
```

It identifies one PNG relative to the existing media asset base (`asset_base_url`, or the default shared uploads folder). Files remain outside landing-page folders. Main pages and variants may point to the same file when they share an approved design.

The registry accepts paths beginning with `favicons/` and ending in `.png`. Path segments use letters, digits, underscores, hyphens and dots; empty segments and `.`/`..` segments are rejected. Absolute URLs, encoded paths, backslashes, queries, fragments and non-string values are not accepted. Valid paths are trimmed; absent, empty or invalid values normalize to an empty string without rejecting an otherwise valid page or adding a registry error.

The shared filesystem renderer inserts one `rel="icon"` link with `type="image/png"` before the closing head tag when the normalized path is nonempty. It uses the existing media URL builder and HTML attribute escaping, and does not change page markup files, styles, CTA, tracking or Aggregator behavior. No image dimensions are hardcoded in the link. Without a closing head tag, the HTML remains unchanged. No server-side file/network/image check runs during rendering; file availability is checked separately before rollout.

### Validation rules

The loader must fail clearly when:

- `integration.php` is missing
- the file does not return an array
- `key` does not match the folder name
- required fields are missing
- `active` is not boolean when provided
- `documentation` points outside approved documentation locations

---

## Discovery and Loading Model

Landing pages must be discovered by scanning the `/landing-pages` directory.

### Discovery rules

A folder qualifies as a landing page only if:

- it is directly inside an offer folder below an uppercase country folder
- it matches the folder naming convention
- it contains all required files
- its metadata passes validation

### Loader behavior

The loader should:

1. scan country folders and their offer folders under `/landing-pages`
2. collect page folders within each offer and exclude every folder whose page key occurs more than once
3. validate required files
4. load `integration.php`
5. normalize metadata
6. register the landing page into an internal registry keyed by landing-page key
7. expose lookup methods by:
   - landing-page key
   - flow identifier
   - country, where needed by existing routing logic

### Failure behavior

Invalid landing pages fail loudly in debug mode. During normal operation the registry skips them and records diagnostics for the gallery and PHP log. A repeated page key lists every affected folder, even when the public paths match. A valid page in a different country folder uses the country from `integration.php` and appears in the gallery with a warning that names the folder and the expected country.

Recommended behavior:

- skip invalid entries from the active registry
- record exactly why discovery failed
- make the error actionable for developers

The diagnostics include the path relative to the landing-page root, such as `FR/MyJoyplay/lp2-fr`.

---

## Runtime Resolution Model

The filesystem registry should become the source of truth for landing-page lookup.

### Resolution flow

At runtime, the application should:

1. determine the requested landing-page key or campaign mapping using existing request logic
2. resolve the landing page from the filesystem registry
3. read the associated flow and provider metadata
4. persist a landing-session row with canonical provider, flow, campaign/service country, traffic-source parameters, and normalized primary browser language
5. render the landing-page HTML/CSS using the resolved folder
6. continue using existing integration, billing, callback, and provider logic for the resolved flow

### Important boundary

The landing-page folder owns:

- HTML
- CSS
- landing-page metadata
- documentation linkage

The core application continues to own:

- request parsing
- traffic or campaign resolution
- canonical session-dimension capture in `wp_kiwi_landing_page_sessions`
- provider execution logic
- billing submission
- callback handling
- compliance enforcement outside the page copy itself

This keeps landing pages easy to edit without duplicating business logic into each folder.

### Resolution contract

The filesystem registry is the only source of landing-page definitions.

- request resolution reads only validated registry entries from `/landing-pages`
- the router renders only entries marked with `render_mode=filesystem` and a readable `index_path`
- `wp-config.php` may override only the registry root through `KIWI_LANDING_PAGES_ROOT`
- unsupported or invalid entries are not routed or rendered

Landing-page definitions in `wp-config.php` are unsupported.

---

## Relationship Between Landing Pages and Integrations

Landing pages and integrations are related but must remain separate concerns.

### Landing-page folder

A landing-page folder defines:

- presentation
- local metadata
- which flow it belongs to
- which integration document explains that flow

### Integration document

An integration document under `/integrations` defines:

- provider behavior
- country-specific rules
- shortcode or business number mappings
- operator or NWC mappings
- billing behavior
- compliance wording requirements
- callback or notification notes
- open questions and unresolved fields

### Rule

Multiple landing pages may point to the same integration document.

Example:

- `/landing-pages/FR/MyJoyplay/lp2-fr/integration.php`
- `/landing-pages/FR/MyJoyplay/lp5-fr/integration.php`

Both may reference:

- `/integrations/nth/fr/one-off/fr-one-off-nth-api.md`

This allows multiple landing-page variants to share one technical integration source of truth.

---

## Documentation Model

Documentation should be split by responsibility.

### `/architecture`

Contains system-level decisions and conventions.

This file belongs here because it describes how the landing-page system works across the project.

### `/integrations`

Contains country-specific and flow-specific technical documentation.

Example:

- `nth/fr/one-off/fr-one-off-nth-api.md`

This document should preserve operational and compliance details such as:

- country: `FR`
- flow: `one-off`
- business number / shortcode: `84072`
- keyword: `Jplay*`
- MT submission URL: `http://mobilegate58.nth.ch:9099`
- encoding: `UTF-8`
- billing type: `MT billing`
- end user cost: `4.5 EUR`
- tariff factor: `100`
- `price` parameter: `450`
- operator / NWC mappings
- encrypted MSISDN behavior
- Orange-specific behavior
- FR wording and compliance requirements
- callback documentation
- unresolved values clearly marked as unresolved

### `/operations`

Contains rollout, validation, rollback, and maintenance procedures.

Example topics:

- how to add and validate a filesystem landing page
- how to validate new folders before release
- how to disable a landing page safely
- release checklist for design changes

---

## Runtime Configuration and Compatibility

The filesystem registry and renderer are mandatory runtime components.

### Rule

`wp-config.php` must not contain landing-page definitions.

### Supported configuration

The only supported landing-page loader setting is:

- `KIWI_LANDING_PAGES_ROOT` as an optional filesystem root override

Filesystem discovery cannot be disabled through a feature flag, and there is no alternative configuration or template loader.

### Compatibility rule

The loader uses the country, offer and page hierarchy. Deploy the previous application version with its corresponding landing-page folders to roll back.

---

## Example Landing Page

```text
/landing-pages/FR/MyJoyplay/lp2-fr
  index.html
  styles.css
  integration.php
```

### Example `integration.php`

```php
<?php

return [
    'key' => 'lp2-fr',
    'country' => 'FR',
    'locale' => 'fr',
    'flow' => 'nth-fr-one-off',
    'provider' => 'nth',
    'service_type' => 'premium_sms',
    'business_number' => '84072',
    'keyword' => 'Jplay*',
    'documentation' => '/integrations/nth/fr/one-off/fr-one-off-nth-api.md',
    'title' => 'LP2 France One-off',
    'active' => true,
];
```

### Example `index.html`

```html
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <title>LP2 France</title>
  <link rel="stylesheet" href="./styles.css">
</head>
<body>
  <main class="lp-container">
    <h1>Sample landing page</h1>
    <p>Media assets may be referenced externally.</p>
    <a class="cta" href="{{KIWI_PRIMARY_CTA_HREF}}">CONTINUER ET PAYER</a>
  </main>
</body>
</html>
```

`{{KIWI_PRIMARY_CTA_HREF}}` is a render-time placeholder resolved by centralized backend flow logic.
Landing-page folders should not encode provider-specific CTA payload assembly directly in HTML.
By default, `./asset.ext` references in `index.html` and `styles.css` resolve under `https://backend.kiwimobile.de/wp-content/uploads/assets/` at render time. This includes direct `src`/`href` attributes, CSS `url(...)` values, and local candidates in `srcset`/`imagesrcset`. When `asset_base_url` is configured, it overrides that shared media folder; `styles.css` remains local to the landing-page folder.

The above-the-fold hero should be treated as the LCP image: preload it with `rel="preload" as="image"` and `fetchpriority="high"`, keep the visible `<img>` on the same high-priority asset path, and set explicit `width`/`height` attributes. When responsive hero variants exist, expose the small/common mobile candidates through matching `imagesrcset`/`imagesizes` on the preload and `srcset`/`sizes` on the `<img>`.

---

## Adding a New Landing Page

To create a new landing page:

1. copy an existing landing-page folder
2. rename the folder using the naming convention
3. edit `index.html`
4. edit `styles.css`
5. update `integration.php`
6. verify the referenced integration document exists
7. run validation and tests
8. deploy without adding landing-page definitions to `wp-config.php`

### Minimum checklist

- folder name is valid
- metadata `key` matches folder name
- flow identifier is correct
- documentation path is correct
- page assets render correctly
- compliance wording has been reviewed
- page resolves correctly in the application

---

## Validation and Testing Expectations

The codebase should include tests that prove the new system works and fails clearly.

### Required test coverage

- landing pages are discovered from folders
- metadata is parsed correctly
- landing page resolves to the correct flow
- landing page links to a country-specific integration document
- invalid or incomplete landing-page folders fail clearly

### Recommended implementation boundaries

Tests should focus on:

- directory discovery
- metadata validation
- registry building
- flow lookup
- rejection of invalid or incomplete filesystem entries

---

## Security and Safety Constraints

- Never place secrets in `integration.php`
- Never place API keys in landing-page folders
- Never store PII in landing-page assets or metadata
- Do not invent callback or billing values that are undocumented
- Keep external asset references explicit and reviewable
- Treat integration documents as operational references, not secret storage

---

## Design Principles

### Prefer convention over registration

A valid page folder at the country and offer location makes the landing page discoverable.

### Keep page-local concerns local

HTML, CSS, and page-to-flow metadata should live together.

### Keep business logic centralized

Provider execution, callbacks, and billing logic should remain in application code, not duplicated into landing-page folders.

### Keep documentation linked, not duplicated

Use the metadata file to point to the integration document instead of copying country-specific technical notes into each landing-page folder.

### Fail clearly

Broken folder structure or invalid metadata should produce clear errors.

---

## Resolved Implementation Choices

- `Kiwi_Config` owns registry construction and caching.
- `Kiwi_Landing_Page_Router` resolves configured backend paths and hostnames from registry metadata.
- HTML and CSS are rendered directly from the validated landing-page folder.
- Documentation paths are validated against approved repository documentation locations.
- The filesystem registry has no alternate loader or configuration fallback.

---

## Implementation Summary

The active architecture is:

- filesystem-based landing pages under `/landing-pages`
- one folder per landing-page version
- local `index.html` and `styles.css`
- local `integration.php` metadata
- automatic discovery and validation
- flow linkage through metadata, not `wp-config.php`
- country/provider technical behavior documented under `/integrations`
- validation, rollback, and operational procedures documented under `/operations`

This keeps the system easier to maintain while preserving explicit technical and compliance documentation.

---

## Related Documents

- `../../README.md`
- `../integrations/nth/fr/one-off/fr-one-off-nth-api.md`
- `../operations/landing-page-runtime.md`
