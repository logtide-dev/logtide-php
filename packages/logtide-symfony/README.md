<p align="center">
  <img src="https://raw.githubusercontent.com/logtide-dev/logtide/main/docs/images/logo.png" alt="LogTide Logo" width="400">
</p>

<h1 align="center">logtide/logtide-symfony</h1>

<p align="center">
  <a href="https://packagist.org/packages/logtide/logtide-symfony"><img src="https://img.shields.io/packagist/v/logtide/logtide-symfony?color=blue" alt="Packagist"></a>
  <a href="../../LICENSE"><img src="https://img.shields.io/badge/License-MIT-blue.svg" alt="License"></a>
  <a href="https://symfony.com/"><img src="https://img.shields.io/badge/Symfony-6.4%2F7.x-000000.svg" alt="Symfony"></a>
</p>

<p align="center">
  <a href="https://logtide.dev">LogTide</a> Bundle for Symfony - automatic request tracing, error capture, and breadcrumbs.
</p>

---

## Features

- **Automatic request tracing** via `RequestSubscriber`
- **Console command tracing** via `ConsoleSubscriber`
- **W3C Trace Context** propagation (`traceparent` in/out)
- **Doctrine breadcrumbs** for database query tracking
- **Semantic configuration** - standard Symfony YAML/XML config
- **Symfony 6.4 and 7.x** support

## Installation

```bash
composer require logtide/logtide-symfony
```

Register the bundle in `config/bundles.php`:

```php
return [
    // ...
    LogTide\Symfony\LogtideBundle::class => ['all' => true],
];
```

---

## Quick Start

```yaml
# config/packages/logtide.yaml
logtide:
    dsn: '%env(LOGTIDE_DSN)%'
    service: 'my-symfony-app'
    environment: '%kernel.environment%'
```

Add `LOGTIDE_DSN` to your `.env`:

```env
LOGTIDE_DSN=https://lp_your_key@your-logtide-instance.com
```

---

## Configuration

```yaml
logtide:
    dsn: ~                       # LogTide DSN
    service: 'symfony'           # Service name
    environment: ~               # Environment (production, staging, ...)
    release: ~                   # Release / version identifier
    batch_size: 100              # Logs to batch before sending
    flush_interval: 5000         # ms; checked when data is added and between Messenger messages, no background timer
    max_buffer_size: 20000       # Max logs in buffer
    max_retries: 30              # Max retry attempts
    max_buffer_bytes: 16777216   # Max bytes in buffer
    max_batch_bytes: 5242880     # Max bytes in one request
    flush_timeout: 10000         # Milliseconds flush() may try on the command line
    traces_sample_rate: 1.0      # Sample rate for traces (0.0 to 1.0)
    debug: false                 # Enable debug logging
    send_default_pii: false      # Send personally identifiable information
```

---

## Event Subscribers

### RequestSubscriber

Automatically traces HTTP requests:
- Starts a SERVER span on `kernel.request`, parented to an incoming `traceparent` and following its sampled flag
- Names it `{METHOD} {path template}` (for example `GET /api/v1/users/{id}`) once the router has matched, and sets `http.route`
  to the template, not the route name. A request without a matched route is just `GET`. The template is read from the
  compiled route table, so the router service is needed (it is by default).
- Finishes the span on `kernel.response`; 5xx responses are errors and record the exception
- Captures errors on `kernel.exception`
- Finishes anything still open on `kernel.terminate`

### ConsoleSubscriber

Traces CLI commands:
- Starts a span named `console.command {name}` on `console.command`, in its own trace (a long running worker does not chain commands)
- Finishes the span on `console.terminate`; a non-zero exit is an error
- Captures errors on `console.error` and records the exception on the span

The Doctrine integration only offers `addQueryBreadcrumb()` and `captureSlowQuery()` for you to call; it is not hooked into
DBAL, so queries are not turned into spans automatically.

---

## Integrations

### SymfonyIntegration

Captures Symfony-specific context (kernel info, route parameters).

### DoctrineIntegration

Records Doctrine SQL queries as breadcrumbs. Requires `doctrine/dbal`.

---

## License

MIT License - see [LICENSE](../../LICENSE) for details.

## Links

- [LogTide Website](https://logtide.dev)
- [Documentation](https://logtide.dev/docs/sdks/symfony/)
- [GitHub](https://github.com/logtide-dev/logtide-php)
