# Web Traffic in enabel/monitoring-bundle (v0.3) — short design

## Why

Enabel is moving more and more to Odoo, and the internal applications are questioned ("who still
uses this?"). Rustrak's Web Traffic plugin counts page views next to the errors. Quantifying use
answers that question, shows which parts of an application are used (for EAgle: Audit Interne,
Audit Externe, Evaluation, visible through the URLs) and tells whether a page is still hit before a
refactor that breaks it.

## Goals

- Every Enabel application loads the standard Web Traffic script with one line in its layout.
- Configuration only: which Sentry environments load the script. No new Upsun variable.

## Non-goals and anti-goals

- No custom tracking: no extra events, no route or department properties, no URL rewriting. The
  plugin is used as Rustrak ships it (decided by the user: "keep it stupid simple"). Consequence:
  pages are grouped by URL, so `/fr/planning/12` and `/en/planning/13` are separate rows.
- The bundle does not change the application's CSP; it documents it.
- Not a count of distinct users over a month (the plugin's visitor id changes every day): that
  number comes from the applications' own data, outside this work.

## Approaches (user picked 1)

1. **Twig function `enabel_web_traffic()`** called once in `<head>` of `base.html.twig`. Explicit,
   testable, one line per application. **Picked.**
2. Automatic injection before `</head>` in every HTML response: no change in the applications, but
   magic (streamed responses, fragments, CSP nonce) and hard to debug.
3. In the shared `@EnabelUx` layout: zero line, but couples the UX bundle to monitoring.

## Design

- `enabel_monitoring.web_traffic.environments`, default `[production]` (a later file replaces the
  list, like `crons.environments`). Empty list: the function renders nothing anywhere.
- `{{ enabel_web_traffic() }}` renders, only when the Sentry client has a DSN and its environment is
  in the list:

  ```html
  <script defer src="https://monitor.enabel.be/public/web-traffic/script.js"
    data-project="<project id>" data-key="<DSN public key>"></script>
  ```

  Origin (scheme, host, port, path prefix), project id and public key all come from the client's
  DSN (`HubInterface` → client options → `Sentry\Dsn`), read at render time. Otherwise it renders
  an empty string. Attribute values are HTML-escaped.
- The Twig extension is registered only when Twig is installed (`twig/twig` in `suggest` and
  `require-dev`).
- README: the layout line, the setting, the CSP to add with Nelmio (`script-src` and `connect-src`:
  the Rustrak host, and `connect-src` must keep `'self'` and whatever `default-src` allowed, since
  declaring it drops the fallback), enabling the plugin for the project in Rustrak, the privacy note
  (no cookie, daily hashed visitor).
- Recipe 0.3: the commented `web_traffic` key, post-install note.
- EAgle (after release): the layout line and the CSP hosts; check page views in Rustrak.

## Left to the builder

Names of the extension class and its tests, the exact README wording, how the test kernel boots
Twig.
