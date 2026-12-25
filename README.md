# Lapis CMS Plugin Registry

The community and official plugin directory for [Lapis CMS](https://lapis-cms.dev).

To list a plugin, [submit a form or open a pull request](#submitting-a-plugin). Each plugin has one file at `plugins/<vendor>/<package>.json`.

The registry checks Packagist daily and after each push to `main`. It publishes the version, compatibility, license and download count for each package here:

- **Directory:** https://lapis-cms.dev/plugins
- **Feed:** https://lapis-cms.github.io/plugins/registry.json

## Submitting a plugin

Your plugin must be published on [Packagist](https://packagist.org/) and require `lapis/cms` in its `composer.json`.

### Option 1: Issue form

Open a [Submit a plugin](../../issues/new?template=submit-plugin.yml) issue and fill in the fields. A GitHub Action validates your package against Packagist and opens a pull request automatically.

### Option 2: Pull request

1. Create `plugins/<vendor>/<package>.json` matching [`schema.json`](schema.json):

   ```json
   {
       "package": "acme/lapis-forms",
       "title": "Forms",
       "category": "content",
       "summary": "A contact form block with spam protection and CSV export.",
       "extends": ["block", "settings", "events"],
       "repository": "https://github.com/acme/lapis-forms",
       "docs": "https://github.com/acme/lapis-forms#readme",
       "keywords": ["forms", "contact"]
   }
   ```

2. Required fields: `package`, `title`, `category` (`content`, `seo`, `privacy`, `frontend`, `editor`, `integrations`), `summary`.
3. Optional fields: `extends` (`block`, `panel`, `settings`, `table`, `page`, `component`, `middleware`, `editor`, `events`, `command`, `page-type`), `repository`, `docs`, `demo`, `keywords`.
4. Open a pull request. CI checks the manifest against `schema.json` and Packagist.

## Local scripts

Requires PHP 8.5+ with no Composer dependencies:

```bash
php bin/validate.php                  # validate all manifests locally
php bin/validate.php --packagist      # also verify packages on Packagist
php bin/build.php --offline           # build dist/registry.json without network
php bin/build.php                     # build dist/registry.json with Packagist metadata
```
