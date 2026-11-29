# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- CI: `actions/upload-artifact` v7.0.2 and `actions/download-artifact` v8.0.2
  (Node.js 24; v4 ran on the deprecated Node.js 20). A pull request that
  changes the release workflow now runs its build and hands the ZIP through
  upload and download, without publishing.

## [0.2.1] - 2026-11-29

### Fixed

- `wp cps keys generate` and `rotate` end with the reason (`Error: An active
  key exists…`, `Error: Cannot create key directory…`) and exit code 1
  instead of a fatal error. `rotate` invalidates the signatures of every site
  of a network, which all sign with the shared key.
- Release workflow: the publish job read the release text with
  `--notes-from-tag`, which needs the tag in a checkout the job does not have.
  It failed for v0.2.0, whose release was then created by hand from the ZIP
  the workflow had built. The text now comes from the tag object via the API.

### Changed

- `docs/INSTALL-DDEV.md` warns that `ddev delete` removes the key volume of
  variant B, and the private key with it.

## [0.2.0] - 2026-11-29

### Added

- `docs/INSTALL-DDEV.md`: installing the release ZIP in a DDEV project, with
  the key directory outside the docroot, the nginx rule and the checks.
- Release workflow (`.github/workflows/release.yml`, `ci/build-zip.sh`): a
  tag `v<version>` builds the plugin ZIP with `vendor/`, tests it on PHP 8.1
  and publishes it with its SHA-256 as a GitHub release.
- Filter `cms_provenance_should_sign`: return false to leave a rendering
  unsigned (for plugins whose output varies per visitor).
- Filter `cms_provenance_endpoint_enabled`: return false to hand
  `/.well-known/content-provenance` back to WordPress. The endpoint answers on
  `init`, before plugins that require a login for the whole site; such a site
  turns it off here, as it does for the REST API.
- Plugin header `Update URI: false`: WordPress no longer offers an unrelated
  wordpress.org plugin with the same slug as an update.

### Changed

- The stored render digest covers the canonical text instead of the raw HTML.
  Markup that changes per request outside the content root (a nonce in a
  script, a cache buster) no longer makes every request sign the page again.
  Existing signatures are renewed once, on the next view of each page.
- Network-wide plugin (de)activation and updates invalidate the stored
  signatures of every site of a network, not only the current one.
- Uninstall clears the object cache of the post and user meta it deletes.
- `ci/router.php` compares the `.php` extension case-insensitively.

### Security

- Only the canonical rendering of a post is signed. An anonymous request for
  the oEmbed view (`/embed/`), page 2 of a paginated post, a comment page or a
  reply link replaced the stored signature that the audit endpoint publishes:
  the listed hash no longer matched the page, and facts outside that view
  answered 404 until the next ordinary page view.
- Customizer previews are not signed. A shared changeset preview link let a
  logged-out visitor get a page signed with the site key that contained
  unpublished changes.
- A fact predicate that is a URI follows the same scheme rules as the other
  fact URIs (`javascript:`, `vbscript:`, `data:`, `file:` are refused).
- Sources are validated again when the record is built, so rows stored before
  the meta's `sanitize_callback` are not signed unchecked.
- Key store: a private key file that its group can access is refused (only
  access by others was refused before); run `chmod 600` on such a file.
  Generating and rotating hold a lock on the key directory, so concurrent
  activations create one key. Key files are listed without `glob`, which read
  `[` and `]` in the directory name as a pattern and lost the key just
  generated. Key files named `<keyId>.json` by versions before 0.1.0 are
  renamed with a random suffix when read.
- CI and release: GitHub Actions and the Trivy image are pinned by digest, the
  Composer installer is checked against its published SHA-384, the release
  job never replaces the assets of an existing release, the Trivy job keeps
  the token out of the mounted checkout, and Renovate no longer merges updates
  of runtime dependencies (they ship in the release ZIP) automatically.

## [0.1.0] - 2026-11-29

### Added

- Plugin (M1): provenance records (Layer 1), Ed25519 page signatures (Layer 2)
  and the audit endpoint `/.well-known/content-provenance` with `/keys`
  (Layer 4), following the Content Provenance Specification, draft 0.4.
- WP-CLI: `wp cps backfill`, `wp cps sign-all`, `wp cps keys list|generate|rotate`.
- Theme `provenance-paper`: block theme modelled on cms-provenance.org, with a
  record panel filled from the page's own record.
- DDEV: `ddev setup` installs WordPress with plugin and theme and signs every
  page; `ddev demo-content` rebuilds the content of demo.cms-provenance.org.
- CI (`.github/workflows/ci.yml`, `.gitlab-ci.yml`, `ci/`): tests on PHP 8.1–8.4, conformance checks
  against a WordPress site on PHP 8.1 and 8.4, Trivy scan; Renovate config.
- `ci/router.php` for PHP's built-in server, which otherwise answers 404 for
  `/.well-known/content-provenance`.
- Facts (Layer 3, Section 3.3): facts per post in the editor's Provenance box,
  `claim` in the signed record, `#fact-{id}` anchors added on output without
  changing the canonical text, W3C Web Annotations at
  `/.well-known/content-provenance/facts/{id}`. The demo content carries the
  14 facts of the TYPO3 demo; CI runs `check_facts.py`.
