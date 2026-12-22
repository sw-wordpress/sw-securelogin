# Development checks

Install development dependencies with `composer install`, then run:

```sh
composer validate --strict
composer lint
composer cs
composer analyse
composer test
composer audit --locked --no-dev
```

`composer test` is isolated from WordPress. Integration tests use an actual disposable
WordPress site and database, not the development site's configuration. They require
PHP mysqli and the installed Composer development dependencies. The bootstrap refuses
any database name other than `swsl_m0_test` or prefix other than `swsltest_`.
Never point it at a site containing valuable data. It creates/drops a fixture table,
resets plugin options, creates/destroys a test session, and toggles plugin activation.
Run against a fresh database, without other plugins or persistent caching drop-ins.

With a disposable MySQL/MariaDB server available, install WordPress with WP-CLI:

```sh
export SWSL_TEST_WORDPRESS=/tmp/swsl-test-wordpress
wp core download --path="$SWSL_TEST_WORDPRESS" --version=6.7
wp config create --path="$SWSL_TEST_WORDPRESS" --dbname=swsl_m0_test --dbprefix=swsltest_ --dbuser=YOUR_TEST_DB_USER --dbhost=YOUR_TEST_DB_HOST --prompt=dbpass
wp core install --path="$SWSL_TEST_WORDPRESS" --url=http://swsl.test --title='Securelogin integration' --admin_user=swsl-test-admin --admin_password=swsl-disposable-test-password --admin_email=test@example.org --skip-email
ln -s "$PWD" "$SWSL_TEST_WORDPRESS/wp-content/plugins/sw-securelogin"
wp plugin activate sw-securelogin --path="$SWSL_TEST_WORDPRESS"
composer test:integration
```

