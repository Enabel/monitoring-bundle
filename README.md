# Enabel Monitoring Bundle

[![CI](https://github.com/Enabel/monitoring-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Enabel/monitoring-bundle/actions/workflows/ci.yml)

Sends the errors, traces and logs of Enabel Symfony applications to a Sentry-compatible tracker
([Rustrak](https://monitor.enabel.be) at Enabel), with personal data stripped before they leave the
application. The bundle prepends the Sentry and Monolog configuration an application would otherwise
copy from one project to the next. Scheduled tasks can report to the tracker as cron check-ins, and
pages can load the tracker's Web Traffic script.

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
- Remove the service definitions of `Sentry\SentryBundle\Monolog\LogsHandler`,
  `Sentry\Monolog\ExceptionToSentryIssueHandler` and `Sentry\Monolog\LogToSentryIssueHandler` (and the
  `PsrLogMessageProcessor` tagged for the Sentry handlers) from `config/services.yaml`: the application's
  definition replaces the bundle's without any error, and `logs_level` would no longer apply.

The container build stops with a `LogicException` on the two mistakes that would otherwise go unnoticed
or end in an obscure error:

- SentryBundle or MonologBundle not enabled in the current environment: *EnabelMonitoringBundle needs
  SentryBundle and MonologBundle enabled for all environments*. Set both to `['all' => true]`.
- A Monolog handler of `type: sentry`, or of `type: service` with an `id` of `Sentry\Monolog\Handler`,
  `Sentry\Monolog\ExceptionToSentryIssueHandler`, `Sentry\Monolog\LogToSentryIssueHandler` or
  `Sentry\SentryBundle\Monolog\LogsHandler`, left from an older setup under another name than the
  bundle's: *The Monolog handler "sentry" sends to Sentry next to the handlers of EnabelMonitoringBundle*.
  Remove it, including from `when@prod` blocks.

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
    crons:
        environments: [production]
    web_traffic:
        environments: [production]
```

`logs_level` is the minimum Monolog level of the logs sent to the tracker (`debug` to `emergency`).
`user_info` attaches the signed-in user to events, see below. `http_headers` is the allow list of
request headers kept on events; a later config file replaces it, it is never merged. `crons.environments`
lists the Sentry environments that send cron check-ins (see below), and behaves the same way, as does
`web_traffic.environments` for the Web Traffic script (see below). The values are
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

## Scheduled tasks as Rustrak crons

With `symfony/scheduler` and `symfony/messenger` 8.2 or later (the bundle conflicts with older Scheduler
versions), a scheduled message reports each run to the tracker as a cron check-in: `in_progress` when
the worker starts it, then `ok` or `error` with its duration. It is opt-in, per message, with the
`MonitoredCron` stamp and a slug.

On a task declared with `#[AsCronTask]`, the stamp is given by class name, with its constructor
arguments (an instance throws when the container is built):

```php
use Enabel\Monitoring\Scheduler\MonitoredCron;

#[AsCronTask('30 4 * * *', stamps: [MonitoredCron::class => ['eip-export']])]
```

Or, by argument name, with a margin and a maximum runtime (both in minutes), instead of the form above
(one attribute per task, or it is scheduled twice):

```php
#[AsCronTask('30 4 * * *', stamps: [MonitoredCron::class => ['slug' => 'eip-export', 'maxRuntime' => 30]])]
```

In a schedule provider, wrap the message in an envelope (`RecurringMessage` has no `withStamps()`):

```php
RecurringMessage::cron('30 4 * * *', Envelope::wrap($message, [new MonitoredCron('eip-export')]));

// to run it on another transport
RecurringMessage::cron('30 4 * * *', new RedispatchMessage(Envelope::wrap($message, [new MonitoredCron('eip-export')]), 'async'));
```

The check-ins are sent by the worker that handles the message: the scheduler worker when the message
is not forwarded, the worker of the target transport otherwise (also with
`scheduler.use_messenger_routing`). A retried message does not open a second check-in.

When the trigger is a plain 5-field crontab expression (fields made of numbers or names, `*`, `,`,
`-`, `/`, and `L`, `W`, `#` as in `0 0 L * *`, `0 9 15W * *`, `0 9 * * 5#3`; an alias such as `@daily` is expanded by the Scheduler first), the bundle describes the monitor to the tracker, which creates or updates it on the first
check-in: the schedule, the timezone and the optional `checkinMargin` and `maxRuntime`. The timezone is
the PHP timezone of the worker (`date.timezone`): a timezone passed to `RecurringMessage::cron()` is
not carried to the monitor, so keep the crons in the PHP timezone (do not pass one). Any other trigger
(`every`, jitter, an expression that is not 5 plain fields, ...) still sends check-ins, but the monitor
must be created by hand in the tracker first, with the same slug.

On a transport shared with other messages, the `in_progress` check-in is sent when the worker picks the
message up, which may be later than the scheduled minute: set a `checkinMargin` for tasks behind a busy
queue.

Check-ins are only sent when the client's environment is in `crons.environments` (`production` by
default, and `SENTRY_ENVIRONMENT` is `$PLATFORM_ENVIRONMENT_TYPE` on Upsun) and a DSN is set. Monitoring
never throws an exception into the worker.

## Web traffic

Rustrak's Web Traffic plugin counts page views, visitors, pages, countries and browsers next to the
errors. With `twig/twig` installed, one line in the `<head>` of the application's layout loads its
script:

```twig
{# templates/base.html.twig #}
{{ enabel_web_traffic() }}
```

It renders the plugin's standard tag, built from `SENTRY_DSN` (the tracker's address, the project id
and the DSN's public key): no other variable is needed. It renders nothing without a DSN, or when the
client's environment is not in `web_traffic.environments` (`production` by default, so preview
environments are not counted). Then turn the plugin on for the project in the tracker: **Settings ›
Plugins › Web Traffic › Configuration**.

The plugin sets no cookie: a visitor is a hash of the address, the browser and a salt replaced every
day, and the address is never stored. Browsers that send Do Not Track are skipped as long as the
plugin's *Respect Do Not Track* setting stays on (the default, an instance setting in the tracker).
Pages are grouped by full URL, locale and ids included.

With a nonce-based policy (`'strict-dynamic'`), a script without the page's nonce is blocked whatever
the hosts allowed: pass it, `{{ enabel_web_traffic(nonce: csp_nonce('script')) }}`.

With NelmioSecurityBundle, allow the tracker in the Content Security Policy: `script-src` for the
script and `connect-src` for the page views it sends. An application without `connect-src` falls back
to `default-src` for it: declaring `connect-src` drops that fallback, so copy `'self'` and the hosts
of `default-src` into it.

```yaml
# config/packages/nelmio_security.yaml
nelmio_security:
    csp:
        enforce:
            script-src: ['self', 'monitor.enabel.be']
            connect-src: ['self', 'monitor.enabel.be']
```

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
