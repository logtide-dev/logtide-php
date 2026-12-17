<?php

declare(strict_types=1);

namespace LogTide\WordPress;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\LogtideSdk;
use LogTide\State\HubInterface;
use LogTide\Tracing\HttpServerSpan;
use LogTide\Tracing\Span;
use LogTide\WordPress\Integration\DatabaseIntegration;
use LogTide\WordPress\Integration\HttpApiIntegration;
use LogTide\WordPress\Integration\WordPressIntegration;

class LogtideWordPress
{
    private static bool $initialized = false;

    private static ?Span $requestSpan = null;

    private function __construct()
    {
    }

    /**
     * Besides the SDK options: `slow_query_threshold_ms`, `trace_requests` (a server span for every web request,
     * default true) and `db_spans` (a CLIENT span per query when SAVEQUERIES is on, default true).
     *
     * @param array<string, mixed> $config
     */
    public static function init(array $config = []): HubInterface
    {
        if (self::$initialized) {
            return LogtideSdk::getCurrentHub();
        }

        $hub = LogtideSdk::init($config);
        self::$initialized = true;

        if (($config['trace_requests'] ?? true) !== false) {
            self::startRequestSpan($hub);
        }

        self::registerHooks($hub);
        self::registerIntegrations($config);

        return $hub;
    }

    /** The server span of this web request. Its name is the method: WordPress has no route template to add. */
    private static function startRequestSpan(HubInterface $hub): void
    {
        if (PHP_SAPI === 'cli' || !isset($_SERVER['REQUEST_METHOD'])) {
            return;
        }

        try {
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';

            self::$requestSpan = HttpServerSpan::start(
                $hub,
                (string) $_SERVER['REQUEST_METHOD'],
                isset($_SERVER['HTTP_TRACEPARENT']) ? (string) $_SERVER['HTTP_TRACEPARENT'] : null,
                isset($_SERVER['HTTP_TRACESTATE']) ? (string) $_SERVER['HTTP_TRACESTATE'] : null,
                [
                    'http.url' => $host !== '' ? "{$scheme}://{$host}{$uri}" : $uri,
                    'http.target' => (string) (parse_url($uri, PHP_URL_PATH) ?: '/'),
                    'http.user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                ],
            );
        } catch (\Throwable) {
            // tracing must never break the site
        }
    }

    private static function finishRequestSpan(HubInterface $hub): void
    {
        $span = self::$requestSpan;
        if ($span === null) {
            return;
        }
        self::$requestSpan = null;

        try {
            $status = (int) (http_response_code() ?: 200);

            // a fatal error ends the request without a response: it is the exception of this span
            $exception = null;
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $status = max($status, 500);
                $exception = new \ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']);
            }

            HttpServerSpan::finish($hub, $span, $status, $exception);
        } catch (\Throwable) {
            // tracing must never break the site
        }
    }

    private static function registerHooks(HubInterface $hub): void
    {
        add_action('wp_loaded', static function () use ($hub): void {
            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::NAVIGATION,
                'WordPress loaded',
                category: 'wordpress.lifecycle',
            ));
        });

        // after the query spans (priority 1) and before the flush (priority 10)
        add_action('shutdown', static function () use ($hub): void {
            self::finishRequestSpan($hub);
        }, 5);

        add_action('shutdown', static function () use ($hub): void {
            $hub->flush();
        });

        add_filter('wp_die_handler', static function (callable $handler) use ($hub): callable {
            return static function ($message, $title = '', $args = []) use ($handler, $hub): void {
                if ($message instanceof \WP_Error) {
                    $hub->captureLog(
                        LogLevel::ERROR,
                        $message->get_error_message(),
                        ['code' => $message->get_error_code()],
                    );
                } elseif (is_string($message) && !empty($message)) {
                    $hub->captureLog(LogLevel::ERROR, $message);
                }

                $handler($message, $title, $args);
            };
        });

        add_action('wp_redirect', static function (string $location) use ($hub): string {
            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::NAVIGATION,
                "Redirect to {$location}",
                category: 'wordpress.redirect',
                data: ['url' => $location],
            ));
            return $location;
        });

        add_action('wp_mail', static function (array $args) use ($hub): array {
            $to = is_array($args['to']) ? implode(', ', $args['to']) : ($args['to'] ?? '');
            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::CUSTOM,
                "Sending email to {$to}",
                category: 'wordpress.mail',
                data: [
                    'to' => $to,
                    'subject' => $args['subject'] ?? '',
                ],
            ));
            return $args;
        });

        add_action('switch_blog', static function (int $newBlogId, int $prevBlogId) use ($hub): void {
            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::CUSTOM,
                "Switched blog from {$prevBlogId} to {$newBlogId}",
                category: 'wordpress.multisite',
                data: [
                    'from_blog_id' => $prevBlogId,
                    'to_blog_id' => $newBlogId,
                ],
            ));
        }, 10, 2);

        add_action('activated_plugin', static function (string $plugin) use ($hub): void {
            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::CUSTOM,
                "Plugin activated: {$plugin}",
                category: 'wordpress.plugin',
            ));
        });

        add_action('deactivated_plugin', static function (string $plugin) use ($hub): void {
            $hub->addBreadcrumb(new Breadcrumb(
                BreadcrumbType::CUSTOM,
                "Plugin deactivated: {$plugin}",
                category: 'wordpress.plugin',
            ));
        });
    }

    private static function registerIntegrations(array $config): void
    {
        $wpIntegration = new WordPressIntegration();
        $wpIntegration->setupOnce();

        $dbIntegration = new DatabaseIntegration(
            (float) ($config['slow_query_threshold_ms'] ?? 100.0),
            ($config['db_spans'] ?? true) !== false,
        );
        $dbIntegration->setupOnce();

        $httpIntegration = new HttpApiIntegration();
        $httpIntegration->setupOnce();
    }
}
