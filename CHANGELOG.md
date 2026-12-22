# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.10.0] - 2026-12-21

AI calls release. Calls to language models can be recorded as spans, so LogTide shows them as conversations with tokens and cost. The `logtide/logtide-*` packages require `logtide/logtide` `^0.10`.

### Added

- `\LogTide\wrapOpenAI()` for openai-php/client (the community maintained client, there is no official OpenAI one for PHP): chat completions, responses and embeddings, streamed or not.
- `\LogTide\wrapAnthropic()` for anthropic-ai/sdk: messages and beta messages, streams, tool runners and message threads.
- `\LogTide\startAiCall()` to record a call to any other provider, or a tool your code runs for the model.
- `\LogTide\withConversation()` to put a conversation id on every call made inside it.
- The wrapped Anthropic client has its own OpenTelemetry spans turned off, so a call is counted once. `keep_client_telemetry` keeps them.
- Prompts and answers are not recorded unless you pass `capture_content`. Files and images are replaced by their type and size.

Both clients are optional and are never loaded by the SDK itself. See the [core package README](packages/logtide/README.md#ai-calls).

### Fixed

- After a server outage everything buffered was sent in one request, which the server refuses past 1000 entries, so it was never delivered. Requests now hold at most 1000 entries and `max_batch_bytes`.
- A log call could sleep for seconds between retries inside the application's request. It never does now.
- With the cURL client a refused or failed request (400, 401, 503, ...) was counted as delivered.
- One value that cannot be written as JSON failed its whole batch for ever. It is replaced, or its entry alone is dropped.
- A full buffer dropped the newest entry, and dropped spans were not counted.
- A server that refuses everything no longer costs a full round of splitting for every batch: after two batches refused in full the next ones are sent once, until one is accepted.
- At the end of a web request logs and spans share one limit of 5 seconds.
- Logs outside a span carried one trace id for the whole process and a span id that was never sent, and root spans of one process shared that trace. A log outside a span now carries neither, and every root span starts its own trace.
- In long running workers, scope data could pass from one job, message, request or coroutine to the next.
- Stack frames go innermost first, as before, and at most 100 of them, the throwing line first when it is in the same file as the call. An entry trimmed for size loses its outermost frames and keeps its exception. Exceptions say `language: php`, and an exception passed in metadata is written out instead of `{}`.
- Dates are ISO 8601 strings, integers beyond 2^53 strings, binary data and functions are described, a self reference is `[circular]`.
- The host name is sent as the `hostname` field of a log and as `host.name` of spans (new `hostname` option), and `Client::getMetrics()` gives the delivery counters.
- A custom HTTP client that throws on a refusal is judged by the status the exception carries.
- Laravel and Symfony expose `max_buffer_bytes`, `max_batch_bytes` and `flush_timeout`.

### Changed

- Defaults: `max_buffer_size` 20000 (was 10000), `max_retries` 30 (was 3), `circuit_breaker_reset_ms` 10000 (was 30000), `http_timeout` 5 s (was 30), `http_connect_timeout` 2 s (was 10). A batch that uses up its retries is dropped.
- New options: `max_buffer_bytes`, `max_batch_bytes`, `flush_timeout`. See [delivery and outages](packages/logtide/README.md#delivery-and-outages).

## [0.9.1] - 2026-12-18

### Fixed

- The `v0.9.0` tag was first created on the wrong commit and Packagist kept serving the 0.8.2 code under that version. 0.9.1 ships what 0.9.0 was meant to be, with no other change. If you installed 0.9.0, update to 0.9.1.

## [0.9.0] - 2026-12-17

Tracing release. Spans now line up with what the LogTide 1.9 trace explorer expects. The `logtide/logtide-*` packages require `logtide/logtide` `^0.9`.

### Added

- OpenTelemetry preset: `\LogTide\configureOpenTelemetry(array $config)` (also `LogTide\OpenTelemetry\Preset::configureTracing()`) sets up the official OpenTelemetry SDK to export traces to LogTide. Config: `dsn` or `api_url` + `api_key`, `service`, `environment`, `release`, `traces_sample_rate`, `set_global`. It registers the global provider and the W3C propagator and exports OTLP/HTTP to `/v1/otlp/traces` with `X-API-Key`. The sampler is parent based and applies the trace id rule to roots. `open-telemetry/api`, `open-telemetry/sdk` and `open-telemetry/exporter-otlp` are in `suggest`, not required.
- With the preset on, the HTTP middleware and integrations no longer open a second server span: they use the active OpenTelemetry span (or start one through OpenTelemetry when none is active). Logs carry the ids of the active OpenTelemetry span, also without the preset.
- `Span::recordException()`, `Span::addLink()`, `Span::updateName()`, links and attributes as `startSpan()` options, an `$endTime` argument on `Span::finish()`, `Span::isSampled()`, `Span::getTraceState()`.
- `tracestate` support: an inbound `tracestate` is put on the spans as it is and sent along with outgoing `traceparent` headers. New helpers `\LogTide\getTracestate()` and `\LogTide\getTraceHeaders()`; `continueTrace()` takes an optional tracestate.
- Database queries become CLIENT spans (`db.system`, `db.query.text`, never bindings) when there is an active sampled span: Laravel (`tracing.db_queries`, default on) and WordPress (`db_spans`, default on, needs `SAVEQUERIES`, literals are masked). `LogTide\Tracing\DatabaseSpan` does it for known durations. The Symfony Doctrine integration is not wired into DBAL, so it has no spans.
- Laravel queue jobs are CONSUMER spans with `messaging.system`, `messaging.destination.name` and `messaging.message.id`, each in its own trace. The trace context of the dispatching span travels in the job payload (`logtide` key, `tracing.queue_context`, default on) so a job continues the trace of the request that queued it.
- WordPress: every web request is a SERVER span (`trace_requests`, default on), and outgoing HTTP API requests send `traceparent` and `tracestate`.

### Changed

- Server span names are `{METHOD} {route template}` (`GET /users/{id}`, mount prefixes included) and `http.route` holds the template. When no route is known the name is just `{METHOD}`; the path stays in `http.target`. This replaces `HTTP GET /raw/path` (Laravel, PSR-15), `http.server` (Symfony) and the route name in `http.route` (Symfony). Slim needs `new LogtideMiddleware(routeResolver: $app->getRouteResolver())` when it runs before the routing middleware, and Slim no longer reports the raw path as the route. `Psr15Middleware` takes an optional route resolver callable.
- Sampling is decided once per trace. `traces_sample_rate` applies to roots only, by trace id (`T = ceil((1 - rate) * 2^56)`, kept when the last 14 hex digits of the trace id are at or above `T`); sampled roots carry `ot=th:<T>` in `tracestate` when the rate is between 0 and 1. Children and requests with a `traceparent` follow the parent: flag `00` means the spans are not exported (logs still are). Before, every span was sampled on its own when it finished, so traces lost random spans.
- A valid inbound `traceparent` is now the parent of the server span (it was ignored by `Hub::startSpan`). All-zero ids, non hex ids and extra fields are rejected.
- Finishing a span makes the previous one active again. Before, the finished span stayed on the scope and the next span became its child, so every job of a queue worker ended up in one trace. Each queue job, console command and request now starts its own trace unless it carries a context.
- The response `traceparent` (Laravel, PSR-15, Slim) uses the server span's id and its real sampled flag, `getTraceparent()` uses the real sampled flag too.
- Spans left open when the process ends are finished and exported at shutdown (client aborts, fatal errors). Symfony ends the request span on `kernel.terminate` if no response event came.
- Exceptions escaping a traced unit add an `exception` span event (`exception.type`, `exception.message`, `exception.stacktrace`) and set status error. HTTP 5xx is an error. Other statuses are reported as before.
- Laravel queue spans also end when an attempt throws (`JobExceptionOccurred`), which used to leave the span open for jobs that were retried.
- WordPress outbound spans are keyed by a per request id instead of `method|url`, so equal parallel requests no longer collide, and failed or non blocking requests end their span.
- Symfony registers `RequestSubscriber` with an optional `RouteTemplateResolver` argument; the console span is named `console.command {name}`.

### Fixed

- `flush_interval` was never read: the batch transport only sent at `batch_size` or at the end of the process, so in a queue worker with little traffic spans and logs stayed in memory. It is now checked when something is added (flush when the last attempt is older than the interval; `0` turns it off) and `Hub::flushIfDue()` / `Client::flushIfDue()` do the same for long running processes. There is no background timer. A timed flush makes a single attempt without retry backoff, a failed one counts as the attempt for that interval and keeps its data, so a server that is down costs one failed request per interval. The Laravel queue integration calls it on `Looping` and `WorkerStopping`, the Symfony console subscriber on Messenger's `WorkerRunningEvent`. A long running console command that is not a Messenger worker has no hook; call `Hub::flushIfDue()` in its loop.
- `Span::addEvent()` attributes were sent as a JSON object, which made LogTide refuse the whole batch. Event and link attributes are lists of `{key, value}` like span attributes, and arrays become `arrayValue`. Non finite floats and invalid UTF-8 no longer break encoding.
- A 4xx HTTP exception of Slim or Symfony that passes through the middleware (a 404, a 403) keeps its `exception` event and status code but no longer marks the span as an error.
- The OTLP instrumentation scope reports the SDK name and its real version instead of a hardcoded `1.0.0`.
- Span timestamps use `hrtime()` for the duration, so they have nanosecond resolution and cannot go backwards.
- Laravel: queue job spans no longer depend on `breadcrumbs.queue`. Turning the queue breadcrumbs off also turned the job spans off. New `tracing.queue` setting (`LOGTIDE_TRACE_QUEUE`, default on) controls the spans, `breadcrumbs.queue` only the breadcrumbs
- WordPress: `wp_die()` was logged twice, once by `LogtideWordPress::init()` and once by `WordPressIntegration`, which both added a `wp_die_handler` filter. It is logged once now (with the `wp_die:` prefix, error code and data)
- README: `\LogTide\configureOpenTelemetry()` only sets up OpenTelemetry, `\LogTide\init()` (or the framework package's own setup) is still needed

### Security

No published package requires a vulnerable dependency. `logtide/logtide` only requires `psr/*`; Guzzle, Monolog and OpenTelemetry are optional (`suggest`), and the `^6.4 || ^7.0` Symfony, `^10 || ^11 || ^12` Laravel and `slim/slim ^4.0` constraints all allow the patched releases. Advisories in Symfony (`http-kernel`, `http-foundation`, `config`, `mime`), Slim, Guzzle, `guzzlehttp/psr7` and Carbon are in the frameworks you already run: run `composer update` in your application to get them. Symfony 7.0 to 7.3 are end of life and only 6.4.53+, 7.4.27+ and 8.x are patched, and Carbon 2.x (Laravel 10) has no patched release; the SDK does not use Carbon. The development install is updated to the patched releases.

## [0.8.2] - 2026-08-21

### Fixed

- Fixed `Deprecated: Constant E_STRICT is deprecated since 8.4, the error level was removed` notices emitted on PHP 8.4 and 8.5. `ErrorListenerIntegration::severityToLevel()` and `ErrorSerializer::errorLevelToString()` still referenced `E_STRICT`. Both are `match` arms evaluated lazily, so the constant was only touched for notice and deprecation level diagnostics, which is why every such diagnostic produced two extra deprecation lines. Because the deprecation is raised from inside the error handler and PHP does not re-enter a user handler while it is already running, those lines were printed by PHP itself instead of being captured, polluting responses when `display_errors` is on. The `E_STRICT` level was removed in PHP 8.0 and this package requires `^8.1`, so both branches were unreachable and removing them changes no behaviour. It also avoids a fatal `Undefined constant "E_STRICT"` inside the error handler on PHP 9.0. Closes [#7](https://github.com/logtide-dev/logtide-php/issues/7).
- Removed a `ReflectionProperty::setAccessible()` call from the test suite, deprecated in PHP 8.5 and a no-op since 8.1.

### Changed

- `phpunit.xml` now sets `failOnDeprecation="true"` and CI runs the test matrix on PHP 8.5 as well, so this class of issue breaks the build instead of passing silently.

## [0.8.1] - 2026-06-11

### Added

- `sample_rate` option (0.0–1.0, default 1.0): per-entry log sampling, applied after `before_send` (`traces_sample_rate` keeps governing spans)

## [0.8.0] - 2026-06-11

### Added

- Every entry now carries `metadata.sdk = {"name": "logtide-php", "version": ...}` (`LogTide\Version`; caller-provided `sdk` key wins)

## [0.7.4] - 2026-04-14

### Fixed

- Fixed `Options::$service` being silently ignored for any log captured without an explicit per-call service. `Client::prepareEvent` used `$event->getService() ?: $this->options->getService()`, but `Event::__construct` defaults `$service` to the string `'unknown'`, which is truthy — so the Elvis operator never fell through to the option. As a result, calls like `LogtideSdk::init(['service' => 'my-php-app'])` followed by `captureLog(...)` always shipped `service: "unknown"`. The fallback now triggers when the event service is `''` or `'unknown'`. Closes [#7](https://github.com/logtide-dev/logtide-php/issues/7).

## [0.7.3] - 2026-04-07

### Fixed

- Fixed `Event::$time` formatting that produced ISO 8601 with a numeric offset (e.g. `2026-04-07T11:34:24+00:00`) via `format('c')`. Logtide's backend uses Zod's strict `z.string().datetime()`, which only accepts ISO 8601 ending in `Z`, so every `captureLog(...)` call was rejected with HTTP 400 "Validation error". The SDK now emits UTC ISO 8601 with a `Z` suffix (`2026-04-07T11:34:24.886Z`). Closes [#180](https://github.com/logtide-dev/logtide/issues/180).
- Fixed empty `metadata` field being serialized as JSON array `[]` instead of object `{}`. The backend schema is `metadata: z.record(z.unknown()).optional()`, which rejects arrays with "Expected object, received array". Default `captureLog(...)` calls without any metadata now serialize `metadata` as an empty JSON object via `\stdClass`, so the first-time-user happy path validates cleanly.
- Fixed OTLP `startTimeUnixNano`, `endTimeUnixNano`, and span event `timeUnixNano` being emitted in scientific notation (e.g. `"1.7755623882398E+18"`) due to a naive `(string) ($float * 1e9)` cast. OTLP requires a digit-only stringified `uint64`, which would cause the OTLP traces endpoint to reject the payload. The SDK now uses `sprintf('%.0f', ...)` to emit a fixed-point integer string.

## [0.7.2] - 2026-03-19

### Fixed

- Fixed `ErrorListenerIntegration` closure return type from `: bool` to `?bool` — the previous error handler can return `null`, causing a `TypeError` at runtime. Closes [#6](https://github.com/logtide-dev/logtide-php/issues/6).
- Added typed callable shapes via PHPDoc to `Options::$beforeSend`, `Options::$beforeBreadcrumb`, and `Options::$integrations` so PHPStan can validate callback signatures at static analysis time.
- Tightened `Scope::$eventProcessors` and `Scope::$globalEventProcessors` PHPDoc from `callable[]` to `array<callable(Event): ?Event>`, and annotated `addEventProcessor` / `addGlobalEventProcessor` accordingly.

## [0.7.1] - 2026-03-19

### Fixed

- Fixed `^0.1` version constraint on `logtide/logtide` in all integration packages — Composer treats `^0.1` as `>=0.1.0 <0.2.0`, so `v0.7.0` was not installable. Constraint updated to `^0.7` in `logtide-laravel`, `logtide-symfony`, `logtide-slim`, and `logtide-wordpress`. Closes [#5](https://github.com/logtide-dev/logtide-php/issues/5).

## [0.7.0] - 2026-03-06

### Added

#### Monorepo Structure
- Restructured as Composer monorepo with 5 packages under `packages/*`
- Unified test suite with PHPUnit 10.5 (265 tests, 570 assertions)
- PHPStan level 8 static analysis across all packages
- PSR-12 code style enforcement with PHP_CodeSniffer

#### Core (`logtide/logtide`)
- `LogtideSdk` - static entry point for SDK initialization
- `ClientBuilder` - fluent client construction with sensible defaults
- `Client` - capture logs, errors, breadcrumbs, and spans
- `Hub` - global singleton for convenient access across your app
- `Scope` - per-request context isolation with tags, extras, and breadcrumbs
- `BatchTransport` - automatic batching with retry logic and circuit breaker
- `HttpTransport` and `OtlpHttpTransport` for log and span delivery
- `CurlHttpClient` and `GuzzleHttpClient` HTTP client implementations
- DSN parsing, error serialization, trace ID generation
- W3C Trace Context (`traceparent`) propagation
- Breadcrumb buffer with configurable max size
- Monolog handlers: `LogtideHandler` and `BreadcrumbHandler`
- PSR-15 middleware for generic HTTP request tracing
- Global helper functions (`\LogTide\init()`, `\LogTide\captureException()`, etc.)
- Built-in integrations: Request, Environment, ExceptionListener, ErrorListener, FatalErrorListener

#### Laravel (`logtide/logtide-laravel`)
- `LogtideServiceProvider` with auto-discovery and publishable config
- `LogtideMiddleware` for automatic request tracing
- `LogChannel` for Laravel logging integration
- `LogtideFacade` for static access
- Breadcrumb integrations: DB queries, cache operations, queue jobs

#### Symfony (`logtide/logtide-symfony`)
- `LogtideBundle` with DI extension and semantic configuration
- `RequestSubscriber` for automatic HTTP request tracing
- `ConsoleSubscriber` for CLI command tracing
- `SymfonyIntegration` and `DoctrineIntegration` for breadcrumbs

#### Slim (`logtide/logtide-slim`)
- `LogtideMiddleware` - PSR-15 middleware for request tracing
- `LogtideErrorMiddleware` - error capture with full request context
- Automatic route pattern resolution from Slim routing

#### WordPress (`logtide/logtide-wordpress`)
- `LogtideWordPress` - static initializer with WordPress hook registration
- Lifecycle hooks: `wp_loaded`, `shutdown`, `wp_die_handler`, `wp_redirect`, `wp_mail`
- `WordPressIntegration` - PHP error handler integration
- `DatabaseIntegration` - slow query breadcrumbs via `$wpdb`
- `HttpApiIntegration` - outgoing HTTP request breadcrumbs
- Multisite support (blog switch tracking, plugin activation/deactivation)

#### CI/CD
- GitHub Actions CI: PHPUnit tests, PHPStan, PHPCS on push/PR to `main`/`develop`
- GitHub Actions publish: Packagist publish on tag `v*.*.*` or manual dispatch
- PHP version matrix: 8.1, 8.2, 8.3, 8.4
- Branch model: `develop` → `main`, hotfix directly to `main`

#### Documentation
- README for every package with badges, quick start, API reference
- Root README with package table, architecture diagram, development guide
- Contributing guide, Code of Conduct, Changelog
- Branch protection documentation (`.github/BRANCH_PROTECTION.md`)

## [0.1.0] - 2026-01-13

### Added

- Initial release of LogTide PHP SDK
- Automatic batching with configurable size and interval
- Retry logic with exponential backoff
- Circuit breaker pattern for fault tolerance
- Max buffer size with drop policy
- Query API for searching and filtering logs
- Live tail with Server-Sent Events (SSE)
- Aggregated statistics API
- Trace ID context for distributed tracing
- Global metadata support
- Structured error serialization
- Internal metrics tracking
- Logging methods: debug, info, warn, error, critical
- Laravel middleware for auto-logging HTTP requests
- Symfony event subscriber for auto-logging HTTP requests
- PSR-15 middleware for Slim, Mezzio, and other frameworks
- Full PHP 8.1+ support with strict types and enums

[0.7.2]: https://github.com/logtide-dev/logtide-php/releases/tag/v0.7.2
[0.7.1]: https://github.com/logtide-dev/logtide-php/releases/tag/v0.7.1
[0.7.0]: https://github.com/logtide-dev/logtide-php/releases/tag/v0.7.0
[0.1.0]: https://github.com/logtide-dev/logtide-php/releases/tag/v0.1.0
