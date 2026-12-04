<?php
declare(strict_types=1);

const STATTIC_SPACE_MAIL_ENDPOINT_PATH = '/__spacefast/mail.php';
const STATTIC_SPACE_MAIL_GRANT_SERVER_VAR = 'HTTP_X_SF_MAIL_GRANT';
const STATTIC_SPACE_MAIL_GRANT_TTL_SECONDS = 300;
const STATTIC_SPACE_MAIL_REQUEST_MAX_BYTES = 1048576;
// Caps each SMTP operation wait (connect, reply, and multi-line read) instead
// of PHPMailer's default 300s per wait.
const STATTIC_SPACE_MAIL_SMTP_TIMEOUT_SECONDS = 10;
// Caps overall wall-clock elapsed time for one mail send (matching the broker's
// 15s budget) across connect, commands, and multi-line reads on the SMTP
// instance. `email-usage.lock` is also released before SMTP I/O begins.
const STATTIC_SPACE_MAIL_TOTAL_TIMEOUT_SECONDS = 15;
// Matches EMAIL_IN_FLIGHT_MAX in crates/stattic-zero-runner/src/services.rs so
// in-process SpacePress sends and Worker service-broker sends share the same
// box concurrency cap.
const STATTIC_SPACE_MAIL_IN_FLIGHT_MAX = 4;

/**
 * Matches email_sender_matches() in crates/stattic-zero-runner/src/services.rs:
 * dot-atom ASCII local part (<= 64 chars) on the Space's authorized domain.
 */
function _stattic_space_mail_sender_matches(string $address, string $expectedDomain): bool
{
    $at = strpos($address, '@');
    if ($at === false || strpos($address, '@', $at + 1) !== false) {
        return false;
    }
    $local = substr($address, 0, $at);
    $domain = substr($address, $at + 1);
    if ($local === '' || strlen($local) > 64 || strcasecmp($domain, $expectedDomain) !== 0) {
        return false;
    }
    foreach (explode('.', $local) as $atom) {
        if ($atom === '' || preg_match("/\A[A-Za-z0-9!#$%&'*+\-\/=?^_`{|}~]+\z/", $atom) !== 1) {
            return false;
        }
    }
    return true;
}

/**
 * Hold one of the box's non-blocking send slots (`runtime/space-mail-slot-N.lock`)
 * while running `$callback`. Returns `['busy' => true, 'accepted' => false]` when
 * every slot is held. Throws `StatticRuntimePrivateStorageUnavailable` if private
 * storage cannot be opened or locked.
 *
 * @param callable():bool $callback
 * @return array{busy:bool,accepted:bool}
 */
function _stattic_space_mail_with_slot(string $privateRoot, callable $callback): array
{
    require_once __DIR__ . '/storage.php';
    $directory = rtrim($privateRoot, '/') . '/runtime';
    if (!_stattic_runtime_mkdir_soft($directory)) {
        throw new StatticRuntimePrivateStorageUnavailable('private_storage_unavailable');
    }
    $handle = null;
    for ($slot = 0; $slot < STATTIC_SPACE_MAIL_IN_FLIGHT_MAX; $slot++) {
        $result = _stattic_lock_try_slot($directory . '/space-mail-slot-' . $slot . '.lock');
        if ($result === 'error') {
            throw new StatticRuntimePrivateStorageUnavailable('private_storage_unavailable');
        }
        if (is_resource($result)) {
            $handle = $result;
            break;
        }
    }
    if (!is_resource($handle)) {
        return ['busy' => true, 'accepted' => false];
    }
    try {
        return ['busy' => false, 'accepted' => (bool) $callback()];
    } finally {
        _stattic_lock_release_slot($handle);
    }
}

/**
 * In-process re-entrancy guard for mail delivery. Refuses nested sends invoked
 * from inside `wp_mail` hooks while an outer send is already executing.
 */
function &_stattic_space_mail_active(): bool
{
    static $active = false;
    return $active;
}

