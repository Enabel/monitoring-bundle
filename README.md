# Enabel Monitoring Bundle

[![CI](https://github.com/Enabel/monitoring-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Enabel/monitoring-bundle/actions/workflows/ci.yml)

Sends the errors, traces and logs of Enabel Symfony applications to a Sentry-compatible tracker
([Rustrak](https://monitor.enabel.be) at Enabel), with personal data stripped before they leave the
application. The bundle prepends the Sentry and Monolog configuration an application would otherwise
copy from one project to the next. Cron check-ins are planned.

## Installation

```sh
composer require enabel/monitoring-bundle
```

The bundle needs `sentry/sentry-symfony` and `symfony/monolog-bundle`, both pulled in by Composer.
Enable both bundles for **all** environments in `config/bundles.php`:

```php
Sentry\SentryBundle\SentryBundle::class => ['all' => true],
Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
```

The Sentry recipe enables SentryBundle for `prod` only, and Flex will not change that. Dev and test
must load it too, otherwise the configuration cannot be tested.

Then clean up what the recipes and older setups left behind:

- Delete the `config/packages/sentry.yaml` created by the Sentry recipe: the bundle provides it.
- Remove any Sentry handler from `config/packages/monolog.yaml` (for instance the one left from a
  GlitchTip setup). It would report every error twice.
- Do not declare Monolog handlers named `sentry_logs`, `sentry_exceptions` or `sentry_messages`: the
  bundle prepends them, and Monolog merges handlers of the same name, it cannot remove them.

The container build stops with a `LogicException` on the two mistakes that would otherwise go unnoticed
or end in an obscure error:

- SentryBundle or MonologBundle not enabled in the current environment: *EnabelMonitoringBundle needs
  SentryBundle and MonologBundle enabled for all environments*. Set both to `['all' => true]`.
- A Monolog handler of `type: sentry`, or of `type: service` with `id: Sentry\Monolog\Handler`, left
  from an older setup: *The Monolog handler "sentry" sends errors to Sentry next to the handlers of
  EnabelMonitoringBundle*. Remove it, including from `when@prod` blocks.

## Environment variables

| Variable | Role |
|---|---|
| `SENTRY_DSN` | DSN of the project in the tracker. Empty: nothing is sent. |
| `SENTRY_ENVIRONMENT` | Environment name on events. |
| `SENTRY_RELEASE` | Release (a commit or tree id) the events are tied to. Optional. |
| `SENTRY_TRACES_SAMPLE_RATE` | Share of requests traced, from `0` to `1`. Empty: no tracing. |

When the application defines neither `SENTRY_DSN` nor `SENTRY_ENVIRONMENT`, the bundle falls back to
`SENTRY_DSN=''` (nothing sent, and no `EnvNotFoundException` from the logger) and to the kernel
environment for `SENTRY_ENVIRONMENT`. A real environment variable or a `.env` entry always wins.
Dev, test and CI therefore send nothing without any setup, unless `.env` defines `SENTRY_DSN`.

## Configuration

```yaml
# config/packages/enabel_monitoring.yaml
enabel_monitoring:
    logs_level: warning
    user_info: false
    http_headers: [user-agent, accept-language, content-type]
```

`logs_level` is the minimum Monolog level of the logs sent to the tracker (`debug` to `emergency`).
`user_info` attaches the signed-in user to events, see below. `http_headers` is the allow list of
request headers kept on events; a later config file replaces it, it is never merged. The values are
read when the container is built: `%env(...)%` placeholders and parameters are not supported in them.

## What is sent

Errors reach the tracker through three Monolog handlers: anything logged as an error on any channel
opens an issue, with or without an exception, and logs from the `app` channel at `logs_level` or above
go to the tracker logs. The SDK's own error listeners and Messenger integration are switched off, as
they would report every uncaught exception a second time. Traces use `SENTRY_TRACES_SAMPLE_RATE`.

Never sent:

- the client IP, removed from the user, from `request.env` and from the root span data
  (`net.peer.ip`);
- cookies, request bodies, the query string and stack frame variables;
- request headers outside the `http_headers` allow list (the Upsun router adds the visitor's IP,
  country and network to the headers);
- the log context of issues logged on the `app` channel, which may hold e-mail addresses (other
  channels, such as `messenger` or `request`, only carry technical context and keep it);
- 4xx HTTP exceptions (an `HttpExceptionInterface` with a status code below 500): scanners, refused access and invalid input would bury the real errors.

The `{placeholder}` values of a message logged as an error are interpolated into the issue's message by
the PSR-3 processor, on every channel: do not use personal data, such as an e-mail address, as a
placeholder in an error message. Pass it in the context, which is dropped on the `app` channel.

`user_info: true` adds the signed-in user (its Symfony identifier) and the impersonator, still
without IP.

In `prod`, the bundle also lowers the log level of 404 and 405 exceptions to `info`, and of 400 and 403
to `warning`, so your production logs keep real errors.

When `symfony/messenger` is installed, the tracker logs are flushed after each message handled or
failed: a worker runs for hours, and the SDK would otherwise flush at the end of the process.

## Upsun

In `.upsun/config.yaml`, export the environment and the release in the build hook, and keep function
arguments out of stack traces, as they carry personal data:

```yaml
    hooks:
      build: |
        # ...
        echo >> .environment 'export SENTRY_ENVIRONMENT="$PLATFORM_ENVIRONMENT_TYPE"'
        echo >> .environment 'export SENTRY_RELEASE="$PLATFORM_TREE_ID"'

    variables:
      php:
        zend.exception_ignore_args: 'On'
```

The DSN and the tracing rate stay out of Git:

```sh
upsun variable:create -p <project> --level project --prefix env: --name SENTRY_DSN \
  --sensitive true --visible-build false
upsun variable:create -p <project> -e main --level environment --prefix env: --name SENTRY_TRACES_SAMPLE_RATE \
  --value 1.0 --inheritable false --visible-build false
```

Check the setup with `php bin/console sentry:test`.

## Overriding

The bundle prepends its configuration: the application's own files win. A `config/packages/sentry.yaml`
that sets, say, `sentry.options.traces_sample_rate` overrides the bundle's value. This is the escape
hatch, not the normal path: prefer the three keys above and the environment variables.

## License

MIT, see [LICENSE](LICENSE).
