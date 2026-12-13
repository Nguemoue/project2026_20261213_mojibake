<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the CLI.\n");
    exit(1);
}

putenv('XDEBUG_MODE=off');

require_once dirname(__DIR__) . '/src/mojibake.php';

$failures = mojibake_self_test();

$eq = static function (string $name, string $expected, string $actual) use (&$failures): void {
    if ($expected !== $actual) {
        $failures[] = $name . "\n  expected " . mojibake_debug($expected) . "\n  actual   " . mojibake_debug($actual);
    }
};

$run = static function (array $args, ?string $stdin = null): array {
    $cmd = array_merge([PHP_BINARY, dirname(__DIR__) . '/mojibake.php'], $args);
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        throw new RuntimeException('Cannot start PHP');
    }
    fwrite($pipes[0], $stdin ?? '');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
};

[$code, $out, $err] = $run(['--self-test']);
if ($code !== 0 || $out !== "ok\n") {
    $failures[] = "CLI self-test failed ($code): $out $err";
}

[$code, $out] = $run(["caf\u{00C3}\u{00A9}"]);
$eq('CLI text', "caf\u{00E9}\n", $out);
if ($code !== 0) {
    $failures[] = "CLI text exit $code";
}

[$code, $out] = $run(['--stdin'], "\u{00C3}\u{00A9}t\u{00C3}\u{00A9}");
$eq('CLI stdin', "\u{00E9}t\u{00E9}\n", $out);

[$code, $out] = $run(['--json', '--stdin'], "Yaound\u{00C3}\u{00A9}");
$payload = json_decode($out, true);
if (!is_array($payload) || ($payload['output'] ?? '') !== "Yaound\u{00E9}" || ($payload['mode'] ?? '') !== 'mojibake') {
    $failures[] = 'CLI json stdin failed: ' . $out;
}

[$code] = $run(['--version']);
if ($code !== 0) {
    $failures[] = 'version exit';
}

[$code] = $run(['--nope']);
if ($code !== 2) {
    $failures[] = 'unknown option should exit 2';
}

$root = sys_get_temp_dir() . '/mojibake-test-' . bin2hex(random_bytes(4));
mkdir($root . '/nested', 0777, true);

$broken = "name,city,note\nAmina,Yaound\u{00C3}\u{00A9},caf\u{00C3}\u{00A9} d\u{00C3}\u{00A9}j\u{00C3}\u{00A0} 10\u{00E2}\u{201A}\u{00AC}\n";
$fixed = "name,city,note\nAmina,Yaound\u{00E9},caf\u{00E9} d\u{00E9}j\u{00E0} 10\u{20AC}\n";
file_put_contents($root . '/nested/export.csv', $broken);
file_put_contents($root . '/nested/clean.txt', "d\u{00E9}j\u{00E0}\n");
file_put_contents($root . '/skip.php', "<?php echo \"caf\u{00C3}\u{00A9}\";\n");
file_put_contents($root . '/legacy.sql', "INSERT INTO t VALUES ('caf\xE9');\n");

[$code, $out] = $run(['--file', $root . '/nested/export.csv']);
if ($code !== 1 || !str_contains($out, 'would fix') || !str_contains($out, 'Yaoundé') && !str_contains($out, "Yaound\u{00E9}")) {
    $failures[] = "dry-run report failed ($code): $out";
}
if (file_get_contents($root . '/nested/export.csv') !== $broken) {
    $failures[] = 'dry-run modified the file';
}

[$code, $out] = $run(['--file', $root . '/nested/export.csv', '--stdout']);
$eq('stdout file', $fixed, $out);
if (file_get_contents($root . '/nested/export.csv') !== $broken) {
    $failures[] = 'stdout modified the file';
}

[$code, $out] = $run(['--file', $root . '/nested/export.csv', '--apply']);
if ($code !== 0 || !str_contains($out, 'fixed')) {
    $failures[] = "apply failed ($code): $out";
}
$eq('applied content', $fixed, (string) file_get_contents($root . '/nested/export.csv'));
$eq('backup content', $broken, (string) file_get_contents($root . '/nested/export.csv.mojibake.bak'));

[$code] = $run(['--file', $root . '/nested/export.csv', '--apply']);
if ($code !== 0) {
    $failures[] = 'second apply should stay clean';
}
if ((string) file_get_contents($root . '/nested/export.csv.mojibake.bak') !== $broken) {
    $failures[] = 'backup was overwritten';
}

[$code, $out] = $run(['--dir', $root, '--ext', 'sql']);
if ($code !== 1) {
    $failures[] = "dir dry-run exit $code: $out";
}
[$code] = $run(['--dir', $root, '--ext', 'sql', '--apply']);
$legacy = (string) file_get_contents($root . '/legacy.sql');
$eq('legacy sql', "INSERT INTO t VALUES ('caf\u{00E9}');\n", $legacy);
if (str_contains((string) file_get_contents($root . '/skip.php'), 'café') || str_contains((string) file_get_contents($root . '/skip.php'), "caf\u{00E9}")) {
    $failures[] = 'php file outside --ext was modified';
}
if ((string) file_get_contents($root . '/nested/clean.txt') !== "d\u{00E9}j\u{00E0}\n") {
    $failures[] = 'clean text file changed';
}

[$code, $out, $err] = $run(['--file', $root . '/missing.csv']);
if ($code !== 2) {
    $failures[] = "missing file exit $code";
}

[$code] = $run(['--apply', '--dir', '/']);
if ($code !== 2) {
    $failures[] = 'apply on / should be refused';
}

$example = dirname(__DIR__) . '/examples/broken.csv';
if (is_file($example)) {
    [$code, $out] = $run(['--stdout', '--file', $example]);
    $expected = (string) file_get_contents(dirname(__DIR__) . '/examples/expected.csv');
    $eq('example csv', $expected, $out);
    if ($code !== 0) {
        $failures[] = "example stdout exit $code";
    }
    [$code, $out] = $run(['--stdout', '--file', dirname(__DIR__) . '/examples/broken.sql']);
    $expectedSql = (string) file_get_contents(dirname(__DIR__) . '/examples/expected.sql');
    $eq('example sql', $expectedSql, $out);
    if ($code !== 0) {
        $failures[] = "example sql exit $code";
    }
}

if ($failures === []) {
    echo "ok\n";
    exit(0);
}

fwrite(STDERR, count($failures) . " failure(s)\n\n" . implode("\n\n", $failures) . "\n");
exit(1);
