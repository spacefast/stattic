<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/request-origin.php';
require_once __DIR__ . '/tracker.php';

// `/__spacefast/privacy`: what Spacefast Stats does on this Space, and the
// visitor's choice. The consent bar and the privacy notice link here; the
// Privacy Notice for Visitors to Our Users' Sites points here too. A plain page
// with a form and no script: the choice is the same `sf_consent` cookie the
// consent script reads (packages/space-client/src/consent/storage.ts), six months.

const STATTIC_SPACEFAST_PRIVACY_CHOICE_MAX_AGE = 15778800;

/**
 * What Stats does for a visitor who hasn't chosen, by mode. A private Space
 * (one whose home page needs an invitation) shows no banner and keeps the ID by
 * default in every mode, so it gets its own wording. A refusal is never the
 * default: it means Stats collects nothing.
 */
function _stattic_spacefast_privacy_default(string $mode, bool $private = false): string
{
    if ($private) {
        return 'This site is shared only with invited people. Unless you choose otherwise, Stats counts your visits and keeps the ID.';
    }
    return match ($mode) {
        'everyone' => 'Unless you choose otherwise, Stats counts your visits without an ID.',
        'never' => 'Unless you choose otherwise, Stats counts your visits and keeps the ID.',
        default => 'Unless you choose otherwise, Stats counts your visits without an ID in the EU, EEA, UK and Switzerland, and keeps the ID elsewhere.',
    };
}

function _stattic_spacefast_privacy_fragment(string $host, string $mode, ?string $choice, string $saved, bool $private = false): string
{
    $e = static fn (string $text): string => _stattic_html_escape($text);
    $radio = static fn (string $value, string $label, string $hint) =>
        '<label class="sf-sub" style="display:flex;gap:10px;align-items:flex-start">'
        . '<input type="radio" name="choice" value="' . $value . '"' . ($choice === $value ? ' checked' : '') . '>'
        . '<span>' . $e($label) . '<br><small>' . $e($hint) . '</small></span></label>';
    // The column, heading and spacing styles are PRIVACY_PAGE_CSS
    // (packages/common/src/utils/pages.ts); the page wraps this in `.sf-privacy`.
    $section = static fn (string $title, string $body) => '<h2>' . $e($title) . '</h2>' . $body;
    $p = static fn (string $text) => '<p class="sf-copy">' . $text . '</p>';
    return '<p class="sf-sub sf-privacy-host">' . $e($host) . '</p>'
        . $p('This site is hosted on <a href="https://spacefast.com/">Spacefast</a>, a service from <a href="https://automattic.com/">Automattic</a>. Spacefast also counts visits for the site’s owner, with Spacefast Stats. The owner sees totals such as how many people visited, which pages they read, how far they scrolled and where they came from. Nobody sees a list of individual visitors, and Stats never knows who a visitor is: it has no names, email addresses or accounts.')
        . '<form method="post" action="' . $e(STATTIC_SPACEFAST_PRIVACY_PATH) . '" class="sf-card">'
        . '<h2>Your choice on this site</h2>'
        . $radio('accept', 'Count my visits and remember this browser', 'Keeps a random ID for this site so return visits count as one visitor.')
        . $radio('reject', 'Don’t count my visits', 'Stats collects nothing from your visits to this site. Only your choice is stored, in a cookie.')
        . '<p class="sf-sub">' . $e(_stattic_spacefast_privacy_default($mode, $private)) . ' If this site asks for your consent with its own tool, the answer you give there is used instead.</p>'
        . '<div class="sf-actions" style="margin-top:24px"><button class="sf-button sf-button-sm" type="submit">Save Choice</button>'
        . ($saved !== '' ? '<span class="sf-sub" role="status">' . $e($saved) . '</span>' : '')
        . '</div></form>'
        . $section('What is collected', '<ul class="sf-copy">'
            . '<li>The page you viewed, the page that linked you here, and campaign tags in the link. Email addresses and ID-like codes in these are replaced before they leave your browser.</li>'
            . '<li>How long the page was in view and how far you scrolled.</li>'
            . '<li>Your browser and device type.</li>'
            . '<li>Your approximate location (country, region and city), worked out from your IP address.</li></ul>')
        . $section('What happens to your IP address',
            $p('Stats uses your IP address to work out your approximate location and to count each visitor once per day, using a code that changes every day and can’t be traced back to you. Stats then drops the IP address; its processing systems hold it for no more than 3 days.')
            . $p('Separately, like any web host, Spacefast records IP addresses in the server logs for every request to this site, and keeps them for up to 30 days for security and to keep the service running.'))
        . $section('Cookies and storage',
            $p('To recognize return visits, Stats can keep a random visitor ID in this browser for 13 months, and a session record for 30 minutes. The ID belongs to this site only and is never shared with other sites. Your choice above decides whether it does.')
            . $p('Recognizing return visits helps the site’s owner understand how people use the site over longer periods, find and fix problems, and improve it.'))
        . $section('Who sees the data',
            $p('The site’s owner sees the totals. Automattic processes the data for them and doesn’t sell it, use it for advertising, or combine it with other information about you.'))
        . $section('Other tools on this site',
            $p('This page covers Spacefast Stats only. The site’s owner may use other tools; ask them, or read their own privacy policy, for details.'))
        . $section('More information',
            $p('Read the <a href="https://automattic.com/privacy-notice/">Privacy Notice for Visitors to Our Users’ Sites</a>, or contact Automattic at privacypolicyupdates@automattic.com.'));
}

