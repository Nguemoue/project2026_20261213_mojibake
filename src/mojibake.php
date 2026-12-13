<?php

declare(strict_types=1);

/**
 * Repair UTF-8 mojibake (cafÃ© → café) and raw Windows-1252 text.
 * Zero dependencies. PHP >= 8.1. SPDX-License-Identifier: MIT
 */

const MOJIBAKE_VERSION = '1.0.0';
const MOJIBAKE_MAX_PASSES = 4;
const MOJIBAKE_MAX_BYTES = 33554432;

function mojibake_cp1252_decode_table(): array
{
    static $table = null;
    if ($table !== null) {
        return $table;
    }

    $table = [];
    for ($byte = 0; $byte <= 255; $byte++) {
        $table[$byte] = $byte;
    }

    $special = [
        0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E,
        0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02C6,
        0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152,
        0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C,
        0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014,
        0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A,
        0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
    ];
    foreach ($special as $byte => $codepoint) {
        $table[$byte] = $codepoint;
    }

    return $table;
}

function mojibake_cp_to_cp1252(int $codepoint): ?int
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (mojibake_cp1252_decode_table() as $byte => $unicode) {
            $map[$unicode] = $byte;
        }
        for ($byte = 0x80; $byte <= 0x9F; $byte++) {
            if (!isset($map[$byte])) {
                $map[$byte] = $byte;
            }
        }
    }

    return $map[$codepoint] ?? null;
}

function mojibake_utf8_encode_cp(int $codepoint): string
{
    if ($codepoint < 0 || $codepoint > 0x10FFFF || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
        return "\u{FFFD}";
    }
    if ($codepoint <= 0x7F) {
        return chr($codepoint);
    }
    if ($codepoint <= 0x7FF) {
        return chr(0xC0 | ($codepoint >> 6)) . chr(0x80 | ($codepoint & 0x3F));
    }
    if ($codepoint <= 0xFFFF) {
        return chr(0xE0 | ($codepoint >> 12))
            . chr(0x80 | (($codepoint >> 6) & 0x3F))
            . chr(0x80 | ($codepoint & 0x3F));
    }

    return chr(0xF0 | ($codepoint >> 18))
        . chr(0x80 | (($codepoint >> 12) & 0x3F))
        . chr(0x80 | (($codepoint >> 6) & 0x3F))
        . chr(0x80 | ($codepoint & 0x3F));
}

/** @return array{0:int,1:int}|null [codepoint, byte length] */
function mojibake_read_cp(string $text, int $offset, int $length): ?array
{
    if ($offset >= $length) {
        return null;
    }

    $b0 = ord($text[$offset]);
    if ($b0 <= 0x7F) {
        return [$b0, 1];
    }

    if ($b0 >= 0xC2 && $b0 <= 0xDF) {
        if ($offset + 1 >= $length) {
            return null;
        }
        $b1 = ord($text[$offset + 1]);
        if (($b1 & 0xC0) !== 0x80) {
            return null;
        }
        $codepoint = (($b0 & 0x1F) << 6) | ($b1 & 0x3F);
        return $codepoint >= 0x80 ? [$codepoint, 2] : null;
    }

    if ($b0 >= 0xE0 && $b0 <= 0xEF) {
        if ($offset + 2 >= $length) {
            return null;
        }
        $b1 = ord($text[$offset + 1]);
        $b2 = ord($text[$offset + 2]);
        if (($b1 & 0xC0) !== 0x80 || ($b2 & 0xC0) !== 0x80) {
            return null;
        }
        $codepoint = (($b0 & 0x0F) << 12) | (($b1 & 0x3F) << 6) | ($b2 & 0x3F);
        if ($codepoint < 0x800 || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
            return null;
        }
        return [$codepoint, 3];
    }

    if ($b0 >= 0xF0 && $b0 <= 0xF4) {
        if ($offset + 3 >= $length) {
            return null;
        }
        $b1 = ord($text[$offset + 1]);
        $b2 = ord($text[$offset + 2]);
        $b3 = ord($text[$offset + 3]);
        if (($b1 & 0xC0) !== 0x80 || ($b2 & 0xC0) !== 0x80 || ($b3 & 0xC0) !== 0x80) {
            return null;
        }
        $codepoint = (($b0 & 0x07) << 18) | (($b1 & 0x3F) << 12) | (($b2 & 0x3F) << 6) | ($b3 & 0x3F);
        if ($codepoint < 0x10000 || $codepoint > 0x10FFFF) {
            return null;
        }
        return [$codepoint, 4];
    }

    return null;
}