function _stattic_space_mail_address(mixed $value): ?string
{
    if (!is_array($value) || !is_string($value['email'] ?? null)) {
        return null;
    }
    $email = trim($value['email']);
    // WordPress splits address headers on commas, including quoted local parts.
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || str_contains($email, ',')) {
        return null;
    }
    if (!array_key_exists('name', $value)) {
        return $email;
    }
    if (!is_string($value['name']) || $value['name'] === '' || preg_match('/[\r\n\0]/', $value['name']) === 1 || preg_match('//u', $value['name']) !== 1) {
        return null;
    }
    // WordPress splits Cc/Bcc/Reply-To on commas even inside quoted names.
    // Keep encoded-words below RFC 2047's 75-character limit, without splitting UTF-8.
    $name = $value['name'];
    $words = [];
    $length = strlen($name);
    for ($offset = 0; $offset < $length; $offset = $end) {
        $end = min($offset + 45, $length);
        while ($end < $length && (ord($name[$end]) & 0xC0) === 0x80) {
            $end--;
        }
        $words[] = '=?UTF-8?B?' . base64_encode(substr($name, $offset, $end - $offset)) . '?=';
    }
    return implode(' ', $words) . ' <' . $email . '>';
}

/** @return list<string>|null */
function _stattic_space_mail_addresses(mixed $value, bool $allowEmpty): ?array
{
    if (!is_array($value) || !array_is_list($value) || (!$allowEmpty && count($value) === 0)) {
        return null;
    }
    $addresses = [];
    foreach ($value as $address) {
        $formatted = _stattic_space_mail_address($address);
        if ($formatted === null) {
            return null;
        }
        $addresses[] = $formatted;
    }
    return $addresses;
}

/**
 * Map a normalized email message to wp_mail() arguments.
 * Invalid addresses or headers return null before reaching the transport.
 *
 * @return array{to:list<string>,subject:string,message:string,headers:list<string>,alt_body:?string,recipients:int}|null
 */
