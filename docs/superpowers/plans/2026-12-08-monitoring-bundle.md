# enabel/monitoring-bundle Implementation Plan

> **v0.5.0:** the log context is no longer dropped from `app` channel issues, and `sentry_messages` uses `fillExtraContext: true`. This plan describes v0.1-v0.2.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship the EAgle Sentry/Monolog setup as `enabel/monitoring-bundle` (v0.1), add the Scheduler → Rustrak cron bridge (v0.2), a Symfony Flex recipe for both, and move EAgle onto it.

**Architecture:** `EnabelMonitoringBundle` (`AbstractBundle`) prepends the `sentry`, `monolog` and (prod) `framework.exceptions` config and registers `BeforeSend`, the worker log flush and the cron bridge. The bridge is a Messenger worker listener that turns envelopes carrying a `MonitoredCron` stamp into Sentry check-ins through the hub.

**Tech Stack:** PHP ≥ 8.4, Symfony 8 (Scheduler 8.2), sentry/sentry-symfony ^5.17 (sentry/sentry 4.x), symfony/monolog-bundle ^4.0, PHPUnit 13, Symfony Flex recipes (Enabel/recipes).

**Spec:** `docs/superpowers/specs/2026-12-08-monitoring-bundle-design.md`

## Global Constraints

- Namespace `Enabel\Monitoring`, bundle class `Enabel\Monitoring\EnabelMonitoringBundle`, config root `enabel_monitoring`.
- `php: >=8.4`; Symfony components `^8.0`; `conflict: { "symfony/scheduler": "<8.2" }` added with the cron bridge (Task 8), not in v0.1.
- Require `sentry/sentry-symfony: ^5.17`, `symfony/monolog-bundle: ^4.0`; suggest `symfony/messenger`, `symfony/scheduler`; register their services only when `class_exists`.
- Injected behaviour is EAgle's, verbatim: `config/packages/sentry.yaml` and `monolog.yaml` of EAgle at main are the reference.
- Defaults: `logs_level: warning`, `user_info: false`, `http_headers: [user-agent, accept-language, content-type]`, `crons.environments: [production]`.
- Never send: IP (`user.ip_address`, `request.env`, `contexts.trace.data['net.peer.ip']`), cookies, bodies, query string, `monolog.context` of `app`-channel issues, 4xx HTTP exceptions.
- Cron monitor schedule: only a 5-field cron description; `timezone` = `date_default_timezone_get()` of the worker.
- Tests: PHPUnit, no mocks where avoidable; Sentry captured through an in-memory `TransportInterface`.
- Code: `declare(strict_types=1)`, PSR-12 / `@Symfony` cs-fixer with the Enabel Monitoring header, PHPStan `level: max`.
- Commits: conventional, English, ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. All changes through PRs (rulesets on `main`); the user merges.
- QA per task: `vendor/bin/phpunit`, `composer tools:run:phpstan`, `tools/php-cs-fixer/vendor/bin/php-cs-fixer check`, `composer normalize --dry-run`.

## Review Focus

- Empty `SENTRY_DSN` and empty `SENTRY_TRACES_SAMPLE_RATE` (dev, test, CI): the container compiles and logging an error sends nothing and throws nothing — test in Task 3.
- An error logged on a non-`app` channel (messenger, request) keeps its `monolog.context` on the issue; on `app` it is dropped — test in Task 3 (`PersonalDataTest`).
- A monitored message whose handler throws `UnrecoverableMessageHandlingException` (no retry): exactly one `error` check-in — test in Task 8.
- A monitored message received while the Sentry client has no DSN: no check-in, no stamp, no exception — test in Task 8.
- An application that overrides a value in its own `config/packages/sentry.yaml` (e.g. `traces_sample_rate`): its value wins over the prepend — test in Task 3.

---

## Phase 1 — v0.1: config, BeforeSend, log flush

### Task 1: Test kernel, dependencies and `enabel_monitoring` config tree

**Files:**
- Modify: `composer.json` (require/suggest/conflict above; require-dev `symfony/messenger`, `symfony/scheduler`, `symfony/monolog-bundle` already required)
- Modify: `src/EnabelMonitoringBundle.php`
- Create: `tests/App/TestKernel.php`, `tests/App/InMemoryTransport.php`
- Test: `tests/ConfigurationTest.php`