function mojibake_is_utf8(string $text): bool
{
    $length = strlen($text);
    $offset = 0;
    while ($offset < $length) {
        $read = mojibake_read_cp($text, $offset, $length);
        if ($read === null) {
            return false;
        }
        $offset += $read[1];
    }

    return true;
}

function mojibake_score_cps(array $codepoints): int
{
    $count = count($codepoints);
    $score = 0;
    for ($i = 0; $i < $count; $i++) {
        if ($codepoints[$i] === 0xFFFD) {
            $score += 4;
        }
        if ($i + 1 >= $count) {
            continue;
        }
        $nextByte = mojibake_cp_to_cp1252($codepoints[$i + 1]);
        if ($nextByte === null || $nextByte < 0x80) {
            continue;
        }
        $current = $codepoints[$i];
        if ($current === 0x00C2 || $current === 0x00C3 || $current === 0x00C4 || $current === 0x00C5 || $current === 0x00C6) {
            $score += 2;
        } elseif ($current === 0x00E2 && ($nextByte === 0x80 || $nextByte === 0x82 || $nextByte === 0x84)) {
            $score += 2;
        } elseif ($current === 0x00EF && $codepoints[$i + 1] === 0x00BB) {
            $score += 2;
        }
    }

    return $score;
}

function mojibake_maybe_dirty(string $text): bool
{
    return str_contains($text, "\xC3\x83")
        || str_contains($text, "\xC3\x82")
        || str_contains($text, "\xC3\x84")
        || str_contains($text, "\xC3\x85")
        || str_contains($text, "\xC3\x86")
        || str_contains($text, "\xC3\xA2\xE2\x82\xAC")
        || str_contains($text, "\xC3\xA2\xE2\x80\x9A")
        || str_contains($text, "\xC3\xA2\xE2\x80\x9E")
        || str_contains($text, "\xC3\xAF\xC2\xBB");
}

/** @return array{text:string,bytes:int}|null */
function mojibake_try_at(string $text, int $offset, int $length): ?array
{
    $first = mojibake_read_cp($text, $offset, $length);
    if ($first === null) {
        return null;
    }

    [$codepoint, $nbytes] = $first;
    $lead = mojibake_cp_to_cp1252($codepoint);
    if ($lead === null || $lead < 0xC2 || $lead > 0xF4) {
        return null;
    }

    $need = $lead <= 0xDF ? 2 : ($lead <= 0xEF ? 3 : 4);
    $raw = chr($lead);
    $span = [$codepoint];
    $pos = $offset + $nbytes;
    $consumed = $nbytes;

    for ($k = 1; $k < $need; $k++) {
        $next = mojibake_read_cp($text, $pos, $length);
        if ($next === null) {
            return null;
        }
        $byte = mojibake_cp_to_cp1252($next[0]);
        if ($byte === null || ($byte & 0xC0) !== 0x80) {
            return null;
        }
        $raw .= chr($byte);
        $span[] = $next[0];
        $pos += $next[1];
        $consumed += $next[1];
    }

    $decoded = mojibake_read_cp($raw, 0, strlen($raw));
    if ($decoded === null || $decoded[1] !== strlen($raw)) {
        return null;
    }

    $outCp = $decoded[0];
    if ($outCp !== 0xFEFF && ($outCp < 0xA0 || $outCp === 0xFFFE || $outCp === 0xFFFF)) {
        return null;
    }
    if (mojibake_score_cps($span) <= mojibake_score_cps([$outCp])) {
        return null;
    }

    return [
        'text' => $outCp === 0xFEFF ? '' : mojibake_utf8_encode_cp($outCp),
        'bytes' => $consumed,
    ];
}

/** @return array{0:string,1:int} */
function mojibake_fix_utf8_pass(string $text): array
{
    $length = strlen($text);
    $out = '';
    $spans = 0;
    $offset = 0;

    while ($offset < $length) {
        $try = mojibake_try_at($text, $offset, $length);
        if ($try !== null) {
            $out .= $try['text'];
            $offset += $try['bytes'];
            $spans++;
            continue;
        }

        $read = mojibake_read_cp($text, $offset, $length);
        if ($read === null) {
            return [$text, 0];
        }
        $out .= substr($text, $offset, $read[1]);
        $offset += $read[1];
    }

    if ($spans === 0) {
        return [$text, 0];
    }

    return [$out, $spans];
}

