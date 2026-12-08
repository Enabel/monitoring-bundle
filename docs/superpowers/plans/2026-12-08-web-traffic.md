# Web Traffic script tag (v0.3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `{{ enabel_web_traffic() }}` renders Rustrak's standard Web Traffic `<script>` tag, built from the Sentry DSN, in the configured Sentry environments only.

**Architecture:** A Twig extension in the bundle reads the Sentry client's options from `HubInterface` at render time (DSN, environment), the same gate as `SendCronCheckIns`. One config key, `web_traffic.environments`. No CSP change, no custom events: documented only.

**Tech Stack:** PHP 8.4+, Symfony 8.2, sentry/sentry-symfony, Twig 3.

**Spec:** `docs/superpowers/specs/2026-12-08-web-traffic-design.md`

## Global Constraints

- Keep it stupid simple: the standard plugin tag only, no extra events, properties or URL rewriting.
- No new environment variable: origin, project id and public key come from the client's `Sentry\Dsn`.
- Exact tag: `<script defer src="{scheme}://{host}[:{port}]{path}/public/web-traffic/script.js" data-project="{projectId}" data-key="{publicKey}"></script>`; the port only when it is not the scheme's default (80 / 443); attribute values HTML-escaped.
- `enabel_monitoring.web_traffic.environments`, default `['production']`, `performNoDeepMerging()` like `crons.environments`.
- Renders `''` without client, without DSN, or when the environment is not listed. Never throws.
- Twig is optional: `twig/twig` in `suggest` and `require-dev`; the extension is registered only when `Twig\Extension\AbstractExtension` exists.
- PHPStan max, php-cs-fixer, PHPUnit without mocks where avoidable; commits in English, conventional, trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

- DSN with a path prefix (`https://key@host/sub/2`): the script URL keeps `/sub`.
- DSN with a non-default port (`http://key@localhost:8000/2`): the port appears; default ports do not.
- An environment that is listed but no DSN (dev, CI): empty output, no exception.
- Output is marked safe HTML (not escaped by autoescape) while the values in it are escaped.
- `web_traffic.environments: []` in the app's config replaces the default (nothing rendered in production).

---

### Task 1: Twig function and configuration (bundle)

**Files:**
- Create: `src/Twig/WebTrafficExtension.php`
- Modify: `src/EnabelMonitoringBundle.php` (config node + argument), `config/services.php`, `composer.json`
- Test: `tests/Twig/WebTrafficExtensionTest.php`, `tests/ConfigurationTest.php`, an integration test booting the test kernel with Twig (`tests/Integration/WebTrafficTest.php`)

**Interfaces:**
- Produces: Twig function `enabel_web_traffic()` (no argument, `is_safe => ['html']`); `Enabel\Monitoring\Twig\WebTrafficExtension::__construct(HubInterface $hub, list<string> $environments)` and `public function scriptTag(): string`.

- [ ] **Step 1: Failing unit tests** in `WebTrafficExtensionTest`, with a real `Sentry\State\Hub` and `Sentry\ClientBuilder` (no mock), named:
  - `testRendersTheTagFromTheDsn`: DSN `https://abc123@monitor.enabel.be/2`, env `production` → exactly `<script defer src="https://monitor.enabel.be/public/web-traffic/script.js" data-project="2" data-key="abc123"></script>`
  - `testKeepsAPathPrefixAndANonDefaultPort`: `http://k@localhost:8000/sub/7` → src `http://localhost:8000/sub/public/web-traffic/script.js`, data-project `7`
  - `testRendersNothingOutsideTheListedEnvironments`: env `preview` → `''`
  - `testRendersNothingWithoutDsn`: env `production`, no DSN → `''`
  - `testRendersNothingWithoutClient`: hub without client → `''`
- [ ] **Step 2:** Run `vendor/bin/phpunit tests/Twig` → fails (class missing).
- [ ] **Step 3:** Implement the extension; register it in `config/services.php` only when `class_exists(AbstractExtension::class)`, tagged `twig.extension` (or autoconfigured), `$environments` set in `loadExtension()` like `SendCronCheckIns`. Config node `web_traffic.environments` next to `crons`. `composer.json`: `twig/twig` (`^3.0`) in `require-dev` and `suggest`, plus `symfony/twig-bundle` in `require-dev` if the integration test needs it.
- [ ] **Step 4:** `ConfigurationTest`: default `['production']`; a later file `[]` replaces it. `WebTrafficTest` boots the kernel with TwigBundle and renders `{{ enabel_web_traffic() }}` from a template string: with a DSN and env `production` the tag appears unescaped; with env `test` the output is empty.
- [ ] **Step 5:** `vendor/bin/phpunit`, `vendor/bin/phpstan`, php-cs-fixer dry-run → all green.
- [ ] **Step 6:** Commit `feat: render the Web Traffic script tag from the Sentry DSN`.

### Task 2: Documentation and recipe

**Files:**
- Modify: `README.md` (new section "Web traffic", Configuration block), `CHANGELOG.md` (v0.3.0)
- Create: `~/Work/Code/Bundle/recipes/enabel/monitoring-bundle/0.3/` (copy of 0.2 + commented `web_traffic: environments: [production]`, post-install step)

- [ ] **Step 1:** README section: the layout line `{{ enabel_web_traffic() }}` in `<head>`; turn the plugin on for the project in Rustrak (Settings › Plugins › Web Traffic › Configuration); the setting; nothing rendered without DSN or outside the environments; privacy (no cookie, visitor = daily-salted hash, address never stored; Respect Do Not Track on by default); pages grouped by full URL (locale and ids included).
- [ ] **Step 2:** README CSP with NelmioSecurityBundle: add the Rustrak host to `script-src` and to `connect-src`; when the app has no `connect-src`, declaring one drops the `default-src` fallback, so copy `'self'` and the `default-src` hosts into it. Example YAML.
- [ ] **Step 3:** CHANGELOG v0.3.0 entry; recipe 0.3 directory, commit in recipes with `git -c core.hooksPath=/dev/null` on branch `feat/monitoring-bundle-0.3`.
- [ ] **Step 4:** Commit `docs: web traffic` (bundle) and `feat: enabel/monitoring-bundle 0.3 recipe` (recipes).

### Task 3: EAgle (after release v0.3.0)

**Repo:** EAgle, branch `feat/web-traffic`.

- [ ] **Step 1:** `symfony composer require enabel/monitoring-bundle:^0.3`.
- [ ] **Step 2:** `templates/base.html.twig`: `{{ enabel_web_traffic() }}` in a head block (check which block of `@EnabelUx/layout/bootstrap/base.html.twig` lands in `<head>`; `javascripts` is acceptable).
- [ ] **Step 3:** `config/packages/nelmio_security.yaml`: `monitor.enabel.be` in `script-src`; new `connect-src` with `'self'`, `cdn.jsdelivr.net`, `fonts.googleapis.com`, `monitor.enabel.be` (the current `default-src` hosts, minus `'unsafe-inline'`, plus Rustrak).
- [ ] **Step 4:** Test: a functional test of the login page (`/auth/login`) in the test env asserts the response holds no `web-traffic/script.js` (env `test`; the production rendering is covered by the bundle). `make tests`, `make analyze` green.
- [ ] **Step 5:** PR, CI, dispatch loop. After deploy: the user enables the plugin for EAgle in Rustrak; check page views arrive and no CSP report in the logs.