**Interfaces:**
- Produces: `TestKernel::__construct(string $environment = 'test', array $config = [])` — `MicroKernelTrait`, registers FrameworkBundle, MonologBundle, SentryBundle, EnabelMonitoringBundle; `$config` is `['extension' => [...]]` loaded after the bundle defaults; sets `sentry.options.transport` to the `InMemoryTransport` service and `sentry.dsn` to `http://public@localhost/1` unless `$config` overrides it; unique cache dir per config hash.
- Produces: `InMemoryTransport implements Sentry\Transport\TransportInterface` (public service) with `/** @return list<Sentry\Event> */ public function events(): array`, filtering helpers left to the implementer.
- Produces: bundle parameters/options read in later tasks: `logs_level` (Monolog level name), `user_info` (bool), `http_headers` (list<string>), `crons.environments` (list<string>, added in Task 8).

- [ ] **Step 1: Write the failing tests** — `testDefaults()` asserts the processed config equals `['logs_level' => 'warning', 'user_info' => false, 'http_headers' => ['user-agent', 'accept-language', 'content-type']]`; `testOverrides()` with `logs_level: info, user_info: true, http_headers: [user-agent]`; `testUnknownLevelIsRejected()` expects `InvalidConfigurationException` for `logs_level: loud`. Use `Symfony\Component\Config\Definition\Processor` on the bundle's tree.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/ConfigurationTest.php` — FAIL.
- [ ] **Step 3: Implement** `configure(DefinitionConfigurator $definition): void` in the bundle (`logs_level` enum of Monolog level names lowercase, `user_info` boolean, `http_headers` list of strings), plus `TestKernel` and `InMemoryTransport`.
- [ ] **Step 4: Run** the tests and the QA commands — PASS.
- [ ] **Step 5: Commit** `feat: add the enabel_monitoring configuration and a test kernel`.

### Task 2: BeforeSend

**Files:**
- Create: `src/Sentry/BeforeSend.php`
- Test: `tests/Sentry/BeforeSendTest.php` (port of EAgle `tests/Monitoring/SentryBeforeSendTest.php`)

**Interfaces:**
- Produces: `final class BeforeSend { public function __invoke(Sentry\Event $event, ?Sentry\EventHint $hint = null): ?Sentry\Event }` — body identical to EAgle `src/Monitoring/SentryBeforeSend.php` (docblock included).

- [ ] **Step 1: Port the EAgle tests** to the new namespace.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Copy the class** and register it as a service.
- [ ] **Step 4: Run** tests + QA — PASS.
- [ ] **Step 5: Commit** `feat: strip personal data and client errors before sending`.

### Task 3: Prepend sentry, monolog and framework config

**Files:**
- Modify: `src/EnabelMonitoringBundle.php` (`prependExtension`, `loadExtension`)
- Create: `config/services.php`
- Test: `tests/Integration/SentryConfigurationTest.php`, `tests/Integration/MonologConfigurationTest.php`, `tests/Integration/PersonalDataTest.php`

**Interfaces:**
- Consumes: Task 1 options and `TestKernel`; Task 2 `BeforeSend` service.
- Produces: services `Sentry\SentryBundle\Monolog\LogsHandler` (`$level` = `logs_level`), `Sentry\Monolog\ExceptionToSentryIssueHandler`, `Sentry\Monolog\LogToSentryIssueHandler` (`fillExtraContext: false`), processors `enabel_monitoring.psr_log_message_processor.exceptions` (`removeUsedContextFields: false`) and `.messages` (`true`); Monolog handlers `sentry_logs` (channels `[app]`), `sentry_exceptions`, `sentry_messages`. `before_send`/`before_send_transaction` point to service id `Enabel\Monitoring\Sentry\BeforeSend` (Task 2).

Prepend the exact `sentry` block of EAgle (DSN, listeners off, `messenger.enabled: false`, `environment`, `release`, `traces_sample_rate`, `enable_logs`, `data_collection` with `user_info` and `http_headers.terms` from the bundle config). The bundle config is read in `prependExtension` with `$builder->getExtensionConfig('enabel_monitoring')` processed through the tree. `framework.exceptions` map (404/405 → info, 400/403 → warning) only when `kernel.environment` is `prod`.

