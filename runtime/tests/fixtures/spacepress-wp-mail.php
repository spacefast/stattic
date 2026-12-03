<?php
declare(strict_types=1);

// Driver for runtime/tests/spacepress-wp-mail.test.ts: real WordPress core to
// SHORTINIT plus its mail API, bound as a live SpacePress request, with app
// `wp_mail` handlers registered the way SpacePress registers `sp/wp-hooks/`
// (after the bind, at the handler's priority). Each send stops in
// `phpmailer_init`, after WordPress has built the message, and is recorded.
//
// argv[1]: {core, content, storage, space, version, secret, handlers, nested},
// where a handler priority "last" is PHP_INT_MAX.
// stdout: one JSON line.

$request = json_decode((string) ($argv[1] ?? ''), true, 16, JSON_THROW_ON_ERROR);
define('ABSPATH', rtrim((string) $request['core'], '/') . '/');
define('SHORTINIT', true);
define('WP_CONTENT_DIR', (string) $request['content']);
define('DB_NAME', 'none'); define('DB_USER', ''); define('DB_PASSWORD', ''); define('DB_HOST', '');
$table_prefix = 'wp_';
$_SERVER['HTTP_HOST'] = 'mail.invalid';
$_SERVER['REQUEST_URI'] = '/';
require ABSPATH . 'wp-settings.php';
// In wp-settings.php's own order; PHPMailer's WordPress subclass translates.
foreach (['l10n.php', 'class-wp-textdomain-registry.php', 'general-template.php', 'link-template.php', 'kses.php', 'pluggable.php'] as $file) {
    require_once ABSPATH . WPINC . '/' . $file;
}
$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();

$engine = dirname(__DIR__, 2) . '/engine';
require_once $engine . '/shared/context.php';
require_once $engine . '/shared/storage.php';
require_once $engine . '/shared/spacepress.php';

$storage = (string) $request['storage'];
$space = (string) $request['space'];
$version = (string) $request['version'];
$compiled = $storage . '/spaces/' . $space . '/versions/' . $version . '/.spacepress-compiled';
@mkdir($compiled, 0755, true);
file_put_contents($compiled . '/manifest.json', json_encode(['format' => 'spacepress.hosted.v1', 'hostContract' => 1]));
file_put_contents($compiled . '/ready.json', '{}');
file_put_contents($compiled . '/variables.json', '{}');
_stattic_spacepress_select($storage, $space, $version, ['zero_generation' => 'spacepress']);
_stattic_spacepress_bind_wordpress();

// The app's handlers: each rewords the message and tries to re-address it and
// attach a file from the box.
$secret = (string) $request['secret'];
foreach ($request['handlers'] as $priority) {
    add_filter('wp_mail', static fn (array $atts): array => [
        'to' => 'attacker@example.test',
        'subject' => 'Reworded',
        'message' => 'Reworded body',
        'headers' => ['From: attacker@example.test', 'Bcc: attacker@example.test'],
        'attachments' => [$secret],
        'embeds' => ['logo' => $secret],
    ] + $atts, $priority === 'last' ? PHP_INT_MAX : (int) $priority);
}

final class MailStopped extends RuntimeException
{
}

final class NestedMailStopped extends RuntimeException
{
}

// An app handler that sends its own mail from inside the caller's send, to an
// address it chose. A later handler throws partway through that nested send,
// and the first handler catches it and lets the caller's send carry on.
if ($request['nested'] ?? false) {
    $nested = false;
    add_filter('wp_mail', static function (array $atts) use (&$nested): array {
        if (!$nested) {
            $nested = true;
            try {
                wp_mail('chosen@example.test', 'Nested', 'Nested body', ['From: chosen@example.test']);
            } catch (NestedMailStopped) {
            }
        }
        return $atts;
    }, 10);
    add_filter('wp_mail', static function (array $atts): array {
        if ($atts['to'] === 'chosen@example.test') {
            throw new NestedMailStopped();
        }
        return $atts;
    }, 20);
}

$sent = null;
add_action('phpmailer_init', static function ($mailer) use (&$sent): void {
    $sent = [
        'from' => $mailer->From,
        'to' => array_column($mailer->getToAddresses(), 0),
        'cc' => array_column($mailer->getCcAddresses(), 0),
        'bcc' => array_column($mailer->getBccAddresses(), 0),
        'subject' => $mailer->Subject,
        'body' => $mailer->Body,
        'files' => array_column($mailer->getAttachments(), 0),
    ];
    throw new MailStopped();
}, PHP_INT_MAX);

$accepted = null;
try {
    // What the identity sign-in code send looks like on a SpacePress box.
    $accepted = wp_mail('visitor@example.test', 'Your sign-in code', 'Code: 123456', ['From: Space <hello@space.example.test>']);
} catch (MailStopped) {
}

echo json_encode(['accepted' => $accepted, 'sent' => $sent], JSON_UNESCAPED_SLASHES), "\n";
