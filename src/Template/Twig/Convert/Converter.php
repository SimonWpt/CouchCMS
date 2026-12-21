<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

use Closure;
use CouchCMS\Template\Twig\FormatConfig;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Converts legacy templates of a site to Twig files.
 *
 * A snippet gets a Twig file next to it and stays as it is. A page file hands its template to a Twig
 * file in the snippets folder and becomes the one line that renders it; the original is copied to the
 * backup folder first. Nothing is written unless asked for.
 *
 * The converter looks at the whole site before it writes a file: which snippets have a Twig version
 * (an `embed` then names that), which fields hold HTML, and which variables can get a name that Twig
 * can write.
 *
 * @phpstan-type FileReport array{source: string, kind: string, target: string, status: string, message: string, twig: ?string, exact: bool, notes: list<array{kind: string, line: int, message: string}>}
 * @phpstan-type Report array{files: list<FileReport>, unreferenced: list<string>, runtime: list<string>}
 */
final class Converter
{
    public const string CONVERTED = 'converted';
    public const string WRITTEN = 'written';
    public const string EXISTS = 'exists';

    /** Nothing to do: the page file renders a Twig file already. */
    public const string SKIPPED = 'skipped';
    public const string FAILED = 'failed';

    private const string NOT_WRITTEN = 'The file could not be written.';

    private const int MAX_BYTES = 2_000_000;

    private const array SKIPPED_FOLDERS = ['vendor', 'node_modules', 'storage'];

    /** Folders of the site that hold the code and the data of Couch itself; the web server serves none of them. */
    private const array OWN_FOLDERS = ['src', 'bin', 'tests', 'content', 'deploy'];

    private readonly string $siteDir;
    private readonly string $snippets;
    private readonly string $couchDir;

    /**
     * @param string $siteDir   The folder with the page files
     * @param string $snippets  The snippets folder
     * @param string $couchDir  The folder of Couch itself: no page file is in there
     * @param string $backupDir Where the original of a page file goes
     * @param ?Closure(string, string): ?string $check What Twig says about a result (code, name): null if nothing
     */
    public function __construct(
        string $siteDir,
        string $snippets,
        string $couchDir,
        private readonly string $backupDir,
        private readonly Dialect $dialect,
        private readonly ?Closure $check = null,
    ) {
        $this->siteDir = self::folder($siteDir);
        $this->snippets = self::folder($snippets);
        $this->couchDir = self::folder($couchDir);
    }

