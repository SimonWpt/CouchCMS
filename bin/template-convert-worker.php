<?php

declare(strict_types=1);

/*
 * Started by "bin/couch template:convert", never directly and never by the web server.
 *
 * Starts the site the way a page request does - so that the tags of the enabled addons and of
 * kfunctions.php are known - and converts legacy templates to Twig. The legacy code needs to be loaded
 * at the top level of a script, which is why this is a file of its own.
 *
 * Argument: one JSON document {"paths": [...], "cwd": "...", "write": false, "exact": false, "raw": true, "force": false}.
 * Prints one JSON document.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('K_COUCH_DIR', str_replace('\\', '/', dirname(__DIR__)) . '/couch/');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_GET['nc'] = '1'; // (the page cache must not answer in place of the site)
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__) . '/index.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

$k_convert_done = false;
ob_start();
register_shutdown_function(static function () use (&$k_convert_done): void {
    if ($k_convert_done) {
        return;
    }
    // the site ended the request itself (not installed, offline, a broken kfunctions.php …)
    $said = '';
    while (ob_get_level() > 0) {
        $said = (string) ob_get_clean() . $said;
    }
    echo json_encode(['started' => false, 'output' => trim(strip_tags($said))], JSON_INVALID_UTF8_SUBSTITUTE);
});

require K_COUCH_DIR . 'header.php';

$k_convert_options = json_decode((string) ($argv[1] ?? ''), true);
$k_convert_options = is_array($k_convert_options) ? $k_convert_options : [];
$k_convert_site = str_replace('\\', '/', dirname(__DIR__)) . '/';
$k_convert_snippets = KTwig::snippets_dir();
$k_convert_cwd = is_string($k_convert_options['cwd'] ?? null) ? rtrim($k_convert_options['cwd'], '/') . '/' : $k_convert_site;

// a path as given, or a name relative to the site or to the snippets folder
$k_convert_paths = [];
foreach (is_array($k_convert_options['paths'] ?? null) ? $k_convert_options['paths'] : [] as $k_convert_path) {
    if (!is_string($k_convert_path) || $k_convert_path === '') {
        continue;
    }
    $k_convert_found = $k_convert_path;
    $k_convert_absolute = $k_convert_path[0] === '/' || preg_match('~^[A-Za-z]:[\\\\/]~', $k_convert_path) === 1;
    foreach ($k_convert_absolute ? [''] : [$k_convert_cwd, $k_convert_site, $k_convert_snippets] as $k_convert_base) {
        if (file_exists($k_convert_base . $k_convert_path)) {
            $k_convert_found = $k_convert_base . $k_convert_path;

            break;
        }
    }
    $k_convert_paths[] = $k_convert_found;
}

$k_convert_env = KTwig::env();
$k_convert_loader = $k_convert_env->getLoader();
$k_convert_converter = new \CouchCMS\Template\Twig\Convert\Converter(
    $k_convert_site,
    $k_convert_snippets,
    K_COUCH_DIR,
    $k_convert_site . 'storage/template-backup',
    new \CouchCMS\Template\Twig\Convert\Dialect(
        static fn(string $name): bool => (bool) KTwig::is_tag($name),
        array_values(array_filter(array_keys($FUNCS->twig_functions), is_string(...))),
    ),
    static function (string $code, string $name) use ($k_convert_env, $k_convert_loader): ?string {
        try {
            // (some mistakes, such as a parameter given twice, show only when the code is generated)
            $k_convert_env->setLoader(new \Twig\Loader\ChainLoader([new \Twig\Loader\ArrayLoader([$name => $code]), $k_convert_loader]));
            $k_convert_env->compileSource(new \Twig\Source($code, $name));

            return null;
        } catch (\Twig\Error\Error $e) {
            return 'line ' . max(0, $e->getTemplateLine()) . ': ' . $e->getRawMessage();
        } finally {
            $k_convert_env->setLoader($k_convert_loader);
        }
    },
);
try {
    $k_convert_report = $k_convert_converter->run(
        $k_convert_paths,
        ($k_convert_options['write'] ?? false) === true,
        ($k_convert_options['exact'] ?? false) === true,
        ($k_convert_options['raw'] ?? true) !== false,
        ($k_convert_options['force'] ?? false) === true,
    );
} catch (\Throwable $e) {
    $k_convert_report = ['error' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'];
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
$k_convert_done = true;
echo json_encode(['started' => true] + $k_convert_report, JSON_INVALID_UTF8_SUBSTITUTE);
