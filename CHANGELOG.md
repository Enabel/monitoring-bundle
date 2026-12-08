# Changelog

## [v0.1.0](https://github.com/Enabel/monitoring-bundle/tree/v0.1.0) (2026-12-08)

**Implemented enhancements:**

- Sentry and Monolog configuration of Enabel applications, prepended by the bundle: errors, traces and logs are sent to a Sentry-compatible tracker (Rustrak), nothing without `SENTRY_DSN`. `SENTRY_DSN` and `SENTRY_ENVIRONMENT` fall back to an empty DSN and the kernel environment when the application defines neither.
- Personal data stripped before sending: client IP (user, `request.env`, root span data), cookies, request bodies, query string, stack frame variables, headers outside an allow list, the log context of `app` channel issues and 4xx HTTP exceptions.
- `enabel_monitoring` configuration: `logs_level` (default `warning`), `user_info` (default `false`) and `http_headers` (default `user-agent`, `accept-language`, `content-type`).
- Logs flushed after each message handled or failed by a Messenger worker (when `symfony/messenger` is installed).
- In `prod`, 404, 405, 400 and 403 exceptions are logged below `error`.
- Installation checks: the container build stops with an actionable `LogicException` when SentryBundle or MonologBundle is not enabled in the current environment, or when a Sentry Monolog handler is left from an older setup.