    /**
     * @param list<string> $paths Files and folders
     * @param bool $force Overwrite a Twig file that exists
     * @return Report
     */
    public function run(array $paths, bool $write = false, bool $exact = false, bool $raw = true, bool $force = false): array
    {
        // ---- what there is
        $legacy = [];
        $twigs = [];
        foreach (self::files($this->snippets, []) as $relative => $path) {
            $relative = (string) $relative;
            if (str_ends_with($relative, '.twig')) {
                $twigs[$relative] = $path;
            } elseif (($text = self::text($path)) !== null) {
                $legacy[$relative] = $text;
            }
        }
        $pages = [];
        $without = [$this->couchDir, $this->snippets];
        foreach (self::OWN_FOLDERS as $folder) {
            $without[] = $this->siteDir . $folder . '/';
        }
        foreach (self::files($this->siteDir, $without) as $relative => $path) {
            if (str_ends_with(strtolower($relative), '.php') && ($text = self::text($path)) !== null && PageFile::isOne($text)) {
                $pages[$relative] = $text;
            }
        }

        // ---- what is asked for
        /** @var list<FileReport> $files */
        $files = [];
        $wanted = ['snippet' => [], 'page' => []];
        foreach ($paths as $given) {
            $real = realpath($given);
            if ($real === false) {
                $files[] = self::report($given, '', '', self::FAILED, 'No such file or folder.');

                continue;
            }
            $real = str_replace('\\', '/', $real);
            $found = 0;
            foreach (['snippet' => [$this->snippets, $legacy], 'page' => [$this->siteDir, $pages]] as $kind => [$root, $known]) {
                foreach (array_keys($known) as $relative) {
                    $relative = (string) $relative;
                    if ($root . $relative === $real || (is_dir($real) && str_starts_with($root . $relative, rtrim($real, '/') . '/'))) {
                        $wanted[$kind][$relative] = true;
                        ++$found;
                    }
                }
            }
            if ($found === 0 && !is_dir($real)) {
                $files[] = self::report($this->shown($real), '', '', self::FAILED, match (true) {
                    str_ends_with($real, '.twig') => 'This is a Twig file already.',
                    str_starts_with($real, $this->snippets) => 'Not a text file, or too large.',
                    default => 'Not a page file of Couch, and not a file of the snippets folder.',
                });
            }
        }
        ksort($wanted['snippet']);
        ksort($wanted['page']);

        // ---- read everything: the converter needs to know the whole site
        $trees = [];
        $errors = [];
        $bodies = [];
        $all = new Usage();
        foreach ($legacy as $relative => $text) {
            try {
                $trees['snippet:' . $relative] = LegacyReader::read($text);
                $all->add($trees['snippet:' . $relative]);
            } catch (LegacySyntaxError $e) {
                $errors['snippet:' . $relative] = sprintf('The legacy parser refuses the file: %s (line %d).', $e->getMessage(), $e->templateLine);
            }
        }
        $heads = [];
        $skipped = [];
        foreach ($pages as $relative => $text) {
            if (PageFile::isStub($text)) {
                $skipped['page:' . $relative] = true;

                continue;
            }
            $page = PageFile::read($text);
            if ($page === null) {
                $errors['page:' . $relative] = 'The file holds PHP code inside or behind its template; only code in front of it, in the block that loads Couch, can stay in the page file. It was left alone.';

                continue;
            }
            $heads[$relative] = $page;
            $bodies[$relative] = $page->body;
            try {
                $trees['page:' . $relative] = LegacyReader::read($page->body);
                $all->add($trees['page:' . $relative]);
            } catch (LegacySyntaxError $e) {
                $errors['page:' . $relative] = sprintf('The legacy parser refuses the file: %s (line %d).', $e->getMessage(), $e->templateLine);
            }
        }

        // several legacy files can have the same name for their Twig version (part.html and part.inc)
        $sharing = [];
        foreach (array_keys($legacy) as $relative) {
            $sharing[self::twigName((string) $relative)][] = (string) $relative;
        }
        $shared = [];
        foreach ($sharing as $names) {
            if (count($names) > 1) {
                $shared += array_fill_keys($names, true);
            }
        }
        $code = $this->siteCode($without, $pages);
        $broken = $errors;
        if ($write) {
            foreach (['snippet', 'page'] as $kind) {
                foreach (array_keys($wanted[$kind]) as $relative) {
                    $relative = (string) $relative;
                    $path = $this->snippets . ($kind === 'page' ? 'pages/' : '') . self::twigName($relative);
                    $needed = $kind === 'page' ? [$path, $this->siteDir . $relative, $this->backupDir . '/.'] : [$path];
                    if (!isset($skipped[$kind . ':' . $relative]) && ($force || !is_file($path)) && !array_all($needed, self::writable(...))) {
                        $broken[$kind . ':' . $relative] ??= self::NOT_WRITTEN;
                    }
                }
            }
        }
        $given = $files;

        // (a file that turns out not to be convertible changes what the others may name)
        while (true) {
            // ---- where everything goes
            $files = $given;
            $errors = $broken;
            $twins = [];
            foreach (array_keys($legacy) as $relative) {
                $relative = (string) $relative;
                if (isset($twigs[self::twigName($relative)]) && !isset($shared[$relative])) {
                    $twins[$relative] = self::twigName($relative); // converted earlier
                }
            }
            $targets = [];
            $claimed = [];
            foreach (['snippet', 'page'] as $kind) {
                foreach (array_keys($wanted[$kind]) as $relative) {
                    $relative = (string) $relative;
                    $key = $kind . ':' . $relative;
                    $target = $kind === 'page' ? 'pages/' . self::twigName($relative) : self::twigName($relative);
                    if (isset($skipped[$key])) {
                        $files[] = self::report($this->shown($this->siteDir . $relative), $kind, '', self::SKIPPED, 'This page file renders a Twig file already.');

                        continue;
                    }
                    if (!isset($errors[$key]) && isset($claimed[$target])) {
                        $errors[$key] = sprintf('"%s" would become %s as well. Convert one of them by hand.', $claimed[$target], $target);
                    }
                    $targets[$key] = $target;
                    if (!isset($errors[$key])) {
                        $claimed[$target] = $relative;
                        if ($kind === 'snippet' && ($force || !isset($twigs[$target]) || !isset($shared[$relative]))) {
                            $twins[$relative] = $target;
                        }
                    }
                }
            }

            // ---- names
            $texts = [];
            foreach ($legacy as $relative => $text) {
                $texts['snippet:' . $relative] = $text;
            }
            foreach ($pages as $relative => $text) {
                $texts['page:' . $relative] = $text;
            }
            foreach ($twigs as $relative => $path) {
                $texts['twig:' . $relative] = self::text($path) ?? '';
            }
            $texts += $code;

            $usage = [];
            $earlier = [];
            foreach ($twins as $relative => $twig) {
                if (isset($twigs[$twig], $legacy[$relative])) {
                    $earlier[] = [$legacy[$relative], $texts['twig:' . $twig]];
                }
            }
            foreach ($targets as $key => $target) {
                if (!isset($trees[$key]) || isset($errors[$key]) || (isset($twigs[$target]) && !$force)) {
                    continue; // (a Twig file that exists stays as it is, and so do the names in it)
                }
                $usage[$key] = new Usage();
                $usage[$key]->add($trees[$key]);
                unset($texts['twig:' . $target]); // it is written anew
            }
            // a field that holds HTML is put out as it is - unless a Twig file uses the name for a variable of its own
            $markup = [];
            foreach ($all->markup() as $name) {
                $own = '~\{%-?\s*set\s+' . preg_quote($name, '~') . '\b|(?<![A-Za-z0-9_.\'"-])' . preg_quote($name, '~') . '\s*=(?!=)~';
                foreach ($twigs as $relative => $path) {
                    if (preg_match($own, $texts['twig:' . $relative] ?? '') === 1) {
                        continue 2;
                    }
                }
                $markup[] = $name;
            }
            $site = new Site(
                $twins,
                self::renames($usage, $texts, $earlier),
                $markup,
                $all->spaced(),
                array_map(strval(...), array_keys($all->arrays)),
                array_map(strval(...), array_keys($shared)),
            );

            // ---- convert
            $results = [];
            $codes = [];
            foreach ($targets as $key => $target) {
                [$kind, $relative] = explode(':', $key, 2);
                $source = $this->shown(($kind === 'page' ? $this->siteDir : $this->snippets) . $relative);
                $shownTarget = $this->shown($this->snippets . $target);
                if (isset($errors[$key]) || !isset($trees[$key])) {
                    $files[] = self::report($source, $kind, $shownTarget, self::FAILED, $errors[$key] ?? 'The file could not be read.');

                    continue;
                }
                $printer = new Printer($this->dialect, $site, 'tmp_' . trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', substr($target, 0, -5)), '_') . '_', $exact, $raw);
                // (--exact: white space is content, so the formatter has to leave the file alone)
                $twig = ($exact ? FormatConfig::OFF . "\n" : '') . $printer->print($trees[$key]);
                $refused = $this->check !== null ? ($this->check)($twig, $target) : null;
                if ($refused !== null) {
                    // nothing may name the Twig file that will not be there: all over again without this one
                    $broken[$key] = 'Twig does not accept what the converter wrote (' . $refused . '). The file was left alone: this is a fault of the converter.';

                    continue 2;
                }
                // (the lines of a page file count from the top of the file, not of its template)
                $offset = $kind === 'page' ? $heads[$relative]->offset : 0;
                $notes = array_map(
                    static fn(Note $note): array => ['kind' => $note->kind, 'line' => $note->line > 0 ? $note->line + $offset : 0, 'message' => $note->message],
                    $printer->notes(),
                );
                if ($kind === 'page' && $heads[$relative]->prolog !== '') {
                    $notes[] = [
                        'kind' => Note::INFO,
                        'line' => $heads[$relative]->prologLine,
                        'message' => 'The PHP code in front of the template stays in the page file and runs before the Twig file is rendered.',
                    ];
                }
                usort($notes, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);
                $file = self::report($source, $kind, $shownTarget, self::CONVERTED, '', $twig, $notes);
                $file['exact'] = !$exact && self::whiteSpaceCounts($kind === 'page' ? $bodies[$relative] : $legacy[$relative]);
                $results[$key] = count($files);
                $codes[$key] = $twig;
                $files[] = $file;
            }

            break;
        }

        // ---- write
        if ($write) {
            $stamp = date('Ymd-His');
            foreach ($results as $key => $index) {
                [$kind, $relative] = explode(':', $key, 2);
                $path = $this->snippets . $targets[$key];
                $file = $files[$index];
                if (is_file($path) && !$force) {
                    $file['status'] = self::EXISTS;
                    $file['message'] = $kind === 'page'
                        ? 'The Twig file exists and was not touched, and the page file still holds the legacy template (--force converts it anew).'
                        : 'The Twig file exists and was not touched (--force overwrites it).';
                    $files[$index] = $file;
                    unset($results[$key]);

                    continue;
                }
                $before = is_file($path) ? @file_get_contents($path) : false;
                $done = self::put($path, $codes[$key], ($kind === 'page' ? $this->siteDir : $this->snippets) . $relative);
                if ($done && $kind === 'page') {
                    $backup = rtrim($this->backupDir, '/') . '/' . $stamp . '/' . $relative;
                    $done = self::put($backup, $pages[$relative]) && self::put($this->siteDir . $relative, $heads[$relative]->stub($targets[$key]));
                    $file['message'] = 'The original is in ' . $this->shown($backup) . '.';
                }
                if (!$done) {
                    // no Twig file without the page file that renders it: the next run would take it for done
                    $before !== false ? @file_put_contents($path, $before, LOCK_EX) : @unlink($path);
                }
                $file['status'] = $done ? self::WRITTEN : self::FAILED;
                if (!$done) {
                    $file['message'] = self::NOT_WRITTEN;
                    unset($results[$key]);
                }
                $files[$index] = $file;
            }
            $files = array_values($files);
        } elseif (!$force) {
            // (a dry run says what --write would do)
            foreach ($results as $key => $index) {
                if (is_file($this->snippets . $targets[$key])) {
                    $file = $files[$index];
                    $file['message'] = 'The Twig file exists: --write leaves it as it is (--force overwrites it).';
                    $files[$index] = $file;
                }
            }
            $files = array_values($files);
        }

        // ---- what is left over: legacy snippets with a Twig version that no file in use names any more
        $live = [];
        $names = [];
        foreach ($texts as $key => $text) {
            [$kind, $relative] = explode(':', $key, 2);
            if (($kind === 'snippet' && isset($twins[$relative])) || ($kind === 'page' && isset($results[$key]))) {
                continue; // in use only if something still names it; a converted page file names its Twig file only
            }
            $live[$key] = $text;
            $names[$key] = $this->shown(match ($kind) {
                'page' => $this->siteDir . $relative,
                'php' => $this->couchDir . $relative,
                default => $this->snippets . $relative,
            });
        }
        foreach (array_keys($results) as $key) {
            $live['new:' . $key] = $codes[$key];
            $names['new:' . $key] = $this->shown($this->snippets . $targets[$key]);
        }
        do {
            $grown = false;
            foreach (array_keys($twins) as $relative) {
                $relative = (string) $relative;
                if (isset($live['snippet:' . $relative]) || !isset($legacy[$relative])) {
                    continue;
                }
                foreach ($live as $text) {
                    if (str_contains($text, $relative)) {
                        $live['snippet:' . $relative] = $legacy[$relative];
                        $names['snippet:' . $relative] = $this->shown($this->snippets . $relative);
                        $grown = true;

                        break;
                    }
                }
            }
        } while ($grown);
        $unreferenced = [];
        foreach (array_keys($twins) as $relative) {
            $relative = (string) $relative;
            if (!isset($live['snippet:' . $relative]) && isset($legacy[$relative])) {
                $unreferenced[] = $this->shown($this->snippets . $relative);
            }
        }
        // a file embedded under a name that is put together at run time is named nowhere
        $runtime = [];
        foreach ($live as $key => $text) {
            if (str_starts_with($key, 'php:') && $key !== 'php:addons/kfunctions.php') {
                continue; // (the code of addons is full of functions that take the name of a file)
            }
            if (preg_match('~<cms:embed\s+(?!["\'][^"\'<]*["\'])(?!code\b)|<cms:smart_embed\b|\b(?:cms_)?embed\(\s*(?![\'"]|code\b)|\bsmart_embed\(~', $text) === 1) {
                $runtime[] = $names[$key];
            }
        }
        sort($unreferenced);
        $runtime = array_values(array_unique($runtime));
        sort($runtime);

        return ['files' => $files, 'unreferenced' => $unreferenced, 'runtime' => $unreferenced === [] ? [] : $runtime];
    }

    /**
     * Variables with a hyphen get an underscore instead - if every place that names the variable is in a
     * file that is converted in this run, and is a place the converter rewrites. Otherwise the name stays
     * and is written as `var('my-var')`.
     *
     * Only what the templates set themselves is renamed. A variable that Couch or an addon sets has the
     * name it gets there, which may be put together at run time (`frm_` and the name of an input).
     *
     * @param array<string, Usage> $usage   The files that are converted
     * @param array<string, string> $texts  Every file of the site that can name a variable
     * @param list<array{string, string}> $earlier Files with a Twig version from an earlier run: legacy text, Twig text
     * @return array<string, string>
     */
    private static function renames(array $usage, array $texts, array $earlier): array
    {
        $candidates = [];
        $set = [];
        foreach ($usage as $used) {
            $set += $used->set;
            foreach (array_keys($used->variables) as $name) {
                $name = (string) $name;
                if (str_contains($name, '-') && preg_match('/^(?!k_|frm_|rt_)[A-Za-z_][A-Za-z0-9_-]*$/', $name) === 1) {
                    $candidates[$name] = true;
                }
            }
        }
        $renames = [];
        foreach (array_keys($candidates) as $name) {
            $new = strtr($name, '-', '_');
            if (!Dialect::isName($new) || in_array($new, $renames, true)) {
                continue;
            }
            foreach ($earlier as [$legacy, $twig]) {
                if (preg_match(self::word($name), $legacy) === 1 && preg_match(self::word($new), $legacy) !== 1
                    && preg_match(self::word($new), $twig) === 1 && preg_match(self::word($name), $twig) !== 1) {
                    $renames[$name] = $new; // an earlier run gave it this name, and the files it wrote use it

                    continue 2;
                }
            }
            if (!isset($set[$name])) {
                continue;
            }
            $ok = true;
            foreach ($texts as $key => $text) {
                if (preg_match(self::word($new), $text) === 1) {
                    $ok = false; // the new name is taken

                    break;
                }
                $mentions = preg_match_all(self::word($name), $text);
                if ($mentions > 0 && (!isset($usage[$key]) || $mentions !== ($usage[$key]->variables[$name] ?? 0))) {
                    $ok = false; // named in a file that stays, or in a place that is not a variable (a string, a field name)

                    break;
                }
            }
            if ($ok) {
                $renames[$name] = $new;
            }
        }

        return $renames;
    }

    private static function word(string $name): string
    {
        return '~(?<![A-Za-z0-9_.-])' . preg_quote($name, '~') . '(?![A-Za-z0-9_.-])~';
    }

    /**
     * Whether white space is likely to be part of what the template puts out: text that is not HTML
     * (a mail, CSV, JSON), or HTML with <pre> or <textarea>.
     */
    private static function whiteSpaceCounts(string $source): bool
    {
        if (preg_match('~<(?:pre|textarea)\b~i', $source) === 1) {
            return true;
        }
        $text = trim((string) preg_replace('~</?cms:(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>~s', '', $source));

        return $text !== '' && preg_match('~<[A-Za-z!/][^<>]*>~', $text) !== 1;
    }

    private static function twigName(string $relative): string
    {
        $dot = strrpos($relative, '.');
        $slash = strrpos($relative, '/');

        return ($dot !== false && $dot > ($slash === false ? -1 : $slash) + 1 ? substr($relative, 0, $dot) : $relative) . '.twig';
    }

    /**
     * @param list<array{kind: string, line: int, message: string}> $notes
     * @return FileReport
     */
    private static function report(string $source, string $kind, string $target, string $status, string $message, ?string $twig = null, array $notes = []): array
    {
        return ['source' => $source, 'kind' => $kind, 'target' => $target, 'status' => $status, 'message' => $message, 'twig' => $twig, 'exact' => false, 'notes' => $notes];
    }

    /** A path the way the report names it: relative to the site where it lies inside. */
    private function shown(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $this->siteDir) ? substr($path, strlen($this->siteDir)) : $path;
    }

