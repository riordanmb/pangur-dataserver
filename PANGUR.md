# What Pangur changed

This repository starts from Zotero's commit `9a9d1f1` (9 October 2026). Everything after
that commit was added for Pangur, between August 2026 and January 2027.

## Changes to the dataserver

- **Storage backends chosen for each library** (`model/StorageBackends.inc.php`,
  `model/Storage.inc.php`, `model/StorageFileInfo.inc.php`, `model/FullText.inc.php`,
  `controllers/ItemsController.php`, `misc/master.sql`, `misc/db-updates/2026-09-10`).
  Files and full text can live in any S3-compatible store, and two libraries can use
  different ones. Cloudflare R2 has no form upload, so a library there is given a
  presigned PUT instead.
- **Uploads that stricter S3 servers accept** (`model/Storage.inc.php`,
  `model/StorageBackends.inc.php`). The upload policy's size range is made of whole
  numbers, its slashes are not escaped, its expiry time always has two digits for the
  hour, and the form ends with a line break.
- **Limits for one trusted caller** (`controllers/ApiController.php`,
  `model/Storage.inc.php`). Only Pangur's own API calls this server, so the limits on
  rate, concurrent requests and queued uploads are higher. Queued uploads older than a
  day are cleared.
- **A request's concurrency slot is released however the request ends**
  (`controllers/ApiController.php`). Some requests ended without releasing it, and a few
  of them together locked a user out for a minute.
- **No DynamoDB where none is configured** (`model/Libraries.inc.php`). An empty
  `FULLTEXT_INDEXING_TABLE` turns off the index state kept there.
- **An S3 endpoint over plain HTTP** (`include/header.inc.php`, `model/Storage.inc.php`),
  for a store on a private network.
- **Full text is deleted from every store** (`model/FullText.inc.php`,
  `model/StorageBackends.inc.php`). A library that changed store left the full text it had
  written before on the old one when an item or the library was deleted.
- **The size of an upload is checked however it is registered**
  (`controllers/ItemsController.php`). The older `update=` form skipped the check that a
  presigned PUT needs.
- **A citation style is a short name or an address on zotero.org** (`model/Cite.inc.php`).
  Any other address was passed to the citation server, which would fetch it.
- The `zotero-schema` submodule is at a newer commit.

Four of these began as patches by foxsen in
[zotero-selfhost](https://github.com/foxsen/zotero-selfhost): the higher rate limit, the
settings for a local S3 server, a line of debugging for it, and file addresses over HTTP.

## What is in `pangur/`

The files that build and set up the server: a `Dockerfile`, a `docker-compose.yml`, the
settings, and a script that makes the databases. They are templates. Every password and
key comes from `pangur/.env`, which you write yourself. `www.sql` stands in for the
database of zotero.org's website, which Zotero does not publish.

Search inside full text is off, as there is no Elasticsearch here.

## Running it

You need Docker and an S3-compatible store with two buckets, `zotero` and
`zotero-fulltext`.

```
git clone https://github.com/riordanmb/pangur-dataserver.git
git clone https://github.com/riordanmb/pangur-citeproc-js-server.git
(cd pangur-citeproc-js-server && git submodule update --init csl-locales)
cd pangur-dataserver
git submodule update --init
cd pangur
cp .env.example .env     # then fill it in
docker compose up -d --build
docker compose exec app /var/www/zotero/pangur/init.sh
```

`init.sh` deletes and recreates the databases, so run it once, on a new stack. Then make
an API key for user 1, with the super user's name and password from `.env`:

```
curl -u "$API_SUPER_USERNAME:$API_SUPER_PASSWORD" -H 'Content-Type: application/json' \
  -d '{"name":"main","access":{"user":{"library":true,"notes":true,"write":true,"files":true}}}' \
  http://localhost:8080/users/1/keys
```

A further store is one more entry in `STORAGE_BACKENDS`, which is JSON on one line:

```
{"r2": {"kind": "r2", "endpoint": "https://ACCOUNT.r2.cloudflarestorage.com", "region": "auto", "access_key": "...", "secret_key": "...", "buckets": {"files": "zotero-files", "fulltext": "zotero-fulltext"}}}
```

`libraries.storageBackend` names the store a library writes to. An empty value means
`minio`, which is the store described by the `S3_*` settings, whatever server it is.

## Licence

The GNU Affero General Public License, version 3, as Zotero's original: see
[COPYING](COPYING), which also gives the copyright notice of the Corporation for Digital
Scholarship. Pangur's changes are Copyright © 2026 Pangur, under the same licence.
The image also fetches Zend Framework 1 (New BSD licence) and Zotero's
[tinymce-clean-server](https://github.com/zotero/tinymce-clean-server), which is
unmodified. The `zotero-schema` submodule is a link to Zotero's own repository. It is
not copied here.