/** @return array{0:string,1:int} */
function mojibake_fix_utf8(string $text): array
{
    $current = $text;
    $total = 0;
    for ($pass = 0; $pass < MOJIBAKE_MAX_PASSES; $pass++) {
        if (!mojibake_maybe_dirty($current)) {
            break;
        }
        [$next, $spans] = mojibake_fix_utf8_pass($current);
        if ($spans === 0 || $next === $current) {
            break;
        }
        $current = $next;
        $total += $spans;
    }

    return [$current, $total];
}

function mojibake_cp1252_textual(string $raw): bool
{
    $length = strlen($raw);
    if ($length === 0) {
        return true;
    }

    $controls = 0;
    for ($i = 0; $i < $length; $i++) {
        $byte = ord($raw[$i]);
        if ($byte === 0) {
            return false;
        }
        if ($byte < 32 && $byte !== 9 && $byte !== 10 && $byte !== 13) {
            $controls++;
        }
    }

    return ($controls / $length) <= 0.02;
}

function mojibake_cp1252_to_utf8(string $raw): string
{
    $table = mojibake_cp1252_decode_table();
    $out = '';
    $length = strlen($raw);
    for ($i = 0; $i < $length; $i++) {
        $out .= mojibake_utf8_encode_cp($table[ord($raw[$i])]);
    }

    return $out;
}

function mojibake_encode(string $utf8, int $times = 1): string
{
    $current = $utf8;
    $table = mojibake_cp1252_decode_table();
    for ($round = 0; $round < $times; $round++) {
        $out = '';
        $length = strlen($current);
        for ($i = 0; $i < $length; $i++) {
            $out .= mojibake_utf8_encode_cp($table[ord($current[$i])]);
        }
        $current = $out;
    }

    return $current;
}

function mojibake_utf8_to_cp1252(string $utf8): ?string
{
    $length = strlen($utf8);
    $offset = 0;
    $out = '';
    while ($offset < $length) {
        $read = mojibake_read_cp($utf8, $offset, $length);
        if ($read === null) {
            return null;
        }
        $byte = mojibake_cp_to_cp1252($read[0]);
        if ($byte === null) {
            return null;
        }
        $out .= chr($byte);
        $offset += $read[1];
    }

    return $out;
}

/**
 * @return array{output:string,changed:bool,mode:string,spans:int}
 */
function mojibake_repair(string $input): array
{
    if ($input === '') {
        return ['output' => '', 'changed' => false, 'mode' => 'unchanged', 'spans' => 0];
    }
    if (str_contains($input, "\0")) {
        return ['output' => $input, 'changed' => false, 'mode' => 'binary', 'spans' => 0];
    }
    if (mojibake_is_utf8($input)) {
        [$output, $spans] = mojibake_fix_utf8($input);
        $changed = $output !== $input;
        return [
            'output' => $output,
            'changed' => $changed,
            'mode' => $changed ? 'mojibake' : 'unchanged',
            'spans' => $spans,
        ];
    }
    if (!mojibake_cp1252_textual($input)) {
        return ['output' => $input, 'changed' => false, 'mode' => 'binary', 'spans' => 0];
    }

    $output = mojibake_cp1252_to_utf8($input);
    $spans = 0;
    $length = strlen($input);
    for ($i = 0; $i < $length; $i++) {
        if (ord($input[$i]) >= 0x80) {
            $spans++;
        }
    }

    return [
        'output' => $output,
        'changed' => $output !== $input,
        'mode' => 'cp1252',
        'spans' => $spans,
    ];
}

function mojibake_debug(string $text): string
{
    if (!mojibake_is_utf8($text)) {
        $hex = [];
        $length = strlen($text);
        for ($i = 0; $i < $length && $i < 40; $i++) {
            $hex[] = sprintf('%02X', ord($text[$i]));
        }
        return 'BYTES ' . implode(' ', $hex);
    }

    $parts = [];
    $length = strlen($text);
    $offset = 0;
    while ($offset < $length && count($parts) < 48) {
        $read = mojibake_read_cp($text, $offset, $length);
        if ($read === null) {
            break;
        }
        $parts[] = sprintf('U+%04X', $read[0]);
        $offset += $read[1];
    }

    return implode(' ', $parts);
}