Create the dedicated database before installation. These admin credentials are fixtures
for a local disposable site only. CI provisions MySQL 8.0 / WordPress 6.7 / PHP 8.2 and
MariaDB 11.4 / latest WordPress / PHP 8.3. The local verification used WordPress 6.7,
PHP 8.2/8.3 and MariaDB 11.1.3; current M3 CI matrix verification is recorded in
[RELEASE.md](RELEASE.md#merged-m3-remote-verification).

Virtual-authenticator tests cover enrollment, passkey login and existing-passkey
reauthentication. M3 also verifies compatibility boundaries, actual multisite refusal
and release ZIP smoke tests; physical devices and additional browsers remain open.

# Mozart build and isolation tests

Requirements on the build machine: PHP 8.2+, Composer, Bash and Docker access.
WordPress installations do not need Docker or Mozart.

```sh
composer test:mozart
composer build:prefixed
```

The configuration follows sw-backupit, with Mozart pinned to the Docker image
`coenjacobs/mozart:1.2.3`. Production dependencies use the namespace
`SW\Securelogin\Dependencies\` in `vendor-prefixed/`. The complete staged plugin is
written to `build/sw-securelogin/`; source files and development dependencies remain
unchanged. The bootstrap registers the plugin's own PSR-4 classes on the generated
loader. No original vendor directory or development tooling is shipped in that tree.

The isolated fixture test installs one local synthetic dependency with Packagist
disabled, runs the real Mozart build, removes the original dependency tree, and checks
that an incompatible class from another plugin cannot affect our dependency or its
caller. It also checks loader precedence and rejection of an unreviewed autoload
form. The build itself checks the actual plugin entry point and core hook setup.
`composer test -- --filter MozartGraphTest` also checks complete cycle-group ordering,
self/virtual-provider cycles, all 512 three-package graphs and the exact isolated OIDC
lock, including inventory/edge retention and input-order independence, without Docker.
See [ADR 003](ADR-003-mozart.md) for current autoload restrictions and required review
of other future cryptography libraries. The production build additionally verifies the
real WebAuthn library with Chromium enrollment and signed-assertion fixtures, including
a modified-signature rejection and isolation of binary serialization settings. Dependency
license notices are retained and checked.

To run WordPress integration tests against the build, use the same disposable site
setup described above and point its plugin symlink at `$PWD/build/sw-securelogin`
instead of the source checkout. The CI WordPress jobs use this staged variant.


# Isolated M4.0 OIDC evaluation

Run `composer test:oidc-spike` to reproduce the candidate-library, scoped Mozart artifact
and local cURL/TLS checks. The artifact is tested without a vendor fallback and with
foreign dependencies; build boundaries are in [ADR 003](ADR-003-mozart.md). For a
local minimum-version run use `SWSL_SPIKE_PHP=/usr/bin/php8.2 composer test:oidc-spike`.
CI runs both PHP versions. Requirements, isolation and the distinction between
`PASS` capabilities and known `GAP` outcomes are in the
[probe README](../tests/Spikes/Oidc/README.md); findings and remaining acceptance work
are in [ADR 008](ADR-008-oidc-library-transport-spike.md). This command does not grant
OIDC security acceptance or use the WordPress fixture.

# Browser enrollment and login tests, M1/M2

Use only the disposable WordPress/database setup above. Install development browser
tools separately; they are excluded from plugin builds:

```sh
npm ci --ignore-scripts
npx playwright-core install --with-deps chromium
npm run lint
export SWSL_TEST_WORDPRESS=/tmp/swsl-test-wordpress
npm run test:e2e
```

The harness creates a temporary self-signed test certificate and starts a PHP server
on 127.0.0.1:8089 with an HTTPS proxy on 127.0.0.1:8443. Keep these ports free. It removes
its certificate and stops both servers on completion. The test resets the fixture
administrator's passkeys, transactions, module configuration and rate counters, and
sets the disposable site's URLs to https://localhost:8443. It never uses the development
site's WordPress configuration. Database/prefix checks run before fixture mutations.

Chromium uses virtual CTAP2 authenticators with user verification. Tests cover two
independent registrations, rename, separate revocation, password-field clearing and
module disable without session loss, two-key login, passkey reauthentication, cancellation,
wrong usernames, replay, revoked-key rejection and password fallback. Background cron,
core HTTP updates/feeds and external browser requests are disabled in this disposable
harness so unrelated services do not affect authentication tests. An existing cached browser binary may be selected
with SWSL_CHROMIUM. The harness pins its temporary test certificate in Chromium; standalone
execution without that pin tolerates certificate errors only in its disposable context. Production plugin code continues to require recognized HTTPS.

For the scoped artifact, point the disposable plugin symlink at build/sw-securelogin
before running integration and browser tests. This is the variant configured in CI.
Do not run these stateful suites concurrently against the same disposable database.

Local M1 verification: 25 unit tests and 25 integration tests passed on both PHP 8.2
and PHP 8.3 with WordPress 6.7 / MariaDB 11.1.3. Chromium E2E and Mozart protocol smoke
tests also pass. Later M3 CI evidence for MySQL, WordPress 7.1.4 and installed ZIPs is
recorded in [RELEASE.md](RELEASE.md#merged-m3-remote-verification). Real devices and
other browsers remain unverified; no production-conformance claim is made.


# Manual profile UI checks after restyling

Open Users > Profile and hard-refresh the page. Confirm the password area, registration
card and credential list are separated clearly. Check an empty list and multiple keys;
register, rename and revoke one credential with a fresh password each time. A rejected
password should produce a visible error and focus the password field. Repeat at a narrow
viewport and with keyboard navigation. The E2E suite covers the existing management
workflow plus panel overflow and credential counts at desktop/mobile widths.


# Automatic SonarQube analysis

See [SONARQUBE.md](SONARQUBE.md) for GitHub secrets/variables, source coverage collection,
Clover merging and checks of the CI/quality-gate status. Coverage must be collected on
original PHP files; compiled Mozart builds are tested separately.

M2 policy, privacy and compatibility decisions: [ADR 005](ADR-005-passkey-login.md).

## Manual M2 acceptance

1. SW Securelogin > Overview: enable Passkeys. An adapter warning means passkey proof is deliberately blocked by an unreviewed authentication extension; password login must still work.
2. Users > Profile > My passkeys: register two independent discoverable keys, using your password for confirmation. Existing non-discoverable keys must be replaced after password login.
3. Log out; enter the username and choose Sign in with a passkey. Each key should reach the backend. Cancelling should leave password login usable.
4. In the profile choose Existing passkey for confirmation, then rename or add a key. Biometric/PIN confirmation should complete the change without a new login.
5. Revoke one key, log out and try it: generic failure; the other key and password should still work. Disable the module: its login button disappears and an existing session remains valid.

With passkeys enabled and a key already registered, open the profile in a browser
without WebAuthn. The list still loads. Confirm a rename and a revocation with the
password, then reload to verify the changes. Registration and confirmation using
an existing passkey stay unavailable.

Repeat with real devices and target browsers; virtual Chromium tests do not establish physical-device or MFA-plugin interoperability.

Coverage gates: `composer coverage:merge && composer coverage:check` after PHP coverage;
`npm run test:e2e` writes `coverage/js/lcov.info` and checks JavaScript. Each language
must exceed 80%; see [SonarQube setup](SONARQUBE.md).

## Login failure and cancellation regressions (#36/#37)

`PasskeyLoginTest` runs signed assertions through real WordPress REST/Core sessions:
failed session-manager writes cannot produce a positive response; an early cookie-hook
exception removes only the new session; session deletion in a current-user hook is
detected; discarded and throwing rollback deletions produce a neutral failure and
the dedicated identifier-free diagnostic while still attempting cookie cleanup.
The session-manager fake delegates ordinary operations to Core usermeta storage.
The existing `testCoreErasurePreservesTheRequestForRetryOnWriteFailure` cases preserve
#38 (already fixed by #45): Core AJAX failure/partial erasure stays pending and retry succeeds.

`npm run test:login-ui` uses the actual browser scripts in an isolated deterministic
VM, including transports that ignore AbortSignal: late options/body, assertion,
verify/body and errors must not leak into a later attempt. It also checks native
password submit, focus/busy recovery, single-flight and same-origin navigation.
The Chromium/WordPress suite additionally switches during delayed options, a live
virtual-authenticator prompt, and a verify that Core has already accepted. It checks
no stale verify/navigation, real session counts, and native password recovery. The
accepted-verify case deliberately proves that browser cancellation is **not** logout.
Run all suites serially on their guarded disposable database, including sabotage
checks; never restore old functions while a browser or another suite uses the tree.

Manual device check: start each stage, switch to password, and confirm the password
field retains focus and submission works. If verify already reached the server,
log out explicitly before assuming that no session remains. Real authenticators,
Firefox/Safari, arbitrary authentication plugins and cross-tab races are not
established by the virtual Chromium tests. See [ADR 005](ADR-005-passkey-login.md).

## Dependency security

Every PR fails on known advisories in shipped dependencies (`composer audit --locked --no-dev`,
`npm audit --omit=dev --audit-level=high`). `.github/workflows/security-audit.yml` audits all
dependencies, including dev tooling, daily and keeps one open `security-audit` issue (closed once
clean). `.github/dependabot.yml` opens weekly grouped PRs; Dependabot PRs get no secrets, so the
SonarQube job skips them. Enable Dependabot alerts and security updates in the repository settings.
Use Node 22 locally. PHPStan level 8 (`composer analyse`/`composer stan`)
covers `src`, `sw-securelogin.php` and `uninstall.php` without baseline; constants live in
`tests/phpstan/bootstrap.php`.


## M3 release and compatibility checks

`composer build:release` creates the production ZIP and checksum; `composer test:release`
checks deterministic packaging, forbidden files/symlinks, missing files and version mismatch.
Use PHP ZipArchive on the build/test machine. The final archive is installed in a fresh
site for the same integration and browser tests; do not use a build-directory symlink
as evidence for final-ZIP acceptance. See [release gates](RELEASE.md).

With WP Armour 2.4.02 and WPS Hide Login 1.9.19 installed and activated in the disposable
site, set its `whl_page` option to `swsl-test-login` and run:

```sh
SWSL_TEST_LOGIN_PATH=/swsl-test-login npm run test:e2e
```

Deactivate both before ordinary integration tests. Install Two Factor 0.14.2 (inactive
is sufficient; the isolated script loads its real hooks), then run:

```sh
php tests/Compatibility/mfa.php
```

The expected result is a blocked passkey policy and no new session, not a working MFA
adapter. At the end of all single-site tests, `wp core multisite-convert` in that same
**disposable site only** permits `php tests/Compatibility/multisite.php` to verify that
no feature or migration hooks register. Conversion changes the fixture: reinstall/reset
it before running single-site tests again. CI runs this last.

Local M3 checks used Node 22.22.3 / Chromium 156.0.8078.4, WordPress 6.7 / PHP 8.2.27 /
MySQL 8.0 and WordPress 7.1.4 / PHP 8.3.16 / MariaDB 11.4.12. Both ZIP integration suites
passed 65 tests. Full browser flows passed on both database combinations; the renamed
login/WP Armour flow also passed. Browser checks include keyboard enrollment, mobile
layout, no-script and no-WebAuthn password fallback. These runs used host Playwright;
Docker supplied the matrix databases and Mozart. Physical devices, Firefox/Safari,
human screen readers and a deployment-equivalent proxy remain unverified.

After installing/activating Plugin Check 2.1.0 in the disposable site, run all checks
(including runtime) on the installed archive:

```sh
wp --require="$SWSL_TEST_WORDPRESS/wp-content/plugins/plugin-check/cli.php" plugin check sw-securelogin --format=strict-json --path="$SWSL_TEST_WORDPRESS" > build/plugin-check.json
```

Plugin Check does not itself return failure for every finding. CI retains the unchanged
strict-json report and validates it against the **installed ZIP**, using:

```sh
python3 -m unittest discover -s tests/release -p 'test_*.py'
python3 bin/check-plugin-check.py --distribution github build/plugin-check.json "$SWSL_TEST_WORDPRESS/wp-content/plugins/sw-securelogin"
```

The [ADR 009 distribution policy](ADR-009-verified-manual-updates.md) permits exactly
two WordPress.org-only updater errors for the pinned GitHub build. The validator
requires the exact Update URI, text domain and literal local source/descriptor configuration;
it never executes packaged PHP. Malformed JSON/schema, duplicate JSON keys, changed
configuration, duplicate/unknown updater policy findings and every other `ERROR`
fail. The three known update-modification warnings remain visible; a changed updater
warning also requires review. Other warnings remain in the raw artifact, including
the earlier [implementation review findings](SECURITY-REVIEW-M3.md).

The packaged-config regression fixture preserves both exact config texts and SHA-256
provenance from the CI 43852016000 ZIP. Tests cover optional trailing commas before
`)` removed by Mozart, while required separators, strings, values, guards and
executable additions remain strict. The older real report fixture retains its
direct-access error and must still fail; filtered reports in unit tests are synthetic.

`UpdateConfigTest` checks fresh-process direct access to every shipped updater config,
normal bootstrapped reads and the real signer's guarded keyring regeneration,
key preservation, idempotence and conflicting-ID refusal. The Bash/Zsh operator
harness also checks the regenerated keyring's guard. Offline commands define their
own explicit `ABSPATH` context before loading local config; unit/WordPress bootstraps
retain their existing contexts.

The M3 MariaDB fixture also passed a complete database export/import restoration:
with the guarded disposable database, export using `--skip-comments --skip-dump-date
--skip-extended-insert --order-by-primary`, change the module setting, import the dump,
and repeat the export. `cmp` confirmed exact equality, including credential rows.
Keep dumps private and apply this procedure only to the disposable database. A real
operator backup/restore and recovery drill remains a deployment acceptance check.

## Uninstall policy acceptance

`RemovalPolicyTest` exercises settings authorization/nonce/method checks, default
retention, malformed consent, failed consent writes/withdrawal, exact table/option
removal, retained WordPress accounts/sessions and partial failure/retry. It drops and
recreates only plugin tables in the guarded disposable database; never run it against
valuable data. The browser suite checks the extra confirmation on saving consent,
cancellation, persistence and withdrawal. The final multisite script also proves
that a saved single-site consent cannot authorize network cleanup.

Manual check in a disposable installation: leave the option off and delete/reinstall;
passkeys/settings must remain. Then enable it under Overview > Data on plugin deletion,
cancel the warning and reload: it must remain off. Accept and save, deactivate and
verify data is still present; delete through WordPress and verify the four plugin tables
and settings are gone while password login still works. Repeat with consent withdrawn
before deactivation: data must remain. Backups remain under operator control.

## Verifizierte GitHub-Updates

Siehe [Konzept](GITHUB-UPDATES.md) und [Betrieb/Schlüssel](GITHUB-UPDATES-BETRIEB.md).


Die zusätzliche WordPress-PHPUnit-9-Suite ist von den PHPUnit-11-Abhängigkeiten getrennt. Sie lädt ausschließlich diesen Checkout und ein privates WordPress unter `tests/wp/vendor/`; ihre Datenbank ist fest auf `swsl_wp_tests` beschränkt. Echte Upgrader dürfen ausschließlich Plugin-Dateien in dieser privaten Installation ersetzen. Kein Pfad zum Entwicklungs-WordPress wird verwendet. Die bestehende Integrationssuite verwendet separat `swsl_m0_test`.

Die CI legt `swsl_wp_tests` vor dem Suite-Bootstrap zusätzlich zur bestehenden
Integrationsdatenbank an. Lokal übernimmt `bin/test-db.sh start` die Bereitstellung.
Die Betriebsbefehlsprüfung benötigt PHP mit Sodium sowie Bash und Zsh; beide Shells
werden verpflichtend geprüft. `PluginDeactivationTest` prüft den Plugin-Einstiegspunkt
ohne beide Autoloader in einem frischen PHP-Prozess; die WordPress-Suite prüft den
registrierten Deaktivierungs-Hook mit geladenem Updater und erhaltener Fremdplugin-Auswahl.

```sh
composer install --working-dir=tests/wp --no-interaction --prefer-dist
bash bin/test-db.sh start
XDEBUG_MODE=coverage composer test:updates:coverage
WP_MULTISITE=1 XDEBUG_MODE=off composer test:updates
python3 tests/release/operator-commands.py
npm run test:updates-ui
composer build:release
composer test:signed-build
```

Single-Site und Multisite verwenden dieselbe Wegwerf-DB und laufen zwingend sequenziell. Danach können die vorhandenen Integrations- und Browsersuiten mit ihrer separaten, bewachten Datenbank ausgeführt werden. `composer coverage:merge` führt `unit.xml`, `wordpress.xml` und `updates.xml` zusammen; beide Sprachgrenzen bleiben strikt >80%, kein Produktionscode ist ausgeschlossen. `tests/Compatibility/update-context.php REST_REQUEST` beziehungsweise `WP_CLI` prüfen die konstanten Ausführungskontexte in eigenständigen Prozessen gegen `$SWSL_TEST_WORDPRESS`. Fehlendes Sodium und ZipArchive werden in separaten PHP-Prozessen getestet.

`VerifiedUpdatesTest` deckt signierte/gefälschte/mehrdeutige Metadaten, bytegenaue Signaturen, Rollback, Cache-Ablauf, Fehler-/Tageslimit nach Transient-Löschung, Rechte/Nonce, Frontend/Cron, HTTP-Redirects/Größenlimits, schädliche ZIP-Pfade/Dateitypen/Header, Locks mit Fremdverbindung und Übernahme, Deaktivierung und eigene/fremde Angebote ab. Native Einzel-/AJAX-/Sammel-Upgrader laufen ausschließlich in der privaten WordPress-Kopie. Eine zweite aus den tatsächlichen Provider-Klassen abgeleitete SW-Plugin-Fixture wird parallel aktiviert: getrennte Hooks, Schlüssel, Speicher und Locknamen werden geprüft. Es wird kein fremder Checkout zur Laufzeit benötigt.

Die Browserprüfung simuliert HTTP ausschließlich lokal und prüft verzögerte Tagesprüfung, Single-Flight, Sperr-/Fehleranzeigen, Timeout und Schaltflächenfreigabe. Der bestehende Chromium-Gesamtablauf prüft zusätzlich die echte native Pluginzeile. Die drei Betriebsblöcke laufen mit Wegwerfschlüsseln und einer lokalen `gh`-Attrappe in Bash und Zsh: 0700/0600, Überschreibschutz, Erhalt vorhandener Public-Keys, Konfliktablehnung, Secret ausschließlich über stdin. Der Harness führt keine GitHub-Änderung aus.


Finaler Kandidat: `build/sw-securelogin-0.3.0.zip`, SHA-256 `3c17260ed30e804d55728736a9a980c50aae241009a27c6f6422cf8af32769dd`. In der separaten WordPress-6.7-Installation regulär per WP-CLI als ZIP installiert und aktiviert: 74 Integrationstests und der vollständige Chromium-Ablauf einschließlich nativer Updatezeile bestehen auch gegen das installierte Artefakt. Die produktiven Plugin-Dateien wurden dabei nicht durch einen Upgrader ersetzt. Detaillierte Prüfstände und ausstehende Remote-/Betreiberabnahmen: [RELEASE.md](RELEASE.md).