- [ ] **Step 1: Write the failing tests**
  - `testClientOptions()`: from the `HubInterface` client options: `getEnableLogs()` true, `getTracesSampleRate()` per env var, data collection `user_info` false by default, `cookies` off, headers allow-list equals defaults, bodies empty, query params off, stack frame variables off.
  - `testUserInfoAndHeadersOverride()`: kernel with `enabel_monitoring: {user_info: true, http_headers: [user-agent]}`.
  - `testSdkListenersAreOff()`: no `Sentry\SentryBundle\EventListener\ErrorListener` service; messenger listener absent.
  - `testAnErrorLoggedOnceIsOneEvent()`: log `error` with an exception on the `app` logger → `InMemoryTransport::events()` has exactly 1 event.
  - `testEmptyDsnSendsNothing()`: kernel with `sentry: {dsn: ''}` and empty `SENTRY_TRACES_SAMPLE_RATE` boots; logging an error throws nothing; 0 events.
  - `testApplicationOverrideWins()`: kernel with `sentry: {options: {traces_sample_rate: 0.5}}` → 0.5.
  - `MonologConfigurationTest::testAppChannelSendsLogsFromConfiguredLevel()` (warning handled, info not; with `logs_level: info`, info handled), `testRequestChannelHasNoLogsHandler()`, `testIssueHandlersCarryPsrProcessor()` (logged `"{class}"` placeholder is interpolated in the event message).
  - `PersonalDataTest::testRequestEventCarriesNoIpNorContext()`: a kernel request with `REMOTE_ADDR=203.0.113.7` and a logged `app` error with context `['email' => 'a@b.c']` → captured event JSON contains neither `203.0.113.7` nor `a@b.c`; `testMessengerChannelKeepsContext()`: same on channel `messenger` keeps the context.
  - `testFourXxLogLevelsInProdOnly()`: compiled `framework.exceptions` map present for `prod`, absent for `test`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** `prependExtension()` and `loadExtension()`; services in `config/services.php`.
- [ ] **Step 4: Run** tests + QA — PASS.
- [ ] **Step 5: Commit** `feat: prepend the Rustrak sentry and monolog configuration`.

### Task 4: Flush logs after each worker message

**Files:**
- Create: `src/Messenger/FlushSentryLogsAfterMessage.php`
- Test: `tests/Messenger/FlushSentryLogsAfterMessageTest.php`

**Interfaces:**
- Produces: `final class FlushSentryLogsAfterMessage implements EventSubscriberInterface` — identical to EAgle; registered only if `WorkerMessageHandledEvent` exists.

- [ ] **Step 1: Write the failing test** `testLogsAreSentWhenAMessageIsHandled()`: in the test kernel, log a warning on `app`, dispatch `WorkerMessageHandledEvent` on the event dispatcher → `InMemoryTransport` received the log envelope (logs arrive as an event of type `log`); same for `WorkerMessageFailedEvent`.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** + QA — PASS.
- [ ] **Step 5: Commit** `feat: send the logs of each worker message once it is handled`.

### Task 5: Docs and release v0.1.0

**Files:** Modify `README.md`, `CHANGELOG.md`.

- [ ] **Step 1:** README: installation (`composer require enabel/monitoring-bundle`, SentryBundle in **all** environments, delete the `config/packages/sentry.yaml` created by the Sentry recipe), configuration reference (Task 1 keys with defaults), Upsun exports (`SENTRY_ENVIRONMENT="$PLATFORM_ENVIRONMENT_TYPE"`, `SENTRY_RELEASE="$PLATFORM_TREE_ID"`), `zend.exception_ignore_args: On`, what is stripped, how to override.
- [ ] **Step 2:** CHANGELOG `## [v0.1.0]` in the permission-bundle format.
- [ ] **Step 3:** PR `feat: v0.1`, CI green, upsun-dispatch comments handled; the user merges.
- [ ] **Step 4:** After merge: `gh release create v0.1.0 --notes-from-tag` style notes from the CHANGELOG. **User:** submit `Enabel/monitoring-bundle` on Packagist (first release only).

### Task 6: Flex recipe 0.1