function _stattic_space_mail_arguments(array $payload): ?array
{
    $from = _stattic_space_mail_address($payload['from'] ?? null);
    $to = _stattic_space_mail_addresses($payload['to'] ?? null, false);
    $cc = array_key_exists('cc', $payload)
        ? _stattic_space_mail_addresses($payload['cc'], true)
        : [];
    $bcc = array_key_exists('bcc', $payload)
        ? _stattic_space_mail_addresses($payload['bcc'], true)
        : [];
    $replyTo = array_key_exists('replyTo', $payload)
        ? _stattic_space_mail_address($payload['replyTo'])
        : $from;
    $subject = is_string($payload['subject'] ?? null) ? $payload['subject'] : '';
    if (
        $from === null || $to === null || $cc === null || $bcc === null || $replyTo === null
        || $subject === '' || preg_match('/[\r\n\0]/', $subject) === 1
    ) {
        return null;
    }

    $text = is_string($payload['text'] ?? null) ? $payload['text'] : null;
    $html = is_string($payload['html'] ?? null) ? $payload['html'] : null;
    if ($html !== null) {
        $message = $html;
        $altBody = $text;
        $contentType = 'text/html; charset=UTF-8';
    } elseif ($text !== null) {
        $message = $text;
        $altBody = null;
        $contentType = null;
    } else {
        return null;
    }

    $headers = [
        'From: ' . $from,
        'Reply-To: ' . $replyTo,
    ];
    if ($cc !== []) {
        $headers[] = 'Cc: ' . implode(', ', $cc);
    }
    if ($bcc !== []) {
        $headers[] = 'Bcc: ' . implode(', ', $bcc);
    }
    if ($contentType !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    $reserved = ['from', 'to', 'cc', 'bcc', 'reply-to', 'content-type', 'message-id'];
    $custom = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
    foreach ($custom as $name => $value) {
        if (
            !is_string($name) || preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1
            || in_array(strtolower($name), $reserved, true)
            || !is_string($value) || preg_match('/[\r\n\0]/', $value) === 1
        ) {
            return null;
        }
        $headers[] = $name . ': ' . $value;
    }

    return [
        'to' => $to,
        'subject' => $subject,
        'message' => $message,
        'headers' => $headers,
        'alt_body' => $altBody,
        'recipients' => count($to) + count($cc) + count($bcc),
        'from_named' => is_array($payload['from'] ?? null) && array_key_exists('name', $payload['from']),
    ];
}

/**
 * A grant lets the service broker send for one Space. Only the runtime can mint
 * one: the key never leaves this box's private root, and tenant code never sees
 * the broker's environment. The claims are the allowance the route granted when
 * the handler started.
 */
function _stattic_space_mail_mint_grant(string $privateRoot, string $spaceId, string $senderDomain, int $limit): ?string
{
    require_once __DIR__ . '/storage.php';
    $key = _stattic_lazy_minted_secret($privateRoot, 'space-mail-key', 32);
    if (!is_string($key) || $spaceId === '' || $senderDomain === '' || $limit <= 0) {
        return null;
    }
    $encoded = _stattic_base64url_encode((string) json_encode([
        'space_id' => $spaceId,
        'sender_domain' => $senderDomain,
        'limit' => $limit,
        'exp' => time() + STATTIC_SPACE_MAIL_GRANT_TTL_SECONDS,
    ]));
    return $encoded . '.' . hash_hmac('sha256', $encoded, $key);
}

/** @return array{space_id:string,sender_domain:string,limit:int,exp:int}|null */
function _stattic_space_mail_verify_grant(string $privateRoot, string $grant): ?array
{
    require_once __DIR__ . '/storage.php';
    $parts = explode('.', $grant);
    if (count($parts) !== 2) {
        return null;
    }
    $key = _stattic_lazy_minted_secret($privateRoot, 'space-mail-key', 32);
    if (!is_string($key) || !hash_equals(hash_hmac('sha256', $parts[0], $key), $parts[1])) {
        return null;
    }
    $claims = json_decode(_stattic_base64url_decode($parts[0]), true);
    if (
        !is_array($claims)
        || !is_string($claims['space_id'] ?? null) || $claims['space_id'] === ''
        || !is_string($claims['sender_domain'] ?? null) || $claims['sender_domain'] === ''
        || !is_int($claims['limit'] ?? null) || $claims['limit'] <= 0
        || !is_int($claims['exp'] ?? null) || $claims['exp'] < time()
    ) {
        return null;
    }
    return $claims;
}

/**
 * Atomic's mail plugin authenticates with the request Host, so set it to the
 * sending identity whichever hostname carried this request.
 */
function _stattic_space_mail_bootstrap(string $publicRoot, string $senderDomain): bool
{
    if (!is_file($publicRoot . '/wp-load.php')) {
        return false;
    }
    $_SERVER['HTTP_HOST'] = $senderDomain;
    $_SERVER['SERVER_NAME'] = $senderDomain;
    $_SERVER['HTTPS'] = 'on';
    require_once $publicRoot . '/wp-load.php';
    return function_exists('wp_mail');
}

/**
 * Build an SMTP transport bounded by an overall wall-clock `$deadline` across
 * connect, every command, every DATA body write (`client_send`), and every
 * multi-line read (including DATA END).
 */
function _stattic_space_mail_bounded_smtp(float $deadline): \PHPMailer\PHPMailer\SMTP
{
    return new class($deadline) extends \PHPMailer\PHPMailer\SMTP {
        public function __construct(private readonly float $deadline)
        {
        }

        private function remainingBudget(): int
        {
            $remaining = $this->deadline - microtime(true);
            if ($remaining <= 0) {
                $this->setError('Space mail send deadline exceeded');
                if ($this->connected()) {
                    $this->close();
                }
                return 0;
            }
            return min(STATTIC_SPACE_MAIL_SMTP_TIMEOUT_SECONDS, max(1, (int) ceil($remaining)));
        }

        public function connect($host, $port = null, $timeout = 30, $options = [])
        {
            $budget = $this->remainingBudget();
            if ($budget <= 0) {
                return false;
            }
            $this->Timeout = min($budget, max(1, (int) $timeout));
            $this->Timelimit = min($budget, max(1, (int) $this->Timelimit));
            return parent::connect($host, $port, $this->Timeout, $options);
        }

        protected function sendCommand($command, $commandstring, $expect)
        {
            $budget = $this->remainingBudget();
            if ($budget <= 0) {
                return false;
            }
            $this->Timeout = min($budget, max(1, (int) $this->Timeout));
            $this->Timelimit = min($budget, max(1, (int) $this->Timelimit));
            return parent::sendCommand($command, $commandstring, $expect);
        }

        public function client_send($data, $command = '')
        {
            $budget = $this->remainingBudget();
            if ($budget <= 0 || !is_resource($this->smtp_conn)) {
                return false;
            }
            $this->Timeout = min($budget, max(1, (int) $this->Timeout));
            $this->Timelimit = min($budget, max(1, (int) $this->Timelimit));
            @stream_set_timeout($this->smtp_conn, $budget);
            return parent::client_send($data, $command);
        }

        protected function get_lines()
        {
            $budget = $this->remainingBudget();
            if ($budget <= 0) {
                return '';
            }
            $this->Timeout = min($budget, max(1, (int) $this->Timeout));
            $this->Timelimit = min($budget, max(1, (int) $this->Timelimit));
            return parent::get_lines();
        }
    };
}

function _stattic_space_mail_transport(array $mail, string $senderDomain): bool
{
    $wpMailDepth = static function (): int {
        $depth = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'wp_mail' && !isset($frame['class'])) {
                $depth++;
            }
        }
        return $depth;
    };
    $targetDepth = $wpMailDepth() + 1;
    $applied = false;
    $deadline = microtime(true) + STATTIC_SPACE_MAIL_TOTAL_TIMEOUT_SECONDS;
    $boundMailer = null;
    $previousSmtp = null;
    $boundedSmtp = null;
    $configure = static function (mixed $mailer) use (
        $mail,
        $senderDomain,
        $wpMailDepth,
        $targetDepth,
        $deadline,
        &$applied,
        &$boundMailer,
        &$previousSmtp,
        &$boundedSmtp,
    ): void {
        if ($applied || !is_object($mailer) || $wpMailDepth() !== $targetDepth) {
            return;
        }
        $applied = true;
        if (is_string($mail['alt_body'])) {
            $mailer->AltBody = $mail['alt_body'];
        }
        // WordPress would otherwise sign an unnamed message as "WordPress".
        if (!$mail['from_named']) {
            $mailer->FromName = $senderDomain;
        }
        // Timeout bounds the connect and each reply; Timelimit each multi-line read.
        $timeout = (int) ($mailer->Timeout ?? 0);
        if ($timeout <= 0 || $timeout > STATTIC_SPACE_MAIL_SMTP_TIMEOUT_SECONDS) {
            $mailer->Timeout = STATTIC_SPACE_MAIL_SMTP_TIMEOUT_SECONDS;
        }
        $smtp = class_exists('PHPMailer\\PHPMailer\\SMTP', false) && method_exists($mailer, 'getSMTPInstance')
            ? $mailer->getSMTPInstance()
            : null;
        if (is_object($smtp)) {
            if (
                get_class($smtp) === 'PHPMailer\\PHPMailer\\SMTP'
                && method_exists($mailer, 'setSMTPInstance')
                && !$smtp->connected()
            ) {
                $bounded = _stattic_space_mail_bounded_smtp($deadline);
                $bounded->do_debug = $smtp->do_debug;
                $bounded->Debugoutput = $smtp->Debugoutput;
                $bounded->do_verp = $smtp->do_verp;
                $bounded->Timeout = $smtp->Timeout;
                $bounded->Timelimit = $smtp->Timelimit;
                $mailer->setSMTPInstance($bounded);
                $boundMailer = $mailer;
                $previousSmtp = $smtp;
                $boundedSmtp = $bounded;
                $smtp = $bounded;
            }
            if ((int) $smtp->Timelimit <= 0 || (int) $smtp->Timelimit > STATTIC_SPACE_MAIL_SMTP_TIMEOUT_SECONDS) {
                $smtp->Timelimit = STATTIC_SPACE_MAIL_SMTP_TIMEOUT_SECONDS;
            }
        }
    };
    // Late, so the provider's own transport settings are already in place.
    add_action('phpmailer_init', $configure, PHP_INT_MAX - 1);
    try {
        return wp_mail($mail['to'], $mail['subject'], $mail['message'], $mail['headers']);
    } finally {
        remove_action('phpmailer_init', $configure, PHP_INT_MAX - 1);
        if (is_object($boundMailer) && is_object($previousSmtp)) {
            if (is_object($boundedSmtp) && $boundedSmtp->connected()) {
                $boundedSmtp->close();
            }
            $boundMailer->setSMTPInstance($previousSmtp);
        }
    }
}