/** @return list<array{line:int,before:string,after:string}> */
function mojibake_samples(string $before, string $after, int $limit = 5): array
{
    if ($before === $after) {
        return [];
    }

    $left = explode("\n", str_replace("\r\n", "\n", $before));
    $right = explode("\n", str_replace("\r\n", "\n", $after));
    $samples = [];
    $rows = max(count($left), count($right));
    for ($i = 0; $i < $rows && count($samples) < $limit; $i++) {
        $lb = $left[$i] ?? '';
        $la = $right[$i] ?? '';
        if ($lb !== $la) {
            $samples[] = [
                'line' => $i + 1,
                'before' => mojibake_clip($lb),
                'after' => mojibake_clip($la),
            ];
        }
    }

    return $samples;
}

function mojibake_clip(string $text, int $max = 100): string
{
    $text = str_replace("\r", '', $text);
    if (strlen($text) <= $max) {
        return $text;
    }
    $cut = $max;
    while ($cut > 0 && (ord($text[$cut]) & 0xC0) === 0x80) {
        $cut--;
    }

    return substr($text, 0, $cut) . '...';
}

function mojibake_default_extensions(): array
{
    return ['csv', 'tsv', 'txt', 'sql', 'json', 'md', 'xml', 'html', 'htm'];
}