**Repo:** `/home/dlagae/Work/Code/Bundle/recipes` (Enabel/recipes, PR; its QA workflow runs on the PR, `flex/main` updates on merge).

**Files:**
- Create: `enabel/monitoring-bundle/0.1/manifest.json`, `enabel/monitoring-bundle/0.1/config/packages/enabel_monitoring.yaml`, `enabel/monitoring-bundle/0.1/post-install.txt`

- [ ] **Step 1:** `manifest.json`: `bundles` `{"Enabel\\Monitoring\\EnabelMonitoringBundle": ["all"]}`, `copy-from-recipe` `{"config/": "%CONFIG_DIR%/"}`, `env` `{"SENTRY_ENVIRONMENT": "local", "SENTRY_RELEASE": "", "SENTRY_TRACES_SAMPLE_RATE": ""}` (`SENTRY_DSN` comes from the Sentry recipe; do not duplicate it).
- [ ] **Step 2:** `enabel_monitoring.yaml`: the three keys with their defaults, commented, one line each on what they do.
- [ ] **Step 3:** `post-install.txt`, in the typesense-bundle style: (1) Flex does not change the environments of a bundle already registered: set `Sentry\SentryBundle\SentryBundle` to `['all' => true]` in `config/bundles.php`; (2) delete `config/packages/sentry.yaml` from the Sentry recipe; (3) Upsun build hook exports `SENTRY_ENVIRONMENT` and `SENTRY_RELEASE`; (4) set `env:SENTRY_DSN` per environment from the Rustrak project.
- [ ] **Step 4:** Validate: `jq . manifest.json`; PR on Enabel/recipes, its QA workflow green; the user merges.

### Task 7: EAgle on v0.1

**Repo:** `/home/dlagae/Work/Code/EAgle`, branch `chore/monitoring-bundle`.