/**
 * Reserve daily recipient allowance, scope Host/HTTPS to the Space's authorized
 * sender domain for Atomic's mail plugin, and hand off to `wp_mail()` in the
 * current WordPress process. Refunds quota atomically when `wp_mail()` explicitly
 * returns false, without holding `email-usage.lock` across transport I/O.
 *
 * @param array{to:list<string>,subject:string,message:string,headers:list<string>,alt_body:?string,recipients:int,from_named:bool} $mail
 */
function _stattic_space_mail_deliver(
    array $mail,
    string $privateRoot,
    string $spaceId,
    string $senderDomain,
    int $limit
): bool {
    require_once __DIR__ . '/storage.php';
    require_once __DIR__ . '/context.php';
    $active = &_stattic_space_mail_active();
    if ($active) {
        throw new RuntimeException('Space mail refused: reentrant_send');
    }
    $recipients = $mail['recipients'];
    $root = _stattic_space_root($privateRoot, $spaceId);
    if (!_stattic_runtime_mkdir_soft($root)) {
        throw new StatticRuntimePrivateStorageUnavailable('private_storage_unavailable');
    }
    $lockPath = $root . '/email-usage.lock';
    $usagePath = $root . '/email-usage.json';

    // Reserve under a short-lived lock and release before transport I/O so
    // concurrent sends on the box never stall behind SMTP while holding send slots.
    $reservedDay = _stattic_lock_with(
        $lockPath,
        STATTIC_LOCK_WAIT,
        static function (): never {
            throw new StatticRuntimePrivateStorageUnavailable('private_storage_unavailable');
        },
        static function () use ($usagePath, $limit, $recipients): ?string {
            $day = gmdate('Y-m-d');
            $previous = _stattic_runtime_read_json($usagePath);
            if ($previous === false) {
                throw new StatticRuntimePrivateStorageUnavailable('private_storage_unavailable');
            }
            $used = is_array($previous) && ($previous['day'] ?? null) === $day
                ? max(0, (int) ($previous['recipients'] ?? 0))
                : 0;
            if ($used + $recipients > $limit) {
                return null;
            }
            // Reserve before transport acceptance: an interrupted ambiguous
            // send consumes allowance. wp.cloud's email meter is the usage.
            _stattic_runtime_write_json_atomic(
                $usagePath,
                ['day' => $day, 'recipients' => $used + $recipients],
                true,
            );
            return $day;
        },
    );
    if ($reservedDay === null) {
        return false;
    }

    $savedServer = [];
    foreach (['HTTP_HOST', 'SERVER_NAME', 'HTTPS'] as $key) {
        $savedServer[$key] = [array_key_exists($key, $_SERVER), $_SERVER[$key] ?? null];
    }
    $_SERVER['HTTP_HOST'] = $senderDomain;
    $_SERVER['SERVER_NAME'] = $senderDomain;
    $_SERVER['HTTPS'] = 'on';
    $active = true;
    try {
        $accepted = _stattic_space_mail_transport($mail, $senderDomain);
    } finally {
        $active = false;
        foreach ($savedServer as $key => [$existed, $value]) {
            if ($existed) {
                $_SERVER[$key] = $value;
            } else {
                unset($_SERVER[$key]);
            }
        }
    }

    if (!$accepted) {
        // Re-read current usage under the lock and decrement atomically so a
        // concurrent send's reservation on the same day is never overwritten.
        try {
            _stattic_lock_with(
                $lockPath,
                STATTIC_LOCK_WAIT,
                null,
                static function () use ($usagePath, $reservedDay, $recipients): void {
                    $currentRecord = _stattic_runtime_read_json($usagePath);
                    if (!is_array($currentRecord) || ($currentRecord['day'] ?? null) !== $reservedDay) {
                        return;
                    }
                    $current = (int) ($currentRecord['recipients'] ?? 0);
                    _stattic_runtime_write_json_atomic(
                        $usagePath,
                        ['day' => $reservedDay, 'recipients' => max(0, $current - $recipients)],
                        true,
                    );
                },
            );
        } catch (StatticRuntimePrivateStorageUnavailable) {
            // Keep the conservative reservation rather than crashing after refusal.
        }
    }
    return $accepted;
}

/** @param array{space_id:string,sender_domain:string,limit:int,exp:int} $grant */
function _stattic_space_mail_send(array $payload, string $publicRoot, string $privateRoot, array $grant): bool
{
    $mail = _stattic_space_mail_arguments($payload);
    if ($mail === null) {
        return false;
    }
    $from = is_string($payload['from']['email'] ?? null) ? trim($payload['from']['email']) : '';
    $senderDomain = strtolower($grant['sender_domain']);
    if (!_stattic_space_mail_sender_matches($from, $senderDomain)) {
        return false;
    }
    // Load WordPress first: a bootstrap that exits has reserved nothing, and no
    // lock is held while it runs.
    if (!_stattic_space_mail_bootstrap($publicRoot, $senderDomain)) {
        return false;
    }
    return _stattic_space_mail_deliver($mail, $privateRoot, $grant['space_id'], $senderDomain, $grant['limit']);
}
