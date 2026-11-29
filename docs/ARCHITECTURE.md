# Architecture

How the Content Provenance Specification (draft 0.4) maps onto WordPress, and why.

## Layers

| Spec layer | Where it lives | State |
| --- | --- | --- |
| 1 Provenance Record | `RecordBuilder`, `DocumentRepository`, `Editor`, `Lifecycle`, tables `cps_documents` | M1, working |
| 2 Signature | `Canonicalization/*`, `Signing/*`, `Renderer`, table `cps_signatures` | M1, working |
| 3 Facts | `Facts/*`, `FactRepository`, `FactOutput`, `Renderer` (claims), `Editor` (meta box), post meta `_cps_facts` | M2, working |
| 4 Audit Endpoint | `WellKnown` (`/.well-known/content-provenance`, `/keys`, `/keys/{id}`, `/facts/{id}`) | working |

`src/Canonicalization`, `src/Signing` and `src/Facts` do not touch WordPress. They run in plain PHP and are tested against the conformance vectors with `php tests/run.php`. `src/WordPress` is the glue.

## Decisions

### The signature covers the rendered page, not `post_content`
Annex A.2 takes the canonical text from the HTML as served. Themes, blocks, shortcodes and widgets all change that text, so hashing `post_content` would never match what a verifier computes. `Renderer` therefore captures the whole response with an output buffer, hashes the canonical text, signs, and injects the JSON-LD into `<head>`. The head is excluded from the canonical text, so the injection does not change the hash.

Consequences that follow from this:

- A page is signed only once it has been rendered for an anonymous visitor with the current key. `wp cps sign-all` does this by requesting every page.
- Saving a post, switching theme, (de)activating a plugin or rotating the key drops the stored signatures. The Audit Endpoint then lists a document as unsigned (L2) until it is rendered again, instead of publishing a signature that no longer matches.
- The signature is cached with a digest of what it covers (`render_digest`): the canonical text, the unsigned record and the key id. Each request extracts the canonical text (well below a millisecond on the demo pages) and reuses the stored signature when the digest matches. Markup outside the content root may differ per request (nonces in scripts, cache busters) without a new signature; text that differs per request inside the content root (greetings) must carry `data-cps-ignore`, otherwise every request signs again.
- Only anonymous requests are signed. The admin bar is per-user markup. A logged-out commenter is not anonymous here: WordPress shows them their own comments awaiting moderation (comment author cookie, or `?unapproved` with a moderation hash), so `Renderer::isPersonalised` leaves such requests unsigned.

### Provenance data lives in its own tables
Post meta is easy to overwrite and is copied by import/export tools. The first publication time and the document identifier must be immutable (Section 3.1). `cps_documents` is the record; `cps_signatures` is a rebuildable cache. Sources are post meta because they are editorial input.

### One plugin, not four
The TYPO3 split into `provenance`, `_signing`, `_facts`, `_audit` follows TER conventions. WordPress users install fewer, larger plugins. The code keeps the layers separate in namespaces, so a split stays possible.

### HTML parsing on PHP < 8.4
Annex A.1 asks for the WHATWG parsing algorithm. PHP 8.4 has `Dom\HTMLDocument`; the TYPO3 extension requires it. Most WordPress hosts do not run 8.4 yet, so `HtmlParser` falls back to `masterminds/html5`.

The conformance vectors found a real difference: Masterminds does not decode numeric character references above U+FFFF (its own source says "UNTESTED: may fail on some planes"). `&#917537;` stays literal text, the hash differs from every other implementation, and signatures would not verify. `HtmlParser` decodes those references before parsing, which is what the tokenizer does anyway for code points that can never be markup. The vector `02-invisible-and-unicode` guards this.

### Author URIs are opaque by default
A WordPress author archive slug is usually the login name. Publishing it as the author URI would leak it. Without an ORCID/profile URL (user profile field), the author is a random `urn:uuid` stored in user meta. The display name, which is the public byline, is included and can be removed with the filter `cms_provenance_expose_author_name`.

### Keys are files, outside the web root
Private keys never go into the database, a document or the endpoint. `KeyStore` writes one JSON file per key with mode 0600, refuses to read a key that others can read, and keeps retired keys so old signatures keep verifying. The file name is the key id plus a random suffix, because the key id is public at `/keys`: a name derived from it would be the download URL wherever the directory is web-served. Set `CMS_PROVENANCE_KEY_DIR` in `wp-config.php` to a directory outside the web root. The fallback inside `wp-content` is protected by `.htaccess`, which nginx ignores; an admin notice says so, and `wp cps check` fails.

