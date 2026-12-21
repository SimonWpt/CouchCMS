<?php

declare(strict_types=1);

/*
 * Started by "bin/couch template:lint", never directly and never by the web server.
 *
 * Starts the site the way a page request does - so that the tags of the enabled addons and of
 * kfunctions.php are known - and reads the given Twig files without running them. The legacy code needs
 * to be loaded at the top level of a script, which is why this is a file of its own.
 *
 * Arguments: the names of files or folders (ending in "/"), relative to the snippets folder; none means
 * all of them.
 * "--probe" alone checks nothing and only reports the snippets folder and the names of the block tags.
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

$k_lint_done = false;
ob_start();
register_shutdown_function(static function () use (&$k_lint_done): void {
    if ($k_lint_done) {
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

$k_lint_root = rtrim(KTwig::snippets_dir(), '/');
$k_lint_given = array_slice($argv, 1);
$k_lint_probe = $k_lint_given === ['--probe']; // only asked where the snippets folder is
if ($k_lint_probe) {
    $k_lint_given = [];
} elseif ($k_lint_given === []) {
    $k_lint_given = ['/']; // everything
}

// a name that ends in "/" is a folder: every .twig file below it
$k_lint_blocks = [];
if ($k_lint_probe) {
    $k_lint_dialect = new \CouchCMS\Template\Twig\Convert\Dialect(static fn(string $name): bool => (bool) KTwig::is_tag($name));
    foreach (KTwig::tag_names() as $k_lint_name) {
        if ($k_lint_dialect->isTag($k_lint_name)) {
            // every tag has the name with the prefix, and its own unless that is a word of Twig
            array_push($k_lint_blocks, \CouchCMS\Template\Twig\CouchExtension::PREFIX . $k_lint_name, $k_lint_dialect->block($k_lint_name));
        }
    }
}
$k_lint_names = [];
foreach ($k_lint_given as $k_lint_name) {
    if (!str_ends_with($k_lint_name, '/')) {
        $k_lint_names[] = $k_lint_name;

        continue;
    }
    $k_lint_dir = rtrim($k_lint_root . '/' . trim($k_lint_name, '/'), '/');
    if (!is_dir($k_lint_dir)) {
        continue;
    }
    $k_lint_files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($k_lint_dir, FilesystemIterator::SKIP_DOTS));
    foreach ($k_lint_files as $k_lint_file) {
        if ($k_lint_file instanceof SplFileInfo && $k_lint_file->isFile() && str_ends_with($k_lint_file->getFilename(), '.twig')) {
            $k_lint_names[] = ltrim(str_replace('\\', '/', substr($k_lint_file->getPathname(), strlen($k_lint_root))), '/');
        }
    }
}
$k_lint_names = array_values(array_unique($k_lint_names));
sort($k_lint_names);

$k_lint_env = KTwig::env();
$k_lint_findings = [];
foreach ($k_lint_names as $k_lint_name) {
    try {
        $k_lint_env->parse($k_lint_env->tokenize($k_lint_env->getLoader()->getSourceContext($k_lint_name)));
    } catch (\Twig\Error\Error $e) {
        $k_lint_findings[] = [
            'file' => $e->getSourceContext()?->getName() ?? $k_lint_name,
            'line' => max(0, $e->getTemplateLine()),
            'message' => $e->getRawMessage(),
            'hint' => \CouchCMS\Template\Twig\Hints::for($e),
        ];
    }
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
$k_lint_done = true;
echo json_encode(['started' => true, 'root' => $k_lint_root, 'files' => count($k_lint_names), 'findings' => $k_lint_findings, 'blocks' => array_values(array_unique($k_lint_blocks))], JSON_INVALID_UTF8_SUBSTITUTE);