- [ ] **Step 1:** `composer require enabel/monitoring-bundle:^0.1` (the recipe applies; keep SentryBundle `all`).
- [ ] **Step 2:** Delete `config/packages/sentry.yaml` (keep nothing: `user_info` moves to the bundle config), the `sentry_*` handlers of `monolog.yaml`, `src/Monitoring/SentryBeforeSend.php`, `src/EventSubscriber/FlushSentryLogsAfterMessage.php`, `tests/Monitoring/SentryBeforeSendTest.php`. Create `config/packages/enabel_monitoring.yaml` with `user_info: true` (other defaults equal EAgle's values).
- [ ] **Step 3:** Adapt `tests/Integration/SentryConfigurationTest.php` to assert the same behaviour through the bundle (it must pass unchanged in its assertions where possible).
- [ ] **Step 4:** `make test` (or the project's test command), `bin/console lint:container --env=prod` — PASS.
- [ ] **Step 5:** PR, CI and upsun-dispatch loop; after deploy, check in Rustrak via `upsun sql -p vrwgkbqf2lc3m -e main -A rustrak`: new events for project 2 arrive, none contains an IP.

---

## Phase 2 — v0.2: cron bridge

### Task 8: MonitoredCron stamp, schedule reading and worker listener

**Files:**
- Create: `src/Scheduler/MonitoredCron.php`, `src/Scheduler/CheckInStamp.php`, `src/Scheduler/MonitorConfigFactory.php`, `src/Scheduler/SendCronCheckIns.php`
- Modify: `src/EnabelMonitoringBundle.php` (`crons.environments` option, default `[production]`; services when `ScheduledStamp` exists)
- Test: `tests/Scheduler/MonitorConfigFactoryTest.php`, `tests/Scheduler/SendCronCheckInsTest.php`

**Interfaces:**
- Produces: `final class MonitoredCron implements StampInterface { public function __construct(public readonly string $slug, public readonly ?int $checkinMargin = null, public readonly ?int $maxRuntime = null) }` — must be usable in `#[AsCronTask(stamps: [new MonitoredCron('...')])]`.
- Produces: `final class CheckInStamp implements StampInterface { public function __construct(public readonly string $checkInId, public readonly float $startedAt) }` (internal).
- Produces: `MonitorConfigFactory::fromScheduledStamp(ScheduledStamp $stamp, MonitoredCron $cron): ?Sentry\MonitorConfig` — returns a crontab config only when `(string) $stamp->messageContext->trigger` matches 5 whitespace-separated cron fields; `timezone: date_default_timezone_get()`; margins from the stamp.
- Produces: `SendCronCheckIns implements EventSubscriberInterface` with `HubInterface` and `list<string> $environments`; acts only on envelopes with `MonitoredCron` **and** `ScheduledStamp`, **without** `RedispatchStamp` (the scheduler worker only forwards those — confirm against `vendor/symfony/messenger` 8.2 and adjust the condition if the stamp survives the transfer), and only when the client's `environment` option is in `$environments`.
  - `WorkerMessageReceivedEvent`: if no `CheckInStamp`, `captureCheckIn(slug, InProgress, null, config)`; when it returns an id, `$event->addStamps(new CheckInStamp($id, microtime(true)))`.
  - `WorkerMessageHandledEvent`: with `CheckInStamp` → `captureCheckIn(slug, Ok, duration, null, id)`.
  - `WorkerMessageFailedEvent`: `willRetry()` → nothing; else with `CheckInStamp` → `Error`.

- [ ] **Step 1: Write the failing tests**
  - `MonitorConfigFactoryTest`: `'30 4 * * *'` → schedule crontab `30 4 * * *`, timezone `Europe/Brussels` when `date_default_timezone_set('Europe/Brussels')` (restore after), margins copied; `'every 1 hour'` → null; `'30 4 * * * with 0-60 second jitter'` → null.
  - `SendCronCheckInsTest` (kernel, real envelopes, `InMemoryTransport` check-ins): received → 1 `in_progress` with monitor config and a `CheckInStamp` added; handled → `ok` with the same id; failed with retry → no check-in; failed for good (`UnrecoverableMessageHandlingException`) → one `error`; second delivery carrying a `CheckInStamp` → no new `in_progress`; envelope with `RedispatchStamp` → nothing; envelope without `MonitoredCron` → nothing; client environment `staging` with default config → nothing; empty DSN → nothing, no stamp, no exception.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** + QA — PASS.
- [ ] **Step 5: Commit** `feat: send cron check-ins for scheduled messages marked MonitoredCron`.

### Task 9: Docs, release v0.2.0, recipe 0.2

- [ ] **Step 1:** README section "Scheduled tasks as Rustrak crons": stamp on a `RecurringMessage` (`Envelope::wrap($message, [new MonitoredCron('slug')])`) and on `#[AsCronTask(stamps: ...)]`, timezone and environment rules, periodic tasks need a monitor created by hand. CHANGELOG `v0.2.0`.
- [ ] **Step 2:** PR, CI, review loop; user merges; `gh release create v0.2.0`.
- [ ] **Step 3:** Recipe `enabel/monitoring-bundle/0.2/`: copy of 0.1 with the commented `crons.environments` key; PR on Enabel/recipes.

### Task 10: EAgle crons

**Repo:** EAgle, branch `feat/rustrak-crons`.

- [ ] **Step 1:** `composer require enabel/monitoring-bundle:^0.2`.
- [ ] **Step 2:** `MainSchedule`: replace each `RedispatchMessage` by the 8.2 form (message wrapped in an `Envelope` with `TransportNamesStamp('async')` and `MonitoredCron`), slugs `eip-export`, `impala-import`, `notifications-reminder`; `SyncEmployeesCommand`: `#[AsCronTask(..., stamps: [new MonitoredCron('employees-sync')])]`.
- [ ] **Step 3:** Test: `bin/console debug:scheduler` lists the 4 tasks unchanged; a kernel test asserts each recurring message carries its `MonitoredCron`; no `RedispatchMessageHandler` deprecation in the test run.
- [ ] **Step 4:** PR, CI, review loop; after deploy and the next runs, `mcp__rustrak__list_monitors` (project 2) shows the 4 monitors with `ok` check-ins in timezone `Europe/Brussels`.

### Task 11: Guide

**Repo:** upsun-monitor, `docs/brancher-une-application.md`.

- [ ] **Step 1:** Rewrite the guide around `composer require enabel/monitoring-bundle` (recipe, bundle config, Upsun variables, crons with `MonitoredCron`, verification, migration from GlitchTip); drop the YAML and classes now in the bundle.
- [ ] **Step 2:** PR; the user merges.
