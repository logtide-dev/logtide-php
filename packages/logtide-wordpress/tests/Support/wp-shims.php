<?php

declare(strict_types=1);

// Just enough of WordPress for the integrations to run in unit tests.

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public function __construct(private string $code = '', private string $message = '')
        {
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_code(): string
        {
            return $this->code;
        }
    }
}

if (!function_exists('add_filter')) {
    /** @var array<string, array<int, callable>> */
    $GLOBALS['__wp_hooks'] = [];

    function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $GLOBALS['__wp_hooks'][$hook][$priority][] = $callback;
        return true;
    }

    function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
    {
        return add_filter($hook, $callback, $priority, $args);
    }

    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        $callbacks = $GLOBALS['__wp_hooks'][$hook] ?? [];
        ksort($callbacks);
        foreach ($callbacks as $group) {
            foreach ($group as $callback) {
                $value = $callback($value, ...$args);
            }
        }
        return $value;
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $callbacks = $GLOBALS['__wp_hooks'][$hook] ?? [];
        ksort($callbacks);
        foreach ($callbacks as $group) {
            foreach ($group as $callback) {
                $callback(...$args);
            }
        }
    }

    function wp_remote_retrieve_response_code(mixed $response): int
    {
        return (int) ($response['response']['code'] ?? 0);
    }
}
