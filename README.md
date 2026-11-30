# CMS Provenance for WordPress

Verifiable provenance for WordPress content, following the [Content Provenance Specification](https://github.com/dkd-dobberkau/content-provenance-spec) (draft 0.4, [cms-provenance.org](https://cms-provenance.org)).

**Status: 0.3.0-dev, M2.** All four layers work: provenance record, Ed25519 signature, facts and audit endpoint. A site reaches **L4**, with or without facts.

## What it does

- Creates a provenance record when a post or page is first published: stable identifier, immutable first publication time, last *substantive* revision, optional `maintainedDate`, author URI, sources.
- Emits the record as JSON-LD and signs it with Ed25519. The signature covers the rendered text of the page.
- Serves `/.well-known/content-provenance`, `/keys`, `/keys/{keyId}` and `/facts/{factId}`.
- Lets editors mark facts: quoted words in the text with a subject, predicate, object, evidence and confidence. They go into the signed record as `claim`, the words get a `#fact-{id}` anchor, and each fact is served as a W3C Web Annotation.
- Editors choose per save whether it is a substantive revision, and can confirm content as still accurate, in the **Provenance** panel of the block editor (a meta box in the classic editor).

## Requirements

PHP 8.1+, WordPress 6.4+, `ext-sodium`, `ext-mbstring`. On PHP < 8.4 the HTML5 parser from `masterminds/html5` is used.

## Install

For a site in DDEV, follow [docs/INSTALL-DDEV.md](docs/INSTALL-DDEV.md) step by step.

```bash
composer install --no-dev
```

In `wp-config.php`, point the key directory **outside the web root**:

```php
define('CMS_PROVENANCE_KEY_DIR', '/var/lib/wordpress-keys');
```

Activate the plugin (it creates the tables and the first key), then:

```bash
wp cps backfill            # records for existing posts and pages (--dry-run to preview)
wp cps sign-all            # render every page anonymously so that it gets signed
wp cps keys list           # also: generate, rotate
wp cps check               # usable key outside the web root, reachable audit endpoint; exit 1 if not
```

Without a usable key the plugin still serves every page, but unsigned (L2). Site Health and an admin notice say so, and `wp cps sign-all` stops with the reason.

Back up the key directory. Without the private key no new signatures can be made; with a lost key, published signatures still verify against the public key that is already published.

Make sure the web server passes `/.well-known/content-provenance` to WordPress. On nginx:

```nginx
location ^~ /.well-known/content-provenance { try_files $uri /index.php?$args; }
```

PHP's built-in server answers 404 for this path, because it treats the dot in `.well-known` as a file extension. Start it with the router in `ci/router.php`: `php -S 127.0.0.1:8080 -t wordpress ci/router.php`.

## Uninstall

Deleting the plugin in wp-admin removes what can be rebuilt: the signature cache, the plugin's options and the stored fact problems. The provenance records (`cps_documents`), facts, sources and author identities stay. A document's identifier and first publication time must not change, and after a reinstall every post keeps them. To remove everything the plugin stored, add this to `wp-config.php` before deleting the plugin:

```php
define('CMS_PROVENANCE_DELETE_RECORDS_ON_UNINSTALL', true);
```

The key directory is never deleted: it verifies the signatures already published. On a network, deleting a site drops that site's provenance tables.

## Check a site

With the [conformance repository](https://github.com/dkd-dobberkau/content-provenance-conformance):

```bash
python verify_site.py https://example.org/    # hashes and signatures
python check_endpoint.py https://example.org/ # Section 3.4
python check_site.py https://example.org/     # level per document
```

## Develop

### Local site with DDEV

```bash
ddev start
ddev setup                 # or: ddev setup --locale=en_US
ddev demo-content          # optional: the five pages of demo.cms-provenance.org
```

`ddev demo-content` rebuilds the content of the TYPO3 demo from `demo/`: five pages with their sources, the fact markup (`span.cps-fact#fact-…`) and the C2PA-signed image, served unchanged. It also stores the 14 facts of the TYPO3 demo, so the records carry `claim` lists and `/facts/{id}` answers. One sentence about a TYPO3-only feature (C2PA check on upload) is reworded, because this plugin does not check images.

`ddev setup` downloads WordPress into `wordpress/`, links the plugin and the `themes/provenance-paper` theme into it, keeps the signing key in `.keys/` outside the docroot, installs the site, activates both, and signs every page. It is safe to run again. The site is at https://cms-provenance-wp.ddev.site (admin / admin). PHP 8.4, MariaDB 11.8 and nginx, with the `.well-known` rule from above in `.ddev/nginx/`.

The script removes the `#ddev-generated` marker from `wp-config.php`. Otherwise DDEV rewrites the file on each restart, drops `CMS_PROVENANCE_KEY_DIR`, and pages are served unsigned.

### Tests

```bash
git submodule update --init   # tests/conformance: vectors and reference tools
ddev exec php tests/run.php    # Annex A vectors, key store, sign/verify round trip
ddev wp eval-file tests/wordpress/classic-editor-facts.php   # needs the site
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for the conformance checks to run before a merge request.

### CI

`.github/workflows/ci.yml` (GitHub Actions) and `.gitlab-ci.yml` run the same jobs: the tests on PHP 8.1 to 8.4; a WordPress site with the demo content on PHP 8.1 and 8.4 (both parser paths), signed and checked by the four conformance checks (signatures, endpoint, levels, facts); and a Trivy scan of `composer.lock` and the checks' `uv.lock`. The steps live in `ci/` (`prepare-php-image.sh`, `conformance.sh`, `router.php`), so another CI only needs to call them. `renovate.json` configures dependency updates; updates of the conformance submodule are never merged automatically.

### Release

Set the version in the header of `cms-provenance.php` (and `CMS_PROVENANCE_VERSION`), date the CHANGELOG section, then push an annotated tag:

```bash
git tag -a v1.2.3 -F release-notes.md && git push origin v1.2.3
```

`.github/workflows/release.yml` builds the ZIP with `ci/build-zip.sh` (committed files plus `vendor/` without dev packages), runs the tests against it on PHP 8.1, and publishes a GitHub release with the ZIP and its SHA-256. The tag message becomes the release text, and a tag that does not match the version header fails the build. `ci/build-zip.sh v1.2.3` builds the same ZIP locally into `dist/`.

`src/Canonicalization` and `src/Signing` are independent of WordPress and are checked byte for byte against the conformance vectors. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for decisions, what was verified, known limits and the roadmap.

## Hooks

| Filter | Purpose |
| --- | --- |
| `cms_provenance_post_types` | Post types that carry records, default `post`, `page` |
| `cms_provenance_record_type` | schema.org type of the record |
| `cms_provenance_expose_author_name` | Return `false` to publish the author URI without a name |
| `cms_provenance_page_size` | Entries per page of the audit listing, default 100 |
| `cms_provenance_should_sign` | Return `false` to leave the current rendering unsigned, for output that varies per visitor |
| `cms_provenance_endpoint_enabled` | Return `false` to hand `/.well-known/content-provenance` back to WordPress (usually a 404). The endpoint answers on `init`, before plugins that require a login for the whole site run: such a site must turn it off here, as it does for the REST API |

## Facts

In the block editor: select the words in the text, open the formatting menu of the block toolbar and choose **Fact**. A new fact quoting those words opens in the **Provenance** panel of the document sidebar; fill in subject, predicate, object and, optionally, evidence, confidence and a validity period. The text itself is not changed. Facts and sources are saved with the post.

A predicate without a scheme is a schema.org term. The object is a literal, or a URI when "The object is a URI" is on. Confidence is `measured`, `estimated` or `asserted`. Fact ids must be unique across the site, because `/facts/{id}` names no page. The server checks every fact when the post is saved; a fact that is incomplete or uses a taken id stays in the panel with the problem shown above the list, and is not published until it is fixed.

In the classic editor the same data is a meta box, one line per fact:

```text
id | quoted words | subject URI | predicate | object | evidence URI | confidence | valid from | valid until
louvre-city | Paris | https://en.wikipedia.org/wiki/Louvre | containedInPlace | <https://en.wikipedia.org/wiki/Paris> | https://en.wikipedia.org/wiki/Louvre | asserted
```

An object in angle brackets is a URI.

The stored text is not changed. On output the first occurrence of the quoted words is wrapped in `<span id="fact-{id}">`, which leaves the canonical text and the signature unchanged; the typographic form WordPress shows (`it’s` for `it's`) is found as well. The quote must lie within one paragraph without formatting in between, otherwise it is not anchored and the annotation identifies it by its text only. A fact whose words are not on the page is left out of the record and its annotation answers 404, so the record never claims what a verifier cannot find.

Mark text that differs per request inside the content root (greetings, counters) with `data-cps-ignore`; mark the editorial region with `data-cps-content` if the theme has no `<main>`.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). The fonts bundled with the theme are licensed under the SIL Open Font License 1.1; see [themes/provenance-paper/readme.txt](themes/provenance-paper/readme.txt).