/** @return list<string> failure messages, empty when healthy */
function mojibake_self_test(): array
{
    $failures = [];
    $eq = static function (string $name, string $expected, string $actual) use (&$failures): void {
        if ($expected !== $actual) {
            $failures[] = $name . "\n  expected " . mojibake_debug($expected) . "\n  actual   " . mojibake_debug($actual);
        }
    };

    $table = [
        ["caf\u{00C3}\u{00A9}", "caf\u{00E9}"],
        ["\u{00C3}\u{00A9}t\u{00C3}\u{00A9}", "\u{00E9}t\u{00E9}"],
        ["fran\u{00C3}\u{00A7}ais", "fran\u{00E7}ais"],
        ["No\u{00C3}\u{00AB}l", "No\u{00EB}l"],
        ["na\u{00C3}\u{00AF}ve", "na\u{00EF}ve"],
        ["\u{00C3}\u{00AA}tre", "\u{00EA}tre"],
        ["c\u{00C5}\u{201C}ur", "c\u{0153}ur"],
        ["\u{00C5}\u{2019}uvre", "\u{0152}uvre"],
        ["\u{00C2}\u{00AB} oui \u{00C2}\u{00BB}", "\u{00AB} oui \u{00BB}"],
        ["10\u{00E2}\u{201A}\u{00AC}", "10\u{20AC}"],
        ["l\u{00E2}\u{20AC}\u{2122}ami", "l\u{2019}ami"],
        ["d\u{00C3}\u{00A9}j\u{00C3}\u{00A0} \u{00E2}\u{20AC}\u{201D} pr\u{00C3}\u{00AA}t\u{00E2}\u{20AC}\u{00A6}", "d\u{00E9}j\u{00E0} \u{2014} pr\u{00EA}t\u{2026}"],
        ["\u{00C3}\u{00A0}", "\u{00E0}"],
        ["\u{00C3}\u{2030}t\u{00C3}\u{00A9}", "\u{00C9}t\u{00E9}"],
        ["\u{00C3}\u{20AC}", "\u{00C0}"],
        ["\u{00C3}\u{02C6}", "\u{00C8}"],
        ["\u{00C5}\u{201C}uf", "\u{0153}uf"],
        ["fa\u{00C3}\u{00A7}ade", "fa\u{00E7}ade"],
        ["\u{00EF}\u{00BB}\u{00BF}caf\u{00C3}\u{00A9}", "caf\u{00E9}"],
        ["caf\u{00C3}\u{00A9} \u{1F44D}", "caf\u{00E9} \u{1F44D}"],
        ["caf\u{00C3}\u{00A9}\r\n", "caf\u{00E9}\r\n"],
    ];

    foreach ($table as [$broken, $fixed]) {
        $result = mojibake_repair($broken);
        $eq('literal ' . mojibake_debug($broken), $fixed, $result['output']);
        if (!$result['changed'] || $result['mode'] !== 'mojibake') {
            $failures[] = 'mode/changed for ' . mojibake_debug($broken) . ' got ' . $result['mode'];
        }
    }

    $typedNotReal = "caf\u{00C3}\u{00E9}";
    $eq('typed A-tilde + e-acute is not mojibake', $typedNotReal, mojibake_repair($typedNotReal)['output']);

    $clean = [
        "caf\u{00E9} d\u{00E9}j\u{00E0} pr\u{00EA}t",
        "Le c\u{0153}ur de l'\u{00E9}quipe a r\u{00E9}gl\u{00E9} l'\u{00E2}ge du probl\u{00E8}me : \u{00AB} 12\u{20AC} \u{2014} pr\u{00EA}t\u{2026} \u{00BB} \u{1F60A}",
        "\u{00C2}ge, d\u{00FB}, \u{00EA}tre, No\u{00EB}l, fran\u{00E7}ais, na\u{00EF}ve, fa\u{00E7}ade, ao\u{00FB}t.",
        "\u{00C5}ngstr\u{00F6}m n'est pas du mojibake.",
        "Gr\u{00F6}\u{00DF}e, b\u{00E4}cker, \u{00C4}pfel \u{00FC}ber dem Weg.",
        "a\u{00E7}\u{00E3}o n\u{00E3}o \u{00C3}O",
        "plain ASCII stays plain\nsecond line",
        '',
    ];
    foreach ($clean as $text) {
        $result = mojibake_repair($text);
        $eq('clean unchanged', $text, $result['output']);
        if ($result['changed'] || $result['mode'] !== 'unchanged') {
            $failures[] = 'clean text reported ' . $result['mode'];
        }
    }

    $round = [
        "Yaound\u{00E9}",
        "Lom\u{00E9}",
        "Montr\u{00E9}al",
        "caf\u{00E9} \u{00AB}c\u{0153}ur\u{00BB} \u{2014} 12\u{20AC}\u{2026}",
        "d\u{00E9}j\u{00E0} l\u{2019}\u{00E9}t\u{00E9} \u{00C0} bient\u{00F4}t",
        "naive ASCII plus newline\nonly",
    ];
    foreach ($round as $text) {
        $eq('roundtrip x1 ' . $text, $text, mojibake_repair(mojibake_encode($text, 1))['output']);
        $eq('roundtrip x2 ' . $text, $text, mojibake_repair(mojibake_encode($text, 2))['output']);
        $again = mojibake_repair(mojibake_repair(mojibake_encode($text, 2))['output']);
        $eq('idempotent ' . $text, $text, $again['output']);
        if ($again['changed']) {
            $failures[] = 'second pass still dirty for ' . $text;
        }
    }
    foreach (["\u{00E9}", "Yaound\u{00E9}", "caf\u{00E9}", "Lom\u{00E9}"] as $text) {
        $eq('roundtrip x3 ' . $text, $text, mojibake_repair(mojibake_encode($text, 3))['output']);
    }

    if (mojibake_cp_to_cp1252(0x20AC) !== 0x80
        || mojibake_cp_to_cp1252(0x2019) !== 0x92
        || mojibake_cp_to_cp1252(0x0153) !== 0x9C
        || mojibake_cp_to_cp1252(0x2030) !== 0x89
        || mojibake_cp1252_decode_table()[0x80] !== 0x20AC
        || mojibake_cp1252_decode_table()[0x9C] !== 0x0153) {
        $failures[] = 'cp1252 table mismatch';
    }

    $legacy = "caf\xE9 au lait \x93d\xE9j\xE0\x94 \x80";
    $legacyFixed = mojibake_repair($legacy);
    $eq('raw cp1252', "caf\u{00E9} au lait \u{201C}d\u{00E9}j\u{00E0}\u{201D} \u{20AC}", $legacyFixed['output']);
    if ($legacyFixed['mode'] !== 'cp1252') {
        $failures[] = 'legacy mode was ' . $legacyFixed['mode'];
    }

    $encoded = mojibake_utf8_to_cp1252("Brux\u{00E8}lles \u{2014} 8\u{20AC}");
    if ($encoded === null) {
        $failures[] = 'utf8 to cp1252 failed';
    } else {
        $eq('cp1252 roundtrip', "Brux\u{00E8}lles \u{2014} 8\u{20AC}", mojibake_repair($encoded)['output']);
    }

    $binary = mojibake_repair("a\0b");
    if ($binary['mode'] !== 'binary' || $binary['changed']) {
        $failures[] = 'NUL file should be binary';
    }
    $controls = mojibake_repair("\xFF\xFE\x01\x02\x03");
    if ($controls['mode'] !== 'binary') {
        $failures[] = 'control bytes should be binary, got ' . $controls['mode'];
    }

    $blob = str_repeat("Le c\u{0153}ur est d\u{00E9}j\u{00E0} \u{00E0} c\u{00F4}t\u{00E9}.\n", 4000);
    $started = microtime(true);
    $fast = mojibake_repair($blob);
    $elapsed = microtime(true) - $started;
    $eq('fast path identity', $blob, $fast['output']);
    if ($elapsed > 1.5) {
        $failures[] = 'clean  text too slow: ' . round($elapsed, 3) . 's';
    }

    return $failures;
}