### Facts are post meta; anchors are added on output
As in the TYPO3 extension, a fact is data next to the text, not markup in it: `_cps_facts` holds the list, and one `_cps_fact_id` row per fact lets `/facts/{id}` find its post, since that path names no document; ids are therefore unique across the site. The stored content is never changed. `FactOutput` wraps the first occurrence of the quoted words in `<span id="fact-{id}">` on `the_content` at priority 20, after `wptexturize`, so it sees the text as served. Wrapping adds an inline element around existing text, which leaves the canonical text and the signature unchanged (Section 3.3); the vectors in `vectors/facts` check this, including a quote that spans markup and is left unwrapped.

The record claims only what a verifier can find. When signing, `Renderer` keeps a claim only if its words are in the canonical text, and puts the words in the spelling found there (the typographic form WordPress shows) into the claim, because `text` must quote the document exactly. The annotation at `/facts/{id}` is built from the signed record when there is one, so it agrees with it; a fact the record does not claim answers 404.

### Block editor: post meta for data, a route for actions
The sidebar (`assets/sidebar.js`, plain JavaScript without a build step) edits facts and sources as post meta registered for the REST API, so they are saved with the post, count as unsaved changes and can be undone. The meta is exposed in the edit context only: it holds what the editor entered, valid or not, while only the checked facts are published in the record. After each REST save, `BlockEditor::afterInsert` runs `FactRepository::storeInput`, which decides which facts count (valid, id unique) and stores the problems for the panel. "Substantive revision" and "confirm as accurate" are actions, not data: the panel sends them to `cms-provenance/v1/posts/{id}/revision` after a successful save and then clears them. The "Fact" toolbar button only reads the selection; it never adds markup to the content.

### Conformance claims
The record claims L4 only because the Audit Endpoint lists every document that has a stored signature, and every listed fact conforms to Section 3.3. A document that is not signed is listed as L2. The endpoint claims the lowest level of the documents it lists: the lowest level a signed record claims, and L2 while any document is unsigned. A record that is not complete (`Record\\RecordCheck`, the rules of `cps_record.py`: for example a post without an author, as imports and WP-CLI can create) claims L1, and so does the endpoint while it lists one. L1 (sitemap, canonical link, schema.org) is assumed from WordPress core and is not checked by the plugin; `check_site.py` does check it.

## Verified

On WordPress 7.3-alpha (trunk), theme Twenty Twenty-Four, PHP 8.3.6, SQLite, built-in PHP server:

- `php tests/run.php`: 84 checks. All eight Annex A vectors reproduce text, hash, canonical record and signature byte for byte.
- Official tools of the conformance repository against the running site: `verify_site.py` (all documents valid), `check_endpoint.py` (conforms to Section 3.4), `check_site.py` (L4 reached and claimed).
- Edit invalidates the signature, re-render restores it, key rotation keeps the retired key published, a technical save does not move `lastSubstantiveRevision`, "confirm as accurate" sets only `maintainedDate`.

On WordPress 7.1.5 (de_DE), theme Twenty Twenty-Five, PHP 8.4.28, MariaDB 11.8, nginx-fpm (DDEV v1.25.6, key directory outside the docroot):

- `php tests/run.php` with the native `Dom\HTMLDocument` parser: 84 checks passed.
- `.well-known/content-provenance` and `/keys` reach WordPress with the nginx rule from the README. Without it, DDEV's `location ~ /\. { deny all; }` answers 403.
- `wp cps backfill` and `wp cps sign-all`, then `verify_site.py` (2 of 2 valid), `check_endpoint.py` (conforms to Section 3.4) and `check_site.py` (L4 reached and claimed), all with exit code 0.
- DDEV pitfall: `ddev restart` regenerates a `wp-config.php` that still carries `#ddev-generated` and drops `CMS_PROVENANCE_KEY_DIR`. Pages are then served unsigned (L2). Remove the marker before adding the constant.

The `masterminds/html5` path, on the same DDEV site with the five pages of `ddev demo-content` (fact markup, typographic quotes, dashes, an image):

- PHP 8.2.36 and PHP 8.1.34: `php tests/run.php` reports `Parser: Masterminds\HTML5` and passes all 84 checks. The web server was confirmed to run the same version without `Dom\HTMLDocument`.
- `cps_signatures` was emptied before each run, because a matching `render_digest` reuses a stored signature without parsing again. `wp cps sign-all` then signed 5 of 5 pages; `verify_site.py` (5 of 5 valid), `check_endpoint.py` and `check_site.py` (L4) exit with 0.
- The content hashes of all five pages are identical under PHP 8.1 (Masterminds) and PHP 8.4 (`Dom\HTMLDocument`), each computed from an empty cache.