    /**
     * @param ?string $like A file whose permissions a new file gets, and new folders those of the folder they
     *                      are in: what the web server can read it can go on reading. Without it a new
     *                      folder is closed to others.
     */
    private static function put(string $path, string $content, ?string $like = null): bool
    {
        if (!self::makeFolder(dirname($path), $like !== null)) {
            return false;
        }
        $new = !is_file($path);
        if (@file_put_contents($path, $content, LOCK_EX) === false) {
            return false;
        }
        $mode = $new && $like !== null ? @fileperms($like) : false;
        if ($mode !== false) {
            @chmod($path, $mode & 0o666);
        }

        return true;
    }

    private static function makeFolder(string $dir, bool $likeParent): bool
    {
        if (is_dir($dir)) {
            return true;
        }
        $parent = dirname($dir);
        if ($parent === $dir || !self::makeFolder($parent, $likeParent) || (!@mkdir($dir, 0o750) && !is_dir($dir))) {
            return false;
        }
        $mode = $likeParent ? @fileperms($parent) : false;
        if ($mode !== false) {
            @chmod($dir, $mode & 0o7777);
        }

        return true;
    }

    /** Whether a file can be written, or created with the folders it needs. */
    private static function writable(string $path): bool
    {
        if (is_file($path)) {
            return is_writable($path);
        }
        do {
            $path = dirname($path);
        } while (!file_exists($path) && dirname($path) !== $path);

        return is_dir($path) && is_writable($path);
    }

