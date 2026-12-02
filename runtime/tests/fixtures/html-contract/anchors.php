<?php
declare(strict_types=1);

// Where the runtime's two HTML lanes put markup in each page of anchors.json,
// printed as JSON for runtime/tests/html-anchor-contract.test.ts. Byte offsets
// are into the page as written, null where a lane places nothing.
//   static:  the head splice a static page gets (_stattic_splice_head_markup).
//   dynamic: the streaming filter a dynamic response passes through
//            (_stattic_html_insert_filter), once with the page written whole
//            and once in `writeSize`-byte writes.
require_once __DIR__ . '/../../../engine/shared/html-insert.php';

/** @return array<string, int|null> where each marker went, in source bytes */
function source_offsets(string $output, array $markers): array
{
    $found = [];
    foreach ($markers as $key => $marker) {
        $at = strpos($output, $marker);
        $found[$key] = $at === false ? null : $at;
    }
    $offsets = [];
    foreach ($found as $key => $at) {
        if ($at === null) {
            $offsets[$key] = null;
            continue;
        }
        // Markers placed earlier in the output shift this one.
        $shift = 0;
        foreach ($found as $other => $otherAt) {
            if ($other !== $key && $otherAt !== null && $otherAt < $at) {
                $shift += strlen($markers[$other]);
            }
        }
        $offsets[$key] = $at - $shift;
    }
    return $offsets;
}

function static_offsets(string $html): array
{
    $output = _stattic_splice_head_markup($html, '<!--H-->');
    if (str_replace('<!--H-->', '', $output) !== $html) {
        throw new RuntimeException('the head splice changed bytes besides placing its markup');
    }
    return source_offsets($output, ['head' => '<!--H-->']);
}

function dynamic_offsets(string $html, int $size): array
{
    $markers = ['head' => '<!--H-->', 'bodyStart' => '<!--S-->', 'bodyEnd' => '<!--E-->'];
    $state = ['mode' => 'head', 'held' => '', 'lex' => [], 'scan' => [], 'journaled' => true];
    $payload = ['head' => $markers['head'], 'bodyStart' => $markers['bodyStart'], 'bodyEnd' => $markers['bodyEnd'], 'sdk' => ''];
    $chunks = str_split($html, $size);
    $output = '';
    foreach ($chunks as $index => $chunk) {
        $output .= _stattic_html_insert_filter($state, $payload, $chunk, $index === count($chunks) - 1 ? PHP_OUTPUT_HANDLER_FINAL : 0);
    }
    if (str_replace($markers, '', $output) !== $html) {
        throw new RuntimeException('the filter changed bytes besides placing its markup');
    }
    $offsets = source_offsets($output, $markers);
    // A lane that places nothing keeps every byte.
    if ($offsets === ['head' => null, 'bodyStart' => null, 'bodyEnd' => null] && $output !== $html) {
        throw new RuntimeException('the filter changed a page it placed nothing in');
    }
    return $offsets;
}

$fixture = json_decode((string) file_get_contents(__DIR__ . '/anchors.json'), true, 512, JSON_THROW_ON_ERROR);
$results = [];
foreach ($fixture['cases'] as $case) {
    $html = str_replace('%PAD%', str_repeat('x', (int) ($case['pad'] ?? 0)), $case['html']);
    $results[$case['name']] = [
        'static' => static_offsets($html),
        'dynamic' => dynamic_offsets($html, strlen($html)),
        'dynamicInWrites' => dynamic_offsets($html, (int) $fixture['writeSize']),
    ];
}
echo json_encode($results, JSON_THROW_ON_ERROR);