function _stattic_serve_spacefast_privacy(array $serving, string $requestHost, bool $open = false): never
{
    require_once __DIR__ . '/../shared/errors.php';
    $method = _stattic_runtime_request_method();
    if ($method !== 'GET' && $method !== 'HEAD' && $method !== 'POST') {
        _stattic_method_not_allowed('GET, HEAD, POST');
    }
    $headers = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'same-origin',
        'Content-Security-Policy' => "frame-ancestors 'none'",
    ];
    $host = _stattic_normalize_hostname($requestHost);
    $isPublic = _stattic_spacefast_space_is_public($serving, $host, $open);
    $tracker = _stattic_spacefast_tracker_config($serving);
    if ($tracker === null) {
        _stattic_serve_page('stats-privacy', [
            'status' => 200,
            'headers' => $headers,
            'negotiable' => false,
            'private' => !$isPublic,
            'allow_host_in_help_url' => $isPublic,
            'serving' => $serving,
            'fragment' => '<p class="sf-sub sf-privacy-host">' . _stattic_html_escape($host) . '</p>'
                . '<p class="sf-copy">This site doesn’t use Spacefast Stats.</p>',
        ]);
        exit;
    }
    // spacefast.com runs its own cookie banner, and its tracker never reads
    // `sf_consent`: point there instead of offering a choice that does nothing.
    if (_stattic_spacefast_consent_exempt_host($host)) {
        _stattic_serve_page('stats-privacy', [
            'status' => 200,
            'headers' => $headers,
            'negotiable' => false,
            'private' => !$isPublic,
            'allow_host_in_help_url' => $isPublic,
            'serving' => $serving,
            'fragment' => '<p class="sf-sub sf-privacy-host">' . _stattic_html_escape($host) . '</p>'
                . '<p class="sf-copy">This site asks for consent with its own cookie banner. Use it to change your choice.</p>',
        ]);
        exit;
    }
    $choice = $_COOKIE['sf_consent'] ?? null;
    $choice = $choice === 'accept' || $choice === 'reject' ? $choice : null;
    $saved = '';
    if ($method === 'POST') {
        $posted = $_POST['choice'] ?? null;
        if (!_stattic_access_same_origin_post($requestHost) || ($posted !== 'accept' && $posted !== 'reject')) {
            _stattic_serve_page('stats-privacy', [
                'status' => 403,
                'headers' => $headers,
                'negotiable' => false,
                'private' => !$isPublic,
                'allow_host_in_help_url' => $isPublic,
                'serving' => $serving,
                'code' => 'privacy_choice_refused',
                'fragment' => '<p class="sf-copy">That choice couldn’t be saved. Open this page on the site and try again.</p>',
            ]);
            exit;
        }
        _stattic_set_cookie('sf_consent', $posted, STATTIC_SPACEFAST_PRIVACY_CHOICE_MAX_AGE, false, true);
        $choice = $posted;
        $saved = $posted === 'accept'
            ? 'Saved. This browser is remembered on this site.'
            : 'Saved. Your visits to this site aren’t counted.';
    }
    _stattic_serve_page('stats-privacy', [
        'status' => 200,
        'headers' => $headers,
        'negotiable' => false,
        'private' => !$isPublic,
        'allow_host_in_help_url' => $isPublic,
        'serving' => $serving,
        'fragment' => _stattic_spacefast_privacy_fragment(
            $host,
            $tracker['banner'],
            $choice,
            $saved,
            !$isPublic
        ),
    ]);
    exit;
}
