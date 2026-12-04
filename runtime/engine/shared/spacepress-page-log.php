<?php
declare(strict_types=1);

namespace SpacePress\Wp;

// AppRouter in published builds calls error_log() directly from this namespace.
// Route its page failures through the host's App log writer. Keep PHP's usual
// behavior for every other caller and destination in the namespace.
function error_log(
    string $message,
    int $message_type = 0,
    ?string $destination = null,
    ?string $additional_headers = null
): bool {
    $prefix = 'SpacePress page ';
    if ($message_type === 0 && str_starts_with($message, $prefix)) {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];
        if (($caller['class'] ?? null) === AppRouter::class && ($caller['function'] ?? null) === 'failed') {
            $route = explode(' failed: ', substr($message, strlen($prefix)), 2)[0];
            $requestId = 'spr_' . bin2hex(random_bytes(12));
            \_stattic_spacepress_log('error', $message, ['requestId' => $requestId, 'handlerName' => $route]);

            if (!headers_sent()) {
                header('X-Spacefast-Request-Id: ' . $requestId);
            }
            add_action('wp_footer', static function () use ($requestId): void {
                if (http_response_code() === 500) {
                    echo '<p>', esc_html__('Request ID:'), ' <code>', esc_html($requestId), '</code></p>';
                }
            }, PHP_INT_MAX);
            return true;
        }
    }
    return \error_log($message, $message_type, $destination, $additional_headers);
}