function mojibake_extension_ok(string $path, array $extensions): bool
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return $ext !== '' && in_array($ext, $extensions, true);
}

function mojibake_skipped_dir(string $path): bool
{
    $normalized = str_replace('\\', '/', $path);
    return str_contains($normalized, '/.git/')
        || str_contains($normalized, '/vendor/')
        || str_contains($normalized, '/node_modules/');
}

/**
 * @return array{path:string,mode:string,changed:bool,spans:int,applied:bool,error:?string,samples:list<array{line:int,before:string,after:string}>}
 */
function mojibake_repair_file(string $path, bool $apply): array
{
    $row = [
        'path' => $path,
        'mode' => 'error',
        'changed' => false,
        'spans' => 0,
        'applied' => false,
        'error' => null,
        'samples' => [],
    ];

    if (!is_file($path)) {
        $row['error'] = 'not a file';
        return $row;
    }
    if (is_link($path)) {
        $row['mode'] = 'skipped';
        $row['error'] = 'symlink skipped';
        return $row;
    }

    $size = filesize($path);
    if ($size === false) {
        $row['error'] = 'cannot stat file';
        return $row;
    }
    if ($size > MOJIBAKE_MAX_BYTES) {
        $row['mode'] = 'skipped';
        $row['error'] = 'file is larger than 32MB';
        return $row;
    }

    $raw = file_get_contents($path);
    if ($raw === false) {
        $row['error'] = 'cannot read file';
        return $row;
    }

    $repaired = mojibake_repair($raw);
    $row['mode'] = $repaired['mode'];
    $row['changed'] = $repaired['changed'];
    $row['spans'] = $repaired['spans'];
    if ($repaired['changed']) {
        $row['samples'] = mojibake_samples($raw, $repaired['output']);
    }
    if (!$apply || !$repaired['changed']) {
        return $row;
    }

    $backup = $path . '.mojibake.bak';
    if (!is_file($backup) && !copy($path, $backup)) {
        $row['error'] = 'cannot create backup';
        return $row;
    }

    $tmp = $path . '.mojibake.tmp';
    if (file_put_contents($tmp, $repaired['output']) === false) {
        $row['error'] = 'cannot write temp file';
        return $row;
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        $row['error'] = 'cannot replace file';
        return $row;
    }

    $row['applied'] = true;
    return $row;
}

/** @return list<string> */
function mojibake_collect_files(string $dir, array $extensions): array
{
    $root = realpath($dir);
    if ($root === false || !is_dir($root)) {
        throw new InvalidArgumentException('Directory not found: ' . $dir);
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->isLink()) {
            continue;
        }
        $path = $file->getPathname();
        if (mojibake_skipped_dir($path . '/')) {
            continue;
        }
        if (str_ends_with($path, '.mojibake.bak') || str_ends_with($path, '.mojibake.tmp')) {
            continue;
        }
        $real = realpath($path);
        if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            continue;
        }
        if (!mojibake_extension_ok($real, $extensions)) {
            continue;
        }
        $files[] = $real;
    }
    sort($files);

    return $files;
}

