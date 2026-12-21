<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Support;

use CurlHandle;
use PDO;
use RuntimeException;

/**
 * A complete installation in a temporary directory, served by PHP's built-in web server on a loopback
 * port. Tests write templates into it and request them the way a browser would.
 *
 * One installation is shared by all tests of a run (see shared()): installing takes a moment, and
 * tests keep apart by using their own template and file names.
 */
final class TestSite
{
    public const string ADMIN_USER = 'admin';
    public const string ADMIN_PASSWORD = 'Test!Site#2026';

    private static ?self $shared = null;

    public readonly string $dir;
    public readonly string $url;

    /** @var resource|null */
    private $server;
    private readonly string $serverLog;
    private int $logOffset = 0;
    private CurlHandle $visitor;
    private ?CurlHandle $admin = null;

    public static function shared(): self
    {
        if (self::$shared === null) {
            self::$shared = new self();
            register_shutdown_function(static function (): void {
                self::$shared?->stop();
                self::$shared = null;
            });
        }

        return self::$shared;
    }

    private function __construct()
    {
        $root = dirname(__DIR__, 2);
        $this->dir = sys_get_temp_dir() . '/couch-testsite-' . bin2hex(random_bytes(6));
        $this->serverLog = $this->dir . '/server.log';
        $port = self::freePort();
        $this->url = 'http://127.0.0.1:' . $port . '/';

        if (!mkdir($this->dir, 0o750, true)) {
            throw new RuntimeException('Cannot create ' . $this->dir);
        }
        self::copyTree($root . '/couch', $this->dir . '/couch');
        self::copyTree($root . '/bin', $this->dir . '/bin');
        symlink($root . '/vendor', $this->dir . '/vendor');
        symlink($root . '/src', $this->dir . '/src');
        @unlink($this->dir . '/couch/config.php');
        @unlink($this->dir . '/couch/addons/kfunctions.php');

        $config = (string) file_get_contents($root . '/couch/config.example.php');
        $config = (string) preg_replace("/define\\(\\s*'K_REMOVE_FOOTER_LINK'\\s*,\\s*0\\s*\\)/", "define( 'K_REMOVE_FOOTER_LINK', 1 )", $config);
        $marker = "if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly";
        if (!str_contains($config, $marker)) {
            throw new RuntimeException('config.example.php has no place for the test settings');
        }
        $config = str_replace($marker, $marker . "\n    define( 'K_SITE_URL', '" . $this->url . "' );", $config);
        file_put_contents($this->dir . '/couch/config.php', $config);

        $install = self::run(
            [PHP_BINARY, $this->dir . '/bin/couch', 'install', '--admin-user=' . self::ADMIN_USER, '--no-ansi'],
            ['COUCH_ADMIN_PASSWORD' => self::ADMIN_PASSWORD, 'COUCH_CONFIG' => ''],
        );
        if ($install['code'] !== 0) {
            throw new RuntimeException('Installing the test site failed: ' . $install['out'] . $install['err']);
        }

        $log = fopen($this->serverLog, 'a');
        if ($log === false) {
            throw new RuntimeException('Cannot write ' . $this->serverLog);
        }
        $server = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=-1', '-S', '127.0.0.1:' . $port, '-t', $this->dir],
            [0 => ['pipe', 'r'], 1 => $log, 2 => $log],
            $pipes,
            $this->dir,
            ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv(),
        );
        if (!is_resource($server)) {
            throw new RuntimeException('Cannot start the web server of the test site');
        }
        $this->server = $server;
        $this->visitor = self::client();