The editor meta box in the block editor (WordPress 7.1.5), driven through the browser:

- A save without ticks keeps `lastSubstantiveRevision`; sources survive the text round trip byte for byte; the stored signature is dropped and rebuilt on the next anonymous request.
- "Substantive revision" moves `lastSubstantiveRevision`; "confirm as accurate" sets only `maintainedDate`.
- Found and fixed: the block editor posts the meta box on every save but never reloads it, so a ticked "substantive revision" stayed ticked and the next typo fix moved `lastSubstantiveRevision` again (09:53:23 → 09:53:39 on a save without changes). `assets/editor.js` now clears both one-shot boxes after a successful save and refreshes the dates from the `cps_provenance` REST field (edit context only); the same two saves leave the date unchanged.

Facts (Layer 3), same DDEV site:

- `php tests/run.php` (109 checks): for each of the three `vectors/facts` the claim round trip, the Web Annotation byte for byte (JCS), the anchors, an unchanged canonical text after anchoring and idempotence; the editor's line format; invalid facts.
- The 14 facts of the TYPO3 demo, imported with `ddev demo-content`, and a page whose anchors the plugin inserted itself (a URI object, a quote with an apostrophe that WordPress shows as `’`, a quote not on the page, a duplicate id, an invalid line): `check_facts.py` 16 facts, 0 findings; `verify_site.py`, `check_endpoint.py`, `check_site.py` (L4) exit with 0. The duplicate and the invalid line were reported in the editor and not saved; the missing quote was left out of the record and its annotation answered 404.
- The same conformance job on PHP 8.1 (Masterminds) in Docker: 14 facts, 0 findings, L4.

Block editor sidebar (WordPress 7.1.5), driven through the browser on a new page:

- Selecting "Paris" and choosing **Fact** in the formatting menu added a fact `paris` with that quote, opened it in the panel, marked the post as changed and left the content unchanged. The meta box no longer shows in the block editor.
- Filled in through the panel fields (URI object, evidence, confidence), plus an incomplete second fact and a source, with "substantive revision" ticked, then saved: `lastSubstantiveRevision` moved, the box was cleared, the incomplete fact stayed in the panel with its three problems, the post was clean afterwards.
- Served page: only `fact-paris` in the record and anchored; `/facts/paris` 200, the incomplete fact 404; `check_facts.py` 15 facts, 0 findings; `verify_site.py` and `check_site.py` exit with 0.
- `_cps_facts` and `_cps_sources` are not in the public REST view (edit context only).
- Theme in German (site language de_DE): status, stamp, panel, note, footer and the 404 page translated. The "Example" label of the hero's record card comes from `functions.php` as the CSS custom property `--pp-example-label`: "Beispiel" with de_DE, "Example" without (checked in the served HTML). The block editor, which lacks that inline style, shows the CSS fallback "Example".
- Fact validation messages: `src/Facts` stays framework-free and reports `FactProblem` codes with values, line and id; `WordPress\FactMessages` translates them. With de_DE an invalid line reads "Zeile 1: broken: Das Subjekt muss eine absolute URI sein" (checked via `wp eval-file`, not in the browser). `InvalidFact::getMessage()` keeps the English text for logs and `demo/import.php`. A fact with several problems is now reported once per problem.

Classic editor (plugin "Classic Editor" 1.x, removed afterwards) and translations:

- The meta box shows in the classic editor and the sidebar script is not loaded. Saving a demo page (4 facts, 4 sources) without changes left its `_cps_facts` and `_cps_sources` byte for byte identical and did not move `lastSubstantiveRevision`. With "substantive revision" ticked it moved; a URI object round-tripped as `<https://…>`; an invalid line was reported; `check_facts.py` 15 facts, 0 findings.
- Found and fixed: an invalid line was dropped from the meta box on save, so it had to be typed again, and a fact whose id another post uses vanished from the box as well. The box now shows the text as entered while a line does not parse, and otherwise every entered fact. `tests/wordpress/classic-editor-facts.php` (run by `ci/conformance.sh`) calls the save handler and the box as the classic editor does: the line stays in place with backslashes and `<URI>` objects, the valid line counts, the kept text goes once fixed or after a block-editor save. Checked through that script, not again in the browser.
- German for the plugin (`languages/cms-provenance-de_DE.po`, `.mo`, and the JSON for `assets/sidebar.js`), checked with the admin's language set to German: sidebar, "Fact" button and Site Health in German. Strings in `sidebar.js` must use the literal domain `'cms-provenance'`; with a variable, `wp i18n make-pot` extracts nothing.

Other environments:

- **MySQL 8.4.13** (Docker, the CI conformance job with `mysql:8.4` instead of MariaDB, PHP 8.4): 5 of 5 documents signed and valid, endpoint conforms, L4, 14 facts, 0 findings.
- **Apache** (DDEV `apache-fpm`): with the standard WordPress `.htaccess`, `/.well-known/content-provenance`, `/keys` and `/facts/{id}` reach WordPress without an extra rule; all four checks pass and `wp cps check` is good. `wp rewrite flush --hard` did not write the `.htaccess` from WP-CLI (it cannot see `mod_rewrite`); without it every pretty URL, including the endpoint, is 404. The protection file of the fallback key directory works: a file in `wp-content/cps-keys/` answered 403.
- **Page cache** (Cache Enabler 1.x, nginx, `WP_CACHE`): the cache stores the output after the plugin signed it, so cached pages carry the signed record; a cached page verified with `verify_site`'s own logic. Updating a post cleared the cache, and the next cached page was signed anew and verified. Two things to know: Cache Enabler caches only requests that accept `text/html` (verifiers sending `*/*` get fresh pages), and after an event that drops all signatures (theme switch, plugin activation, key rotation) the endpoint lists pages as unsigned until they are rendered again, while cached pages still carry their old, valid signature; `wp cps sign-all` restores the listing.

- **Multisite** (subdirectory network, Docker, PHP 8.4, MariaDB): publishing on a second site crashed WordPress, because the tables existed only for the site the plugin was activated on (`DocumentRepository::ensure` threw "Could not create provenance record"). Fixed: network activation creates the tables of every site, `wp_initialize_site` those of later sites (when the plugin is network-active), and `ensure()` creates missing tables instead of failing. Re-tested with one site created before and one after activation: both publish, main site L4 and signed, subsites L3 and signed, endpoint lists the main site, `verify_site` valid, no fatal errors.

**Subdomain network** (throwaway DDEV, WordPress 7.1.5, PHP 8.4, plugin installed from the release ZIP, network-activated): main site, `b.` and `c.` each serve their own listing and `/keys`, all reach L4 once posts have an author, a page of `b.` verifies against `b.…/keys`. Archived, spam and deactivated sites answer 410 at the endpoint as at the front end (before `siteIsBlocked` the endpoint answered 200). Deleting a site drops its `cps_*` tables.

**Not tested yet:** domain-mapped networks, other page-cache plugins, CDNs and HTML minifiers, page builders, subdirectory installs.

## Known limits

- **Page caches.** A cache plugin that stores output before this plugin's buffer sees it serves unsigned pages. The buffer starts late (`template_redirect`, priority 9999) so that it is innermost; Cache Enabler works (see Verified), other plugins need testing. After all signatures are dropped, run `wp cps sign-all`.
- **Minifiers and CDNs** that change text (not just whitespace) after the buffer break verification. Whitespace changes are harmless: the canonical text collapses them.
- **Subdirectory installs and subdirectory multisite sites.** `.well-known` lives at the host root (RFC 8615), so a site served below the root cannot list its documents there. Its records claim L3 at most (`Plugin::servesWellKnown`); signatures verify as usual.
- **Multisite keys.** All sites of a network share the key directory and so the key. A key per site is not implemented.
- **nginx** often denies dot-paths. Allow `location ^~ /.well-known/content-provenance`.
- **`xmp`, `noembed`, `noframes`** contents are decoded by the supplementary-plane shim although the tokenizer treats them as raw text. They do not occur in themes in practice.
- The classic editor has a meta box with facts as lines of text. A line that does not parse is reported and not stored as a fact; the box shows the text as entered (`_cps_facts_text`) until a save without such lines, or a save from the block editor, which replaces it.
- **Facts** are anchored only where the quoted words lie inside one text node; the first occurrence is used. A quote containing `|` cannot be entered in the meta box.

## Roadmap

1. ~~**M2** Layer 3~~: done; `claim` in the record, `fact-{id}` anchors, `/facts/{id}` Web Annotations, `check_facts.py` in CI.
2. **M3** ~~Block editor sidebar with a "Fact" button~~: done (`BlockEditor`, `assets/sidebar.js`); Site Health checks (done: key, endpoint; open: page cache in front, PHP parser path); translations of the plugin (the theme has German).
3. **M4** Multisite (key per site or per network), cache-plugin compatibility notes, `check_mx.py`.
4. **M5** WordPress.org readiness: vendor prefixing of `masterminds/html5` (Strauss), i18n, readme.txt, plugin review.
5. ~~Run the conformance checks in CI~~: done in `.gitlab-ci.yml`, without DDEV.
