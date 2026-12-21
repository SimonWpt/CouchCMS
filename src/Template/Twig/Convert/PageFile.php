<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * A page file of the legacy kind: the line that loads Couch, the template, and the line that runs it.
 *
 *     <?php require_once( 'couch/cms.php' ); ?>
 *     … template …
 *     <?php COUCH::invoke(); ?>
 *
 * PHP code of the site's own behind the line that loads Couch, in the same block (a `header()` call, say),
 * runs before the template is read; it stays in the page file and runs before the Twig file is rendered.
 */
final readonly class PageFile
{
    private const string REQUIRE = '~^\s*(?<require>(?:require|include)(?:_once)?\b[^;]*\bcms\.php[^;]*;)~';

    private const string END = '~^(?<body>.*)<\?php\s+COUCH::invoke\(\s*(?<arguments>[^;]*?)\s*\)\s*;\s*(?:\?>\s*)?$~s';

    /**
     * @param int $offset     The number of lines in front of the template
     * @param string $prolog  PHP code of the site's own in front of the template, or ''
     * @param int $prologLine The line on which that code begins, 0 without it
     */
    private function __construct(
        public string $require,
        public string $body,
        public string $arguments,
        public int $offset = 0,
        public string $prolog = '',
        public int $prologLine = 0,
    ) {}

    /** Whether a PHP file hands a template to Couch at all. */
    public static function isOne(string $php): bool
    {
        return preg_match('~\b(?:require|include)(?:_once)?\b[^;]*\bcms\.php\b~', $php) === 1 && preg_match('~\bCOUCH::(?:invoke|render)\s*\(~', $php) === 1;
    }

    /** Whether the file is already the one line that renders a Twig file. */
    public static function isStub(string $php): bool
    {
        return preg_match('~\bCOUCH::render\s*\(~', $php) === 1;
    }

    /** Null if the file holds PHP code inside or behind its template: such a file is left alone. */
    public static function read(string $php): ?self
    {
        $php = str_replace("\r\n", "\n", $php);
        $head = self::head($php);
        if ($head === null) {
            return null;
        }
        [$require, $prolog, $prologAt, $start] = $head;
        if (preg_match(self::END, substr($php, $start), $m) !== 1) {
            return null;
        }
        // (an XML declaration is text, not PHP)
        if (preg_match('~<\?(?!xml\b)~', $m['body']) === 1) {
            return null;
        }
        $page = new self(
            $require,
            $m['body'],
            trim($m['arguments']),
            substr_count($php, "\n", 0, $start),
            $prolog,
            $prolog !== '' ? substr_count($php, "\n", 0, $prologAt) + 1 : 0,
        );
        try {
            // a block opened in front of the template and closed behind it: the template is part of the code
            \PhpToken::tokenize($page->stub('x.twig'), TOKEN_PARSE);
        } catch (\ParseError) {
            return null;
        }

        return $page;
    }

    /** What the page file becomes. */
    public function stub(string $twigFile): string
    {
        $render = 'COUCH::render( ' . Dialect::string($twigFile) . ($this->arguments !== '' ? ', ' . $this->arguments : '') . " );\n";

        // (on lines of their own: a comment at the end of the code must not swallow the call)
        return '<?php ' . $this->require . ($this->prolog !== '' ? "\n" . $this->prolog . "\n" : ' ') . $render;
    }

    /**
     * The first block of PHP, read by PHP's own tokenizer (a "?>" in a string does not end it): the line that
     * loads Couch, the code behind it, where that code begins and where the template begins.
     *
     * @return array{string, string, int, int}|null
     */
    private static function head(string $php): ?array
    {
        $at = str_starts_with($php, "\xEF\xBB\xBF") ? 3 : 0;
        $tokens = \PhpToken::tokenize(substr($php, $at));
        if (($tokens[0] ?? null)?->id !== T_OPEN_TAG) {
            return null;
        }
        $at += strlen($tokens[0]->text);
        $source = '';
        $close = null;
        foreach (array_slice($tokens, 1) as $token) {
            if ($token->id === T_CLOSE_TAG) {
                $close = $token->text;

                break;
            }
            $source .= $token->text;
        }
        if ($close === null) {
            return null;
        }
        if (preg_match(self::REQUIRE, $source, $m) !== 1) {
            return null;
        }
        $rest = substr($source, strlen($m[0]));
        $prolog = trim($rest);
        $prologAt = $at + strlen($m[0]) + (strlen($rest) - strlen(ltrim($rest)));
        // (the close tag, with the one line break that PHP drops behind it)
        $start = $at + strlen($source) + strlen($close);

        return [trim($m['require']), self::terminated($prolog), $prologAt, $start];
    }

    /**
     * PHP code with the semicolon that "?>" stands for (it has to stand in front of more code now). Behind
     * a closing brace as well: that may end a closure (`$f = function () {}`), and behind a block the
     * semicolon is an empty statement, as "?>" was.
     */
    private static function terminated(string $code): string
    {
        if ($code === '') {
            return '';
        }
        $tokens = \PhpToken::tokenize('<?php ' . $code);
        for ($i = count($tokens) - 1; $i > 0; --$i) {
            if (!$tokens[$i]->isIgnorable()) {
                break;
            }
        }
        if ($i === 0 || $tokens[$i]->text === ';') {
            return $code;
        }
        $end = 0;
        foreach (array_slice($tokens, 1, $i) as $token) {
            $end += strlen($token->text);
        }

        return substr($code, 0, $end) . ';' . substr($code, $end);
    }
}