    /**
     * The code of the site that can name a variable or a snippet: addons, kfunctions.php, themes of the
     * admin panel, and PHP files that are no page files.
     *
     * @param list<string> $without The folders that hold no page files
     * @param array<string, string> $pages
     * @return array<string, string> "php:" and the path => text
     */
    private function siteCode(array $without, array $pages): array
    {
        $out = [];
        foreach (['addons/', 'theme/'] as $folder) {
            foreach (self::files($this->couchDir . $folder, [$this->couchDir . 'theme/_system/']) as $relative => $path) {
                $relative = (string) $relative;
                if (preg_match('/\.(?:php|inc|html?|tpl|twig)$/i', $relative) === 1) {
                    $out['php:' . $folder . $relative] = self::text($path) ?? '';
                }
            }
        }
        foreach (self::files($this->siteDir, $without) as $relative => $path) {
            $relative = (string) $relative;
            if (!isset($pages[$relative]) && str_ends_with(strtolower($relative), '.php')) {
                $out['php:../' . $relative] = self::text($path) ?? '';
            }
        }

        return $out;
    }

    /** The text of a file, or null if it is not one the converter reads (too large, binary). */
    private static function text(string $path): ?string
    {
        $size = @filesize($path);
        if ($size === false || $size > self::MAX_BYTES) {
            return null;
        }
        $text = @file_get_contents($path);

        return is_string($text) && !str_contains($text, "\0") ? $text : null;
    }

    private static function folder(string $path): string
    {
        $real = realpath($path);

        return rtrim(str_replace('\\', '/', $real !== false ? $real : $path), '/') . '/';
    }

    /**
     * @param list<string> $without Folders that are not entered
     * @return array<string, string> path relative to the folder => path
     */
    private static function files(string $root, array $without): array
    {
        if (!is_dir($root) || !is_readable($root)) {
            return [];
        }
        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $file) use ($without): bool {
                $name = $file->getFilename();
                if (str_starts_with($name, '.')) {
                    return false;
                }
                if (!$file->isDir()) {
                    return $file->isFile();
                }

                return !$file->isLink() && !in_array($name, self::SKIPPED_FOLDERS, true)
                    && !in_array(rtrim(str_replace('\\', '/', $file->getPathname()), '/') . '/', $without, true);
            },
        );
        $files = [];
        foreach (new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
            if ($file instanceof SplFileInfo) {
                $files[substr(str_replace('\\', '/', $file->getPathname()), strlen($root))] = $file->getPathname();
            }
        }
        ksort($files);

        return $files;
    }
}
