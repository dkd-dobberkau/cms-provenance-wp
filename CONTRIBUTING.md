# Contributing

Thanks for helping. This plugin implements the
[Content Provenance Specification](https://github.com/dkd-dobberkau/content-provenance-spec);
when the code and the specification disagree, the specification wins, and the
conformance suite decides.

## Set up

Requirements: DDEV and Docker.

```bash
git clone --recurse-submodules <repository-url> cms-provenance-wp
cd cms-provenance-wp
ddev start
ddev setup             # WordPress, plugin, theme, key outside the docroot, signed pages
ddev demo-content      # optional: the pages of demo.cms-provenance.org
```

The site is at https://cms-provenance-wp.ddev.site (admin / admin).
If you cloned without submodules: `git submodule update --init`.

## Before you open a merge request

Run the tests and the conformance checks against your local site:

```bash
ddev exec php tests/run.php
ddev wp eval-file tests/wordpress/classic-editor-facts.php
cd tests/conformance/reference/python
uv run python verify_site.py   https://cms-provenance-wp.ddev.site/ --insecure
uv run python check_endpoint.py https://cms-provenance-wp.ddev.site/ --insecure
uv run python check_site.py    https://cms-provenance-wp.ddev.site/ --insecure
uv run python check_facts.py   https://cms-provenance-wp.ddev.site/ --insecure
```

All six must pass. A change that alters the canonical text, the hash or the
signature must still reproduce every vector in `tests/conformance/vectors`
byte for byte.

## Rules

- `src/Canonicalization` and `src/Signing` must not depend on WordPress.
- Private keys never go into the repository, the database or a response.
  `.keys/` is ignored; keep it that way.
- Templates of the theme keep exactly one `<main>`. Anything that differs per
  request belongs outside it or carries `data-cps-ignore`.
- A stored signature is reused while the page's HTML and record stay the same; the plugin version is part of the record, so a release invalidates it. When you change how records are built without changing the version, empty the cache: `ddev mysql -e "TRUNCATE wp_cps_signatures"`.
- Record what you verified, and what you did not, in `docs/ARCHITECTURE.md`.
- Add an entry to `CHANGELOG.md` under "Unreleased".
- Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/)
  (`feat:`, `fix:`, `docs:`, `test:` …).

## License

By contributing you agree that your contribution is licensed under
GPL-2.0-or-later (see `LICENSE`). Bundled fonts keep their own license
(SIL OFL 1.1, see `themes/provenance-paper/readme.txt`).
