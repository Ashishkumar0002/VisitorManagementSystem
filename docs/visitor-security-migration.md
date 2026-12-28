# Visitor workflow and private upload rollout (review before deployment)

These are code changes, not a completed data migration. Do not apply the
migration to a live or historical database without the owner's separate approval.

## Pre-registration: approval is not arrival

- Admin or office staff approve a pending request on or before its scheduled date.
- Admin or gate staff check in an approved visitor only on the scheduled date,
  after the person actually arrives. Neither page views nor GET parameters change
  the database. POST actions require a session, authorized role and CSRF token.
- Both tables must be InnoDB, and server/database timezone must reflect the site's
  intended visit calendar. Apply the reviewed `visitor-security-migration.sql`
  for the new nullable approval timestamp and unique registration link.
  Check the actual schema first, especially primary-key type, column sizes and
  existing indexes. Do not assume the synthetic fixture matches old databases.
- Older APPROVED rows have a NULL approval timestamp: the old behavior might
  already have created an IN visitor. They remain blocked from check-in until
  a private operator reconciliation. PENDING rows are eligible for the new approval.
  No automated historical rewrite or duplicate visit creation.
- Rollout order: privately back up database, validate schema and test migration
  against a dummy/staging database, apply reviewed migration, then deploy code.
  If the migration is missing or tables are not transactional, mutations fail
  closed. Keep new columns during a code rollback until an operator reviews new
  visit links; rolling back to the old approval route would reintroduce unsafe
  auto-check-ins.

## Private upload storage

- Optional visitor photos and ID images accept JPEG/PNG; visitor documents accept
  JPEG/PNG/PDF. Files are limited to 5 MiB each; set PHP's file/post limits to
  permit the desired aggregate request size. Actual content is inspected, not
  browser MIME or the original filename.
- New files use random names, are never served inline, and live outside both the
  webroot and project checkout. Set `VMS_PRIVATE_UPLOAD_DIR` to a persistent,
  dedicated absolute location whose parent already exists. If it is not set,
  the application attempts an owner-only sibling directory outside the known
  document/application root; if the server cannot create it, uploads fail closed.
  On Unix, owner-only directory/file permissions are required; on Windows,
  restrict ACLs to the service account and designated operators. Back up/retain
  files privately. Never map this directory to an Apache/Nginx alias or a
  static-hosting path. Configure server/proxy limits; MIME validation is not
  malware scanning. An approved scanner may be added separately.
- Only admin and gate admin can download a new file using the visitor ID and
  fixed file type. The database stores an opaque token, not a public URL; no
  raw/untrusted path is used. This does not grant access to office or HOD roles.
- The history page stops linking legacy public paths. New Apache deny rules in
  both legacy upload directories block direct access only where overrides are
  enabled; explicitly configure equivalent server-level denies (including
  any aliases) and verify unauthenticated direct requests return 403/404 before
  deployment. No automatic read, copy, delete, or migration of any existing
  upload. Privately reconcile legacy files and database paths with the owner,
  and do not assume older copies or repository history have been secured.

## CSV export

Text cells with leading spreadsheet formula triggers (including hidden
whitespace and certain Unicode variants) are prefixed with an apostrophe before
normal CSV escaping. Ordinary text and numeric IDs remain unchanged; a leading
plus in a legitimate international number is preserved as literal text rather
than interpreted as an expression. Some CSV readers may display the apostrophe.
CSV is not a universally safe long-term interchange format: spreadsheet
re-export or manual editing can change interpretation. Keep this safeguard and
use a typed spreadsheet export if exact cell types are required later.

## Synthetic verification

- Lint PHP source with `php -l`.
- `python3 tests/security_batch_cgi.py --help`: real PHP-CGI request parsing,
  multipart upload/storage/download/role/CSRF routes and CSV serialization with
  a synthetic, socket-free SQL adapter. It does not test the live database.
- `python3 tests/security_batch_sql_bootstrap.py --help`: actual MariaDB engine
  checks of migration, prepared SQL, rollback and uniqueness with a fresh data
  directory and bootstrap mode; no PHP connection or concurrency test.
- `python3 tests/synthetic_security_batch.py --help`: end-to-end real PHP HTTP
  server plus fresh socket-only MariaDB instance, including concurrent check-in.
  Run on an isolated host that permits Unix and loopback sockets before rollout.
  Never point these tests at a real configuration or database.
