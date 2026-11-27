# CMS Provenance for WordPress

Verifiable provenance for WordPress content, following the [Content Provenance Specification](https://github.com/dkd-dobberkau/content-provenance-spec) (draft 0.4, [cms-provenance.org](https://cms-provenance.org)).

**Status: 0.1.0-dev, M1.** Layers 1, 2 and 4 work (provenance record, Ed25519 signature, audit endpoint). Layer 3 (facts) is not built. A site reaches **L4** without facts, as the spec allows.

## What it does

- Creates a provenance record when a post or page is first published: stable identifier, immutable first publication time, last *substantive* revision, optional `maintainedDate`, author URI, sources.
- Emits the record as JSON-LD and signs it with Ed25519. The signature covers the rendered text of the page.
- Serves `/.well-known/content-provenance`, `/keys` and `/keys/{keyId}`.
- Editors choose per save whether it is a substantive revision, and can confirm content as still accurate.

## Requirements

PHP 8.1+, WordPress 6.4+, `ext-sodium`, `ext-mbstring`. On PHP < 8.4 the HTML5 parser from `masterminds/html5` is used.

## Install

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

`ddev demo-content` rebuilds the content of the TYPO3 demo from `demo/`: five pages with their sources, the fact markup (`span.cps-fact#fact-…`) and the C2PA-signed image, served unchanged. Two sentences that describe TYPO3-only features (fact panel, C2PA check on upload) are reworded, because this plugin does not have them yet. Facts stay in the text but are not yet in the record (Layer 3).

`ddev setup` downloads WordPress into `wordpress/`, links the plugin and the `themes/provenance-paper` theme into it, keeps the signing key in `.keys/` outside the docroot, installs the site, activates both, and signs every page. It is safe to run again. The site is at https://cms-provenance-wp.ddev.site (admin / admin). PHP 8.4, MariaDB 11.8 and nginx, with the `.well-known` rule from above in `.ddev/nginx/`.

The script removes the `#ddev-generated` marker from `wp-config.php`. Otherwise DDEV rewrites the file on each restart, drops `CMS_PROVENANCE_KEY_DIR`, and pages are served unsigned.

### Tests

```bash
git submodule update --init   # tests/conformance: vectors and reference tools
ddev exec php tests/run.php    # Annex A vectors, key store, sign/verify round trip
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for the conformance checks to run before a merge request.

### CI

`.gitlab-ci.yml` runs the tests on PHP 8.1 to 8.4, then builds a WordPress site with the demo content on PHP 8.1 and 8.4 (both parser paths), signs it and runs the three conformance checks against it, and scans `composer.lock` and the checks' `uv.lock` with Trivy. The steps live in `ci/` (`prepare-php-image.sh`, `conformance.sh`, `router.php`), so another CI only needs to call them. `renovate.json` configures dependency updates; updates of the conformance submodule are never merged automatically.

`src/Canonicalization` and `src/Signing` are independent of WordPress and are checked byte for byte against the conformance vectors. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for decisions, what was verified, known limits and the roadmap.

## Hooks

| Filter | Purpose |
| --- | --- |
| `cms_provenance_post_types` | Post types that carry records, default `post`, `page` |
| `cms_provenance_record_type` | schema.org type of the record |
| `cms_provenance_expose_author_name` | Return `false` to publish the author URI without a name |
| `cms_provenance_page_size` | Entries per page of the audit listing, default 100 |

Mark content that differs per request inside the page (nonces, greetings) with `data-cps-ignore`; mark the editorial region with `data-cps-content` if the theme has no `<main>`.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). The fonts bundled with the theme are licensed under the SIL Open Font License 1.1; see [themes/provenance-paper/readme.txt](themes/provenance-paper/readme.txt).