function mojibake_parse_args(array $argv): array
{
    $args = [
        'apply' => false,
        'json' => false,
        'quiet' => false,
        'self_test' => false,
        'help' => false,
        'version' => false,
        'stdin' => false,
        'stdout' => false,
        'file' => null,
        'dir' => null,
        'ext' => null,
        'text' => null,
    ];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        switch ($arg) {
            case '-h':
            case '--help':
                $args['help'] = true;
                break;
            case '--apply':
                $args['apply'] = true;
                break;
            case '--json':
                $args['json'] = true;
                break;
            case '-q':
            case '--quiet':
                $args['quiet'] = true;
                break;
            case '--self-test':
                $args['self_test'] = true;
                break;
            case '--version':
                $args['version'] = true;
                break;
            case '--stdin':
                $args['stdin'] = true;
                break;
            case '--stdout':
                $args['stdout'] = true;
                break;
            case '--file':
            case '--dir':
            case '--ext':
                if ($i + 1 >= $count) {
                    throw new InvalidArgumentException('Missing value for ' . $arg);
                }
                $args[substr($arg, 2)] = $argv[++$i];
                break;
            default:
                if (str_starts_with($arg, '--file=')) {
                    $args['file'] = substr($arg, 7);
                } elseif (str_starts_with($arg, '--dir=')) {
                    $args['dir'] = substr($arg, 6);
                } elseif (str_starts_with($arg, '--ext=')) {
                    $args['ext'] = substr($arg, 6);
                } elseif (str_starts_with($arg, '-')) {
                    throw new InvalidArgumentException('Unknown option ' . $arg);
                } elseif ($args['text'] === null) {
                    $args['text'] = $arg;
                } else {
                    throw new InvalidArgumentException('Unexpected argument ' . $arg);
                }
        }
    }

    return $args;
}

function mojibake_help(): string
{
    return <<<TXT
mojibake {MOJIBAKE_VERSION} — fix UTF-8 mojibake and Windows-1252 text

Turns the classic "cafÃ© / Ã©tÃ© / â‚¬" corruption back into café, été, €.
Also decodes raw Windows-1252 files (Excel "ANSI" CSV, old SQL dumps).
Nothing is uploaded. Dry-run is the default for files.

Usage:
  php mojibake.php "TEXT"
  php mojibake.php --file export.csv
  php mojibake.php --file export.csv --apply
  php mojibake.php --dir ./exports --ext csv,sql,txt --apply
  php mojibake.php --self-test

Options:
  --file PATH     Inspect one file
  --dir PATH      Inspect a directory recursively
  --ext LIST      Extensions for --dir (default: csv,tsv,txt,sql,json,md,xml,html,htm)
  --apply         Write fixes. Keeps a .mojibake.bak copy of the original
  --stdout        Print the repaired file instead of a report
  --stdin         Read text from stdin
  --json          Machine-readable report
  --quiet         Hide before/after samples
  --self-test     Run the built-in checks
  --version       Print the version
  -h, --help      Show this help

Exit codes:
  0  text repaired, nothing to do, or --apply finished
  1  dry-run found something to fix (useful in CI)
  2  usage or IO error

Do not retype samples. The second character of a real "Ã©" is U+00A9,
not the letter é. Copy them from examples/ instead.
TXT;
}

function mojibake_extensions_from_arg(?string $ext): array
{
    if ($ext === null || $ext === '') {
        return mojibake_default_extensions();
    }
    $parts = array_map(static fn (string $item): string => strtolower(ltrim(trim($item), '.')), explode(',', $ext));
    $parts = array_values(array_filter($parts, static fn (string $item): bool => $item !== ''));
    if ($parts === []) {
        throw new InvalidArgumentException('No extensions given');
    }

    return $parts;
}