- Block editor: a "Provenance" panel in the document sidebar (record dates,
  substantive revision, confirm as accurate, facts and sources as fields) and a
  "Fact" button in the formatting menu that turns selected words into a new
  fact. The meta box remains for the classic editor only.
- Plugin: German translation (PHP and the block editor sidebar); the plugin
  loads its own `languages/` folder.
- Theme: German translation; SVG favicon when no site icon is set; the 404
  page text is translatable.
- Health checks (Site Health, admin notice, `wp cps check`): no active key,
  a key that cannot be used (unreadable, readable by others, damaged), keys
  inside the web root, unreachable audit endpoint.
- `uninstall.php`: deleting the plugin removes the signature cache, the
  plugin's options and the stored fact problems. Provenance records, facts,
  sources and author identities stay, so a reinstall keeps every document's
  identifier and first publication time. Set
  `CMS_PROVENANCE_DELETE_RECORDS_ON_UNINSTALL` to remove them too. The key
  directory is never touched.

### Security

- A logged-out commenter could make the site sign, and list at the audit
  endpoint, a rendering that contained their own comment awaiting moderation
  (themes with comments inside `<main>`, such as Twenty Twenty-Four and
  Twenty Twenty-Five). Requests that WordPress personalises for a commenter are
  no longer signed.
- Key files get a random suffix (`<keyId>-<32 hex>.json`). The key id is
  public at `/keys`, so on servers that ignore `.htaccess` (nginx) the private
  key in the fallback directory `wp-content/cps-keys` could be downloaded at a
  derivable URL. Files named `<keyId>.json` are still read; a site that ran on
  the fallback directory under nginx should run `wp cps keys rotate` and set
  `CMS_PROVENANCE_KEY_DIR`.
- `wp cps check` now fails (exit 1) when the signing key lies inside the web
  root, as the README says.
- The duplicate fact id message names the other post only to users who may
  read it; it disclosed titles and IDs of private posts and unpublished pages
  to contributors and authors. The check runs when the message is shown, not
  when it is stored, because an editor's save stored it for the contributor to
  read. Messages stored by earlier versions stay until the post is saved again.
- Multisite: the audit endpoint no longer answers for an archived, spam,
  deleted or inactive site. It runs on `init`, before WordPress refuses such a
  site, and kept serving its listing, keys and facts.
- Hardening from the same review:
  - Facts and sources are cleaned on every write of their meta
    (`sanitize_callback`), not only by the editors. XML-RPC `custom_fields`
    stored raw values, and an object value broke the classic edit screen.
  - Fact URIs (subject, object, evidence) with the schemes `javascript:`,
    `vbscript:`, `data:` or `file:` are refused; they are signed and published,
    and consumers may render them as links.
  - Deleting a network site drops its provenance tables (`wpmu_drop_tables`).
  - `tests/*.php` and `ci/router.php` answer 404 outside the CLI or the
    built-in server; `ci/router.php` serves no hidden files (`.git`, `.keys`).
  - `.gitattributes` keeps tests, CI, demo and DDEV files out of release
    archives.

### Fixed

- Fact validation messages are translatable (German included): `src/Facts`
  reports codes (`FactProblem`, `InvalidFact`), `FactMessages` translates them;
  one message per problem.
- Theme: the "Example" label of the hero's record card is translatable.
- Classic editor: a fact line that does not parse stays in the meta box after a
  save instead of being dropped, and facts whose id another post uses stay too.
- Conformance submodule: `check_site.py` exits with 2 when it finds no
  Documents, instead of passing.
- Incomplete records (a post without an author) claimed L4; they now claim L1,
  and the audit endpoint claims the lowest level among its documents instead
  of L4 whenever all were signed.
- Multisite: publishing on any site but the one the plugin was activated on
  crashed WordPress (missing tables). Network activation, new sites and a
  fallback in `DocumentRepository::ensure` now create them.
- Sites below the host root (subdirectory installs, subdirectory multisite
  sites) claim L3 at most, since `/.well-known` at the host root does not list
  their documents.
- Pages were served unsigned without any warning when the key directory was
  missing or the key unusable; `wp cps sign-all` reported each page as
  "rendered but not signed" instead of naming the cause. It now stops early.
- Block editor: "This save is a substantive revision" and "Confirm the content
  as still accurate" stayed ticked after saving, so the next save counted as
  substantive again. Both are cleared after each save, and the box shows the
  current dates (new read-only REST field `cps_provenance`, edit context).
- Theme: the hero stamp claimed "Signed L4" as fixed text. It now shows the
  level the audit endpoint claims for the site, and the hero record card is
  labelled as an example.
- `wp cps sign-all` is registered under the name the documentation uses
  (it was `sign_all`).

### Verified

- PHP 8.4 (`Dom\HTMLDocument`), MariaDB 11.8, nginx: `php tests/run.php`
  (84 checks), `verify_site.py`, `check_endpoint.py`, `check_site.py` (L4).
- PHP 8.1 and 8.2 (`masterminds/html5`): the same checks pass, and the content
  hashes of the demo pages are identical to those under PHP 8.4.
  Details in `docs/ARCHITECTURE.md`.