        for ($i = 0; $i < 100; ++$i) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        throw new RuntimeException('The web server of the test site did not come up: ' . (string) file_get_contents($this->serverLog));
    }

    public function stop(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
        self::removeTree($this->dir);
    }

    /** Writes a file of the site (a page file, a snippet, a Twig file), creating its directory. */
    public function write(string $path, string $content): void
    {
        $file = $this->dir . '/' . ltrim($path, '/');
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o750, true)) {
            throw new RuntimeException('Cannot create the directory of ' . $file);
        }
        file_put_contents($file, $content);
        clearstatcache(true, $file);
    }

    public function get(string $path, bool $asAdmin = false): Response
    {
        return $this->request($asAdmin ? $this->admin() : $this->visitor, $path, null);
    }

    /**
     * The first column of the first row a query returns, as text ('' when there is none).
     *
     * @param list<string|int> $parameters
     */
    public function value(string $sql, array $parameters = []): string
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($parameters);
        $value = $statement->fetchColumn();

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Runs the site's own bin/couch.
     *
     * @param list<string> $arguments
     * @return array{code: int, out: string, err: string}
     */
    public function cli(array $arguments, ?string $workingDirectory = null): array
    {
        return self::run([PHP_BINARY, $this->dir . '/bin/couch', ...$arguments, '--no-ansi'], ['COLUMNS' => '500'], $workingDirectory);
    }

    /** A GET that does not follow a redirect: the answer carries status and target. */
    public function getWithoutRedirect(string $path): Response
    {
        return $this->request($this->visitor, $path, null, false);
    }

    /**
     * Changes settings of the site's config.php (integer constants that the example file defines)
     * and returns the function that puts the previous file back.
     *
     * @param array<string, int> $constants
     * @return \Closure(): void
     */
    public function configure(array $constants): \Closure
    {
        $file = $this->dir . '/couch/config.php';
        $before = (string) file_get_contents($file);
        $config = $before;
        foreach ($constants as $name => $value) {
            $config = (string) preg_replace("/define\\(\\s*'" . preg_quote($name, '/') . "'\\s*,\\s*\\d+\\s*\\)/", "define( '" . $name . "', " . $value . ' )', $config, 1, $count);
            if ($count !== 1) {
                throw new RuntimeException('config.php does not define ' . $name . ' as a number');
            }
        }
        file_put_contents($file, $config);
        clearstatcache(true, $file);

        return static function () use ($file, $before): void {
            file_put_contents($file, $before);
            clearstatcache(true, $file);
        };
    }

    /** @param array<string, string> $fields */
    public function post(string $path, array $fields, bool $asAdmin = false): Response
    {
        return $this->request($asAdmin ? $this->admin() : $this->visitor, $path, $fields);
    }

    /**
     * Opens a page the way its developer does after changing it: logged in as super-admin, which is
     * what registers the template and its fields. Twice, because some definitions (routes, the
     * default page) are only complete after the second visit.
     */
    public function visitAsAdmin(string $path): Response
    {
        $this->get($path, true);

        return $this->get($path, true);
    }

    /** Forgets the visitor's cookies: the next request is a new, anonymous visitor. */
    public function newVisitor(): void
    {
        $this->visitor = self::client();
    }

    public function pdo(): PDO
    {
        $pdo = new PDO('sqlite:' . $this->dir . '/storage/database/couch.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA query_only = 1');

        return $pdo;
    }

    /**
     * What PHP reported since the last call: warnings, notices, deprecations and uncaught errors.
     *
     * @return list<string>
     */
    public function phpErrors(): array
    {
        clearstatcache(true, $this->serverLog);
        $log = (string) file_get_contents($this->serverLog, false, null, $this->logOffset);
        $this->logOffset += strlen($log);

        $errors = [];
        foreach (explode("\n", $log) as $line) {
            if (preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)|[Uu]ncaught/', $line) === 1) {
                $errors[] = (string) preg_replace('/^\[[^\]]*\] /', '', $line);
            }
        }

        return $errors;
    }

    private function admin(): CurlHandle
    {
        if ($this->admin !== null) {
            return $this->admin;
        }

        $client = self::client();
        $form = $this->request($client, 'couch/login.php', null);
        if (preg_match('/name="nonce" value="([a-f0-9]+)"/', $form->body, $m) !== 1) {
            throw new RuntimeException('The login form of the test site has no nonce: ' . substr($form->body, 0, 300));
        }
        $this->request($client, 'couch/login.php', [
            'k_user_name' => self::ADMIN_USER,
            'k_user_pwd' => self::ADMIN_PASSWORD,
            'nonce' => $m[1],
            'k_cookie_test' => '1',
            'k_login' => '1',
        ]);
        $check = $this->request($client, 'couch/', null);
        if (!str_contains($check->body, 'k_logout') && !str_contains($check->body, 'logout')) {
            throw new RuntimeException('Logging in to the test site failed: ' . substr(strip_tags($check->body), 0, 300));
        }

        return $this->admin = $client;
    }

    /** @param array<string, string>|null $fields */
    private function request(CurlHandle $client, string $path, ?array $fields, bool $follow = true): Response
    {
        $url = str_starts_with($path, 'http') ? $path : $this->url . ltrim($path, '/');

        // Redirects are followed by hand, and only within the test site.
        for ($hop = 0; $hop < 6; ++$hop) {
            curl_setopt($client, CURLOPT_URL, $url);
            if ($fields !== null) {
                curl_setopt($client, CURLOPT_POST, true);
                curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($fields));
            } else {
                curl_setopt($client, CURLOPT_HTTPGET, true);
            }
            $body = curl_exec($client);
            if (!is_string($body)) {
                throw new RuntimeException('Request to ' . $url . ' failed: ' . curl_error($client));
            }
            $status = (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE);
            $location = (string) curl_getinfo($client, CURLINFO_REDIRECT_URL);
            if ($follow && $status >= 300 && $status < 400 && $location !== '' && str_starts_with($location, $this->url)) {
                $url = $location;
                $fields = null;
                continue;
            }

            return new Response($status, $body, $url, $location);
        }
        throw new RuntimeException('Too many redirects for ' . $path);
    }

    private static function client(): CurlHandle
    {
        $client = curl_init();
        curl_setopt_array($client, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEFILE => '', // keep cookies in memory for this client
            CURLOPT_TIMEOUT => 60,
            CURLOPT_PROXY => '',
        ]);

        return $client;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('No free port for the test site');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{code: int, out: string, err: string}
     */
    private static function run(array $command, array $env, ?string $workingDirectory = null): array
    {
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory, $env + getenv());
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot run ' . implode(' ', $command));
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to) && !mkdir($to, 0o750, true)) {
            throw new RuntimeException('Cannot create ' . $to);
        }
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($from . '/' . $entry) && !is_link($from . '/' . $entry)) {
                self::copyTree($from . '/' . $entry, $to . '/' . $entry);
            } else {
                copy($from . '/' . $entry, $to . '/' . $entry);
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}