function mojibake_print_report(array $rows, bool $json, bool $quiet, bool $apply): int
{
    $changed = 0;
    $errors = 0;
    foreach ($rows as $row) {
        if ($row['changed']) {
            $changed++;
        }
        if ($row['mode'] === 'error' || ($row['error'] !== null && $row['changed'] && !$row['applied'])) {
            $errors++;
        }
    }

    if ($json) {
        echo json_encode([
            'ok' => $errors === 0,
            'apply' => $apply,
            'changed' => $changed,
            'files' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    } else {
        foreach ($rows as $row) {
            if ($row['mode'] === 'error' || $row['mode'] === 'skipped') {
                echo $row['path'] . "\n  " . ($row['error'] ?? $row['mode']) . "\n";
                continue;
            }
            if (!$row['changed'] && $quiet) {
                continue;
            }
            $verb = $row['applied'] ? 'fixed' : ($row['changed'] ? 'would fix' : 'clean');
            echo $row['path'] . "\n  " . $verb;
            if ($row['changed']) {
                echo ' ' . $row['spans'] . ' span(s) [' . $row['mode'] . ']';
            } else {
                echo ' [' . $row['mode'] . ']';
            }
            if ($row['error'] !== null) {
                echo ' (' . $row['error'] . ')';
            }
            echo "\n";
            if (!$quiet) {
                foreach ($row['samples'] as $sample) {
                    echo '  - L' . $sample['line'] . ' ' . $sample['before'] . "\n";
                    echo '  + L' . $sample['line'] . ' ' . $sample['after'] . "\n";
                }
            }
        }
    }

    if ($errors > 0) {
        return 2;
    }
    if ($changed > 0 && !$apply) {
        return 1;
    }

    return 0;
}

function mojibake_main(array $argv): int
{
    try {
        $args = mojibake_parse_args($argv);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 2;
    }

    if ($args['help']) {
        echo str_replace('{MOJIBAKE_VERSION}', MOJIBAKE_VERSION, mojibake_help());
        return 0;
    }
    if ($args['version']) {
        echo MOJIBAKE_VERSION . "\n";
        return 0;
    }
    if ($args['self_test']) {
        $failures = mojibake_self_test();
        if ($failures === []) {
            echo "ok\n";
            return 0;
        }
        fwrite(STDERR, implode("\n\n", $failures) . "\n");
        return 1;
    }

    $piped = $args['stdin'] || ($args['text'] === null && $args['file'] === null && $args['dir'] === null && defined('STDIN') && !stream_isatty(STDIN));
    if ($args['text'] !== null && ($args['file'] !== null || $args['dir'] !== null || $piped)) {
        fwrite(STDERR, "Pass text, --file, --dir, or stdin, not several at once.\n");
        return 2;
    }

    if ($args['text'] !== null || $piped) {
        $input = $args['text'] ?? stream_get_contents(STDIN);
        if ($input === false) {
            fwrite(STDERR, "Cannot read stdin\n");
            return 2;
        }
        $repaired = mojibake_repair($input);
        if ($args['json']) {
            echo json_encode([
                'changed' => $repaired['changed'],
                'mode' => $repaired['mode'],
                'spans' => $repaired['spans'],
                'output' => $repaired['output'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } else {
            echo $repaired['output'];
            if ($repaired['output'] === '' || !str_ends_with($repaired['output'], "\n")) {
                echo "\n";
            }
        }
        return 0;
    }

    if ($args['file'] === null && $args['dir'] === null) {
        echo str_replace('{MOJIBAKE_VERSION}', MOJIBAKE_VERSION, mojibake_help());
        return 2;
    }
    if ($args['file'] !== null && $args['dir'] !== null) {
        fwrite(STDERR, "Use either --file or --dir.\n");
        return 2;
    }
    if ($args['apply'] && $args['stdout']) {
        fwrite(STDERR, "Use either --apply or --stdout.\n");
        return 2;
    }

    if ($args['dir'] !== null && $args['apply']) {
        $root = realpath($args['dir']);
        if ($root === false || $root === '/' || $root === '') {
            fwrite(STDERR, "Refusing to --apply on the filesystem root.\n");
            return 2;
        }
    }

    try {
        $paths = $args['file'] !== null
            ? [$args['file']]
            : mojibake_collect_files($args['dir'], mojibake_extensions_from_arg($args['ext']));
    } catch (InvalidArgumentException | UnexpectedValueException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 2;
    }

    if ($args['stdout']) {
        if (count($paths) !== 1) {
            fwrite(STDERR, "--stdout needs a single --file.\n");
            return 2;
        }
        $raw = file_get_contents($paths[0]);
        if ($raw === false) {
            fwrite(STDERR, "Cannot read file\n");
            return 2;
        }
        echo mojibake_repair($raw)['output'];
        return 0;
    }

    $rows = [];
    foreach ($paths as $path) {
        $rows[] = mojibake_repair_file($path, $args['apply']);
    }

    return mojibake_print_report($rows, $args['json'], $args['quiet'], $args['apply']);
}
