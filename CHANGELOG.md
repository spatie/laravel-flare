# Changelog

All notable changes to `laravel-flare` will be documented in this file

## 3.7.0 - 2026-12-22

Built on flare-client-php 3.7.1: more censoring (Livewire payloads, session and remember me cookies), lazy database connection tracing, new cache and job events, failed jobs that keep their data for the report, jobs that are no longer unserialized for tracing, and a round of Octane fixes.

### Require flare-client-php 3.7 (#82, #91)

This release requires `spatie/flare-client-php` `^3.7.1`. Version 3.7.0 renames span attributes to the current OpenTelemetry names (`db.statement` becomes `db.query.text`, span headers become one `http.request.header.<name>` attribute each). If you read these attributes yourself, check the [flare-client-php upgrade guide](https://github.com/spatie/flare-client-php/blob/main/UPGRADING.md#from-v36-to-v37).

Version 3.7.1 keeps open spans running when a handled exception is reported. A job that caught an exception and called `report()` had its job span ended and marked as an error, so the spans recorded after it lost their parent. The job span now stays open.

Thanks @rubenvanassche.

### Censor body fields inside Livewire snapshots and updates (#79)

A Livewire update request sends each component's state as a JSON string in `components.*.snapshot`, and the changed properties as dotted paths in `components.*.updates`. The `censor.body_fields` rules reached neither, so a component holding a password or an API token sent it to Flare in plain text. On Livewire requests, snapshots are now decoded and updates are expanded before censoring, so the regular rules reach both.

The request body in Flare now shows the Livewire payload as structured data instead of the raw wire format. The opt in `livewire.components` attribute is censored too.

Thanks @rubenvanassche and @mattiasgeniar.

### Censor the session and remember me cookies (#76)

Laravel decrypts cookies before Flare reads them, so every report contained the plain session id, and for remembered users also the remember token. Both are now censored by default with the new `censor.cookie_names` key:

```php
'censor' => [
    'cookie_names' => [
        'remember_*',
    ],
],
```
The session cookie is added from `config('session.cookie')`. Published config files without the new key fall back to `['remember_*']`, so existing apps get both cookies censored without a config change.

Thanks @rubenvanassche.

### Add a config key to stop trusting the upstream sampling decision (#83)

An incoming `traceparent` header decides whether a request is sampled. Set the new key to `false` when outside callers you don't trust can reach the app:

```php
'trust_upstream_sampling' => false,
```
The configured sampler then makes the decision, while the trace id and parent are still continued. Queued jobs keep following the decision of the request that dispatched them. Published config files without the key keep the current behaviour.

Thanks @rubenvanassche.

### Trace lazy database connections (#73)

Laravel opens a database connection on its first query, and that connect time was hidden. A "Database connection" span now covers the real connect, with `laravel.db.connection` and `laravel.db.connection_role` (`write`, `read` or `direct`). A failed connect ends the span with an error status, without recording credentials or the exception message. The recorder follows the query `with_traces` setting.

Connections opened before the recorder booted are not traced. On Laravel 10 and 11 with SQLite foreign keys enabled, Laravel opens the connection too early to trace it. Tracing a reconnect needs Laravel 12.43 or newer.

Thanks @AlexVanderbist.

### Exclude the lazy connect time from the query that opened it (#89)

Laravel times a query including the connect it triggers, so the first query on a connection was too slow by the connect time and started before the connection span. That query now starts where the connect ends.

The first query on each connection now shows a shorter duration than Laravel itself reports, which is intended. The `QueryRecorder` constructor gained a `Recorders` parameter, so subclasses that call `parent::__construct()` need an update.

Thanks @rubenvanassche.

### Keep the recorded data of a failed job for its report (#84)

In a queue worker, the subtask of a failed job ended before Laravel reported its exception. That reset the recorders, so the report lost the context, queries and glows recorded during the job (#80). They now stay for the report and are reset when the next job starts.

The report of a failed job now also contains the queue queries Laravel runs while failing the job.

Thanks @rubenvanassche.

### Stop unserializing traced jobs to read their properties (#90)

To read a job's properties for its span, the recorder unserialized every traced job. A job using `SerializesModels` therefore ran its restore queries twice, and the first copy ended up under the wrong span or without a parent. The job span now only reads the queue payload. The properties, chain, delay and after commit setting are read only when the job fails, and end up in its error report.

Successful jobs no longer carry `laravel.job.properties`, `laravel.job.chain.*`, `laravel.job.delay` and `laravel.job.after_commit` on their span, and on Laravel 10 and 11 they also lose `laravel.job.batch_id`. `LaravelQueuedJobAttributesProvider` is renamed to `LaravelJobPayloadAttributesProvider`, and `LaravelJobAttributesProvider` to `LaravelJobCommandAttributesProvider`.

Thanks @rubenvanassche.

### Record job timeouts and interruptions in the `JobRecorder` (#68)

A job that timed out simply stopped in the trace, because nothing ended its span. The span now ends with an error status, with `laravel.job.timed_out` and the exceeded `laravel.job.timeout` (Laravel 13), and the trace is sent before the worker dies.

On Laravel 13.31 and up, a job implementing `Interruptible` that receives a signal gets a `Job interrupted` span event with `laravel.job.signal`, so a job stopped by a deploy can be told apart from one that hung.

Thanks @rubenvanassche.

### End a leftover subtask before the worker reserves the next job (#78)

When a job ran out of tries and deleting it from the queue threw (Redis refusing writes, for example), the job's subtask never ended. From then on every report was queued instead of sent, and the worker kept growing until it hit its memory limit (#69). The recorder now ends a leftover subtask right before the worker reserves the next job, which sends the broken job's trace and the queued reports.

Thanks @rubenvanassche.

### Record failed cache writes and forgets (#66)

A cache store that silently refused writes was invisible. Failed writes and failed forgets are now recorded (Laravel 11 and up), filtered by the same ignored key patterns as successful ones.

Thanks @rubenvanassche.

### Record cache flushes and cache tags (#67)

Flushing a cache was not recorded. Flushes and failed flushes now are (Laravel 12 and up), and they are collected by default. Every cache event now also carries its tags, so a tagged key or a `Cache::tags(['users'])->flush()` shows its tags in Flare.

Thanks @rubenvanassche.

### Limit the views kept for error reports by default (#75)

Every recorder except views had a default `max_items_with_errors`, so a request or job that rendered many views carried all of them into its error report. Views now default to 100 as well.

Thanks @rubenvanassche.

### Send the `php_notification` span type for notification spans (#88)

Notification spans sent `notification.sending` as their span type. They now send `php_notification`, the type Flare knows. Only apps that register the `NotificationRecorder` themselves send these spans.

Thanks @rubenvanassche.

### Continue the incoming `traceparent` of Octane requests (#85)

Under Octane, an incoming `traceparent` header was ignored, so requests from another traced service started a new trace instead of joining the caller's (#81). Octane requests now continue it, and follow the upstream sampling flag like PHP FPM requests already did. `trust_upstream_sampling` applies to them too.

Thanks @rubenvanassche.

### End the subtask of a Swoole task when it finishes (#86)

Under Octane on Swoole, a task's subtask only ended when a tick happened to land on the same worker. Until then, every next task on that worker joined the open trace, and with ticks off nothing was sent until the worker stopped (#81). The subtask now ends when the task finishes or throws.

Thanks @rubenvanassche.

### Skip the request lifecycle when using subtasks (#87)

Under Octane, every request added another terminating callback to the worker's base application, so the list kept growing until the worker restarted (#81). The request lifecycle callbacks did nothing when subtasks are used, so they are no longer registered in that case.

Thanks @rubenvanassche.

### What's Changed

* Record failed cache writes and forgets by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/66
* Record cache flushes and cache tags by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/67
* Record job timeouts and interruptions in the JobRecorder by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/68
* Trace lazy database connections by @AlexVanderbist in https://github.com/spatie/laravel-flare/pull/73
* Limit the views kept for error reports by default by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/75
* Censor the session and remember me cookies by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/76
* End a leftover subtask before the worker reserves the next job by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/78
* Censor body fields inside Livewire snapshots and updates by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/79
* Fix CI: Laravel 10/11 advisories, flare-client-php 3.7 and PHPStan 2.4 by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/82
* Add a config key to stop trusting the upstream sampling decision by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/83
* Keep the recorded data of a failed job for its report by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/84
* Continue the incoming traceparent of Octane requests by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/85
* End the subtask of a Swoole task when it finishes by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/86
* Skip the request lifecycle when using subtasks by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/87
* Send the php_notification span type for notification spans by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/88
* Exclude the lazy connect time from the query that opened it by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/89
* Stop unserializing traced jobs to read their properties by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/90
* Keep the job span open when a job reports a caught exception by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/91

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.6.1...3.7.0

## 3.6.1 - 2026-09-09

### What's Changed

* Show the pretty package version in the flare:test output by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/65

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.6.0...3.6.1

## 3.6.0 - 2026-09-08

### What's Changed

* Record external HTTP requests from a Guzzle middleware by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/63
* Require flare-client-php 3.5.0 for per job queue sampling by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/64

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.5.0...3.6.0

## 3.5.0 - 2026-09-07

### What's Changed

* Test against Livewire 4.4 so CI can install it by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/60
* Enable Flare logging by default by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/61
* Explain the Laravel Cloud log channel setup in flare:test by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/59

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.4.1...3.5.0

## 3.4.1 - 2026-08-31

### What's Changed

* Fix Livewire lazy components leaving spans unclosed by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/58

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.4.0...3.4.1

## 3.4.0 - 2026-08-27

### What's Changed

* Fix test failures caused by Laravel 13 and Guzzle 8 by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/57
* Ignore framework and vendor cache keys by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/56

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.3.0...3.4.0

## 3.3.0 - 2026-07-15

### What's Changed

* Add max_attribute_size_in_kb trace limit config by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/55

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.2.1...3.3.0

## 3.2.1 - 2026-07-03

### What's Changed

* Guard FlareTracingMiddleware::terminate against uninitialized request by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/54

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.2.0...3.2.1

## 3.2.0 - 2026-07-03

### What's Changed

* Add Laravel 10 support by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/53

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.1.1...3.2.0

## 3.1.1 - 2026-07-01

### What's Changed

* Add configuring() hook to mutate FlareConfig before Flare boots by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/52

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.1.0...3.1.1

## 3.1.0 - 2026-06-30

### What's Changed

* Add route metadata to Flare route attributes by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/49

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.0.1...3.1.0

## 3.0.1 - 2026-05-27

### What's Changed

* Quote string bindings in QueryException error messages by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/46

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/3.0.0...3.0.1

## 3.0.0 - 2026-05-21

Logs ship as a first-class signal, traces come along for the ride:

- **Dedicated log channel**: drop `'flare'` into `config/logging.php` and Laravel's logger ships log messages straight to Flare as standalone entities, recorded in the OpenTelemetry log format. Add it to `LOG_STACK` to fan out alongside your existing log targets. See [Logs](https://flareapp.io/docs/flare/laravel/logs/introduction).
- **Per-level filtering**: `minimal_log_level` in `config/flare.php` (or `MinimalLogLevel` on `FlareConfig`) drops anything below the configured Monolog level before it leaves the application. See [Log levels](https://flareapp.io/docs/flare/laravel/logs/levels).
- **Sampling**: new `RateSampler` and `DynamicSampler` with Laravel-specific rules for route name, route action, queue name, and queue connection (route-action rules accept `[Controller::class, 'method']` tuples). See [Sampling](https://flareapp.io/docs/flare/laravel/performance/sampling).
- **New senders**: `LaravelHttpSender` by default, `DaemonSender` to route through the local [Flare daemon](https://flareapp.io/docs/flare/laravel/general/flare-daemon).
- **Requires** PHP 8.2+, Laravel 11.47+ / 12.42+ / 13+, and `spatie/flare-client-php` ^3.0.
- **Removed**: error solutions support (`spatie/error-solutions` dependency, `AddSolutions` middleware, solution-related config keys).
- **Removed**: `reportMessage()` and friends — use the new logging surface instead.

Full upgrade notes in [UPGRADING.md](https://github.com/spatie/laravel-flare/blob/main/UPGRADING.md).

## 2.8.0 - 2026-04-08

### What's Changed

* Fix Livewire v4 SFC support in traces and stack traces by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/36
* Group unmatched route 4xx errors under errors::{status_code} by @rubenvanassche in https://github.com/spatie/laravel-flare/pull/37

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.7.2...2.8.0

## 2.7.2 - 2026-02-27

Add support for Laravel 13

## 2.7.1 - 2026-02-23

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.7.0...2.7.1

## 2.7.0 - 2026-01-14

### What's Changed

* Add support for Livewire v4 by @joshhanley in https://github.com/spatie/laravel-flare/pull/31

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.6.2...2.7.0

## 2.6.2 - 2026-01-08

- Add support for censoring cookies and session

## 2.6.1 - 2025-12-19

- Fix issue where test command would early return before checking all report callbacks

## 2.6.0 - 2025-12-19

- Allow configuring request & console attribute providers

## 2.5.1 - 2025-11-13

### What's Changed

* Guard custom flare.collects entries to prevent configuration crashes by @imhayatunnabi in https://github.com/spatie/laravel-flare/pull/24

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.5.0...2.5.1

## 2.5.0 - 2025-11-07

- Add better context support in traces

## 2.4.2 - 2025-11-07

- Fix issues with the Livewire collector not working when app_debug was false

## 2.4.1 - 2025-11-06

- Allow using the legacy git integration

## 2.4.0 - 2025-11-05

- Add support for livewire tracing
- Add support for better telemetry versions

## 2.3.1 - 2025-10-13

- Fix issue where merging extra config did not work with non array options

## 2.3.0 - 2025-10-08

- Refactor the recorders

## 2.2.4 - 2025-10-06

- Fix an issue where jobs on vapor were sampled but not sent to Flare

## 2.2.3 - 2025-10-06

Fixed: streamed responses in external HTTP calls are no longer read to determine response size. This solves compatibility issues with PrismPHP and other libraries that use Laravel's HTTP client to stream responses.

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.2.2...2.2.3

## 2.2.2 - 2025-10-01

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.2.1...2.2.2

## 2.2.1 - 2025-10-01

### What's Changed

* Update issue template by @AlexVanderbist in https://github.com/spatie/laravel-flare/pull/16

### New Contributors

* @AlexVanderbist made their first contribution in https://github.com/spatie/laravel-flare/pull/16

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.2.0...2.2.1

## 2.2.0 - 2025-09-11

- Don't reset Flare context when using sync queues

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.1.2...2.2.0

## 2.1.1 - 2025-08-27

### What's Changed

* Move registerShareButton call in FlareServiceProvider by @marventhieme in https://github.com/spatie/laravel-flare/pull/14

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.1.0...2.1.1

## 2.1.0 - 2025-08-27

- Fix vapor issues
- Allow logs to have stack traces

## 2.0.7 - 2025-07-17

- Fix issues with performance monitoring on Octane

## 2.0.6 - 2025-06-24

- Fix an issue where bodies of requests were missing when an error was reported
- Add support for completely disabling Flare when no key is set

## 2.0.5 - 2025-06-16

### What's Changed

* Allow enabling trace by .env variable by @mbardelmeijer in https://github.com/spatie/laravel-flare/pull/9

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/2.0.4...2.0.5

## 2.0.4 - 2025-06-10

- Support old Laravel skeletons

## 2.0.3 - 2025-05-23

- Fix an error with a route not being ended well

## 2.0.2 - 2025-05-21

- Use correct base url

## 2.0.1 - 2025-05-20

- Use correct dependency

## 2.0.0 - 2025-05-20

A complete new release!

- Please read the upgrade guide and use the new config file instead of the old one
- We've also updated our docs with all the new features

## 1.1.2 - 2025-03-01

### What's Changed

* Laravel 12 support by @dbfx in https://github.com/spatie/laravel-flare/pull/5

### New Contributors

* @dbfx made their first contribution in https://github.com/spatie/laravel-flare/pull/5

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/1.1.1...1.1.2

## 1.1.1 - 2025-01-20

### What's Changed

* Added null option to fix PHP 8.4 deprecation notices by @chrispage1 in https://github.com/spatie/laravel-flare/pull/3

### New Contributors

* @chrispage1 made their first contribution in https://github.com/spatie/laravel-flare/pull/3

**Full Changelog**: https://github.com/spatie/laravel-flare/compare/1.1.0...1.1.1

## 1.1.0 - 2024-12-02

- Add support for overriding grouping

## 1.0.0 - 2024-06-??
