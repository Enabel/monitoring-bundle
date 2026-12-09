# Changelog

## [v0.5.0](https://github.com/Enabel/monitoring-bundle/tree/v0.5.0) (2026-12-09)

**Breaking change:**

- The log context is kept on issues of the `app` channel too, and on issues logged without an exception: what an application writes in its logs reaches the tracker as written. The request data rules (client IP, cookies, bodies, query string, headers outside the allow list) are unchanged. Before upgrading, review what the application logs as an error on the `app` channel: e-mail addresses passed in the context, as the v0.4 README advised, now reach the tracker.

## [v0.4.0](https://github.com/Enabel/monitoring-bundle/tree/v0.4.0) (2026-12-09)

**Implemented enhancements:**

- `enabel_web_traffic(nonce: ...)` adds the nonce of a nonce-based Content Security Policy (`'strict-dynamic'`) to the Web Traffic script tag.

## [v0.3.1](https://github.com/Enabel/monitoring-bundle/tree/v0.3.1) (2026-12-09)

**Fixed bugs:**

- The installation check also rejects a Monolog handler left from an older setup that points to `ExceptionToSentryIssueHandler`, `LogToSentryIssueHandler` or `LogsHandler` under another name than the bundle's: it would report every error or log twice.

## [v0.3.0](https://github.com/Enabel/monitoring-bundle/tree/v0.3.0) (2026-12-08)

**Implemented enhancements:**

- Web traffic: the Twig function `enabel_web_traffic()` renders the script tag of the tracker's Web Traffic plugin, built from the Sentry DSN (no other variable), in the Sentry environments of `enabel_monitoring.web_traffic.environments` (default `production`). Nothing is rendered without a DSN. `twig/twig` is suggested.

## [v0.2.0](https://github.com/Enabel/monitoring-bundle/tree/v0.2.0) (2026-12-08)

**Implemented enhancements:**

- Cron check-ins: a scheduled message marked with the `MonitoredCron` stamp (on `#[AsCronTask(stamps: ...)]` or in an `Envelope` of a `RecurringMessage`) reports each run to the tracker as `in_progress`, then `ok` or `error`. The check-ins come from the worker that handles the message, also when it is forwarded to another transport.
- The monitor is created or updated in the tracker on the first check-in from a 5-field cron trigger, with the timezone of the worker and the optional `checkinMargin` and `maxRuntime` (minutes). Other triggers need the monitor created by hand.
- `enabel_monitoring.crons.environments` (default `production`): the Sentry environments that send check-ins. Nothing is sent without a DSN, and monitoring never throws into the worker.
- `symfony/scheduler` below 8.2 is declared as a conflict.

## [v0.1.0](https://github.com/Enabel/monitoring-bundle/tree/v0.1.0) (2026-12-08)

**Implemented enhancements:**

- Sentry and Monolog configuration of Enabel applications, prepended by the bundle: errors, traces and logs are sent to a Sentry-compatible tracker (Rustrak), nothing without `SENTRY_DSN`. `SENTRY_DSN` and `SENTRY_ENVIRONMENT` fall back to an empty DSN and the kernel environment when the application defines neither.
- Personal data stripped before sending: client IP (user, `request.env`, root span data), cookies, request bodies, query string, stack frame variables, headers outside an allow list, the log context of `app` channel issues and 4xx HTTP exceptions.
- `enabel_monitoring` configuration: `logs_level` (default `warning`), `user_info` (default `false`) and `http_headers` (default `user-agent`, `accept-language`, `content-type`).
- Logs flushed after each message handled or failed by a Messenger worker (when `symfony/messenger` is installed).
- In `prod`, 404, 405, 400 and 403 exceptions are logged below `error`.
- Installation checks: the container build stops with an actionable `LogicException` when SentryBundle or MonologBundle is not enabled in the current environment, or when a Sentry Monolog handler is left from an older setup.
