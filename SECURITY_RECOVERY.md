# Password and privileged-request hardening

The public forgot-password page is now informational only. It does not accept a username and password, issue a token, send mail/SMS, or update accounts.
Users must contact an authorized VMS administrator through an existing verified support route and prove identity out of band. No new recovery provider has been connected. Never request or send an existing password over email or messaging.

## Before deployment

- The existing users.password column must support a secure password hash (at least VARCHAR(255)) using a transactional table such as InnoDB. A trusted database operator must check the schema privately and back up/assess it before a production migration. Do not copy or publish the user database or print plaintext passwords.
- Accounts stored with supported PHP password hashes authenticate using password_verify. Plaintext accounts are denied by default. A trusted administrator can arrange an approved, temporary migration window only after verifying the schema and data format: set VMS_ALLOW_LEGACY_PASSWORDS=1 in the application's private environment. On a verified successful legacy login, the credential is hashed and upgraded with a conditional prepared statement. Turn the flag off after the approved migration. Recognisable encoded hash formats are not treated as plaintext. Prefer operator-provisioned fresh hashes after identity verification in a separately reviewed recovery procedure. No real migration is being performed here.
- Existing sessions from the old login implementation must sign in again on the guarded pages. Production configuration, session-store cleanup, migration and deployment need separate operator review. A verified self-service reset workflow is deferred.

Reports, exports and charts share an ISO calendar-date validator and prepared date filters. Login uses parameter binding and regenerates authenticated session IDs. The normal add visitor, check-out, and QR generation forms submit POST requests with a session CSRF token and enforce admin/gate-admin permissions at their handlers. Test only using disposable synthetic records. Other privileged state-changing pages and uploaded-file storage findings remain outside this patch.

Run the isolated helper regression checks with PHP 7.4+ using: php tests/security_helpers.php. Database-driven regression tests must use a disposable fixture schema, never actual visitor records.
