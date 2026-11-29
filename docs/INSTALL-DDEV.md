# Install CMS Provenance in a DDEV project

This guide installs the released plugin ZIP into a WordPress site that runs in [DDEV](https://ddev.com). At the end, every page is signed, the audit endpoint answers and the site reaches L4.

To work on the plugin itself, use the DDEV setup of this repository instead (`ddev setup`, see the README, "Develop").

Tested with DDEV 1.25, nginx-fpm, PHP 8.4, MariaDB and WordPress 7.1.

## What the plugin needs from DDEV

| Need | Why | Where in this guide |
| --- | --- | --- |
| A key directory outside the docroot | The private signing key must never be served | Step 2 |
| A `wp-config.php` that DDEV does not rewrite | DDEV regenerates the file while it carries `#ddev-generated` and drops `CMS_PROVENANCE_KEY_DIR` | Step 2 |
| An nginx rule for `/.well-known/content-provenance` | DDEV's nginx config denies paths that start with a dot | Step 3 |
| Pretty permalinks | Records name the permalink of each page | Step 4 |

## 1. A WordPress project

New project. Use a docroot below the project root (here `web`), so the key directory can sit next to it:

```bash
mkdir my-site && cd my-site
ddev config --project-type=wordpress --docroot=web
ddev start
ddev wp core download
ddev wp core install --url='$DDEV_PRIMARY_URL' --title='My site' \
    --admin_user=admin --admin_password=admin --admin_email=admin@example.org --skip-email
```

For an existing project, run `ddev describe` and note the docroot. If it is the project root, use variant B in step 2.

## 2. Key directory and wp-config.php

The plugin keeps the private key in files, never in the database. Point `CMS_PROVENANCE_KEY_DIR` at a directory the web server does not serve.

First, take `wp-config.php` out of DDEV's hands. Otherwise the next `ddev restart` rewrites the file and the key setting is lost:

```bash
sed -i.bak '/#ddev-generated/d' web/wp-config.php && rm web/wp-config.php.bak
```

DDEV keeps its database settings in `wp-config-ddev.php`, which `wp-config.php` still includes.

**A: docroot below the project root (`web`).** The key directory goes into the project root:

```bash
ddev exec 'mkdir -p /var/www/html/.cps-keys && chmod 700 /var/www/html/.cps-keys'
ddev wp config set CMS_PROVENANCE_KEY_DIR /var/www/html/.cps-keys
echo '.cps-keys/' >> .gitignore
```

The directory is part of the project folder on your machine, so the key survives `ddev restart` and `ddev delete`. Never commit it.

**B: docroot is the project root.** Every directory of the project is served, so the key goes into a Docker volume. Create `.ddev/docker-compose.cps-keys.yaml`:

```yaml
# CMS Provenance: signing keys in a volume, outside the docroot and the project mount.
services:
  web:
    volumes:
      - cps-keys:/var/lib/cps-keys
volumes:
  cps-keys:
```

The volume starts out owned by root. Hand it to the web user on every start with `.ddev/config.cps-keys.yaml`:

```yaml
# CMS Provenance: the key volume starts out owned by root.
hooks:
  post-start:
    - exec: sudo chown "$(id -u):$(id -g)" /var/lib/cps-keys && sudo chmod 700 /var/lib/cps-keys
```

Then:

```bash
ddev restart
ddev wp config set CMS_PROVENANCE_KEY_DIR /var/lib/cps-keys
```

The key then lives only in the volume `ddev-<project>_cps-keys`. The volume survives `ddev restart` and `ddev stop`, but **`ddev delete` removes it, and the private key with it**. Back the key up before you delete the project (see "Back up the key").

## 3. nginx rule for the audit endpoint

Create `.ddev/nginx/cms-provenance.conf`. The folder does not exist in a new project:

```bash
mkdir -p .ddev/nginx
cat > .ddev/nginx/cms-provenance.conf <<'EOF'
# CMS Provenance: pass the audit endpoint to WordPress.
# ^~ wins over the rule in DDEV's nginx config that denies dot paths.
location ^~ /.well-known/content-provenance { try_files $uri /index.php?$args; }
EOF
ddev restart
```

Without this rule the endpoint answers 403, and `wp cps check` reports that in step 5.

## 4. Install and activate the plugin

```bash
ddev wp rewrite structure '/%postname%/'
ddev wp plugin install https://github.com/dkd-dobberkau/cms-provenance-wp/releases/download/v0.2.0/cms-provenance-0.2.0.zip --activate
```

Each release lists its ZIP and SHA-256 at <https://github.com/dkd-dobberkau/cms-provenance-wp/releases>. To install a downloaded ZIP, copy it into the project folder and pass the path inside the container, for example `ddev wp plugin install /var/www/html/cms-provenance-0.2.0.zip --activate`.

Activation creates the tables and the first signing key. Optionally activate the bundled block theme as well, which shows each page's record:

```bash
ddev exec 'ln -sfn ../plugins/cms-provenance/themes/provenance-paper web/wp-content/themes/provenance-paper'
ddev wp theme activate provenance-paper
```

With docroot variant B, the path is `wp-content/themes/provenance-paper` without `web/`.

## 5. Sign and check

```bash
ddev wp cps keys list     # one active key
ddev wp cps backfill      # records for posts and pages published before the plugin
ddev wp cps sign-all      # renders every page anonymously, which signs it
ddev wp cps check         # exit 0: key outside the docroot, endpoint reachable
```

`wp cps check` prints one line per check:

```text
signing key     good   Pages are signed with an active key. ...
audit endpoint  good   The audit endpoint is reachable. ...
Success: Pages can be signed and verified.
```

Open `https://<project>.ddev.site/.well-known/content-provenance`. The listing should claim `"cpsConformance":4`.

To verify the site from outside, use the tools of the [conformance repository](https://github.com/dkd-dobberkau/content-provenance-conformance). Python must trust DDEV's local certificate authority:

```bash
export SSL_CERT_FILE="$(mkcert -CAROOT)/rootCA.pem"
uv run python verify_site.py https://<project>.ddev.site/     # every page: valid
uv run python check_site.py https://<project>.ddev.site/      # reaches L4 Citable
```

## Back up the key

Without the private key, no new signatures can be made. Signatures already published still verify against the public key. Back the directory up:

```bash
# Variant A: the folder .cps-keys in the project root, like any file
# Variant B: from the volume
ddev exec 'tar -C /var/lib/cps-keys -czf /var/www/html/cps-keys-backup.tar.gz .'
```

Keep the backup out of Git and out of the docroot. Delete the copy in the project folder once it is stored safely.

## Update

```bash
ddev wp plugin install <URL of the new ZIP> --force
ddev wp cps check
```

The tables, the records and the key stay. Pages are signed again when they are next viewed, or right away with `ddev wp cps sign-all`.

## Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| `audit endpoint critical … HTTP 403` | The nginx rule is missing or DDEV was not restarted | Step 3, then `ddev restart` |
| `signing key critical … No active signing key` after a restart | DDEV rewrote `wp-config.php`, or the key directory is empty | Remove `#ddev-generated` (step 2), set the constant again, restore the key from the backup |
| `wp cps keys generate` stops with "Cannot create key directory" or "Cannot lock key directory" | The key directory is not writable (variant B without the hook) | Add the `post-start` hook of step 2, then `ddev restart` |
| `wp cps keys generate` stops with "An active key exists" | The site has a key already | Keep it, or replace it with `ddev wp cps keys rotate` (0.2.0 showed a "critical error" here) |
| `check` says the key lies inside the web root | `CMS_PROVENANCE_KEY_DIR` is below the docroot, or not set (fallback `wp-content/cps-keys`) | Variant A or B of step 2 |
| Pages stay unsigned for logged-in users | By design: only anonymous renderings are signed | Check in a private window or with `curl` |
| Changes do not show up on macOS | Mutagen has not synced yet | `ddev mutagen sync` |
