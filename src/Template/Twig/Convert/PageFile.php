<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * A page file of the legacy kind: the line that loads Couch, the template, and the line that runs it.
 *
 *     <?php require_once( 'couch/cms.php' ); ?>
 *     … template …
 *     <?php COUCH::invoke(); ?>
 */
final readonly class PageFile
{
    private const string PATTERN = '~^(?:\xEF\xBB\xBF)?<\?php\s+(?<require>(?:require|include)(?:_once)?\b[^;]*\bcms\.php[^;]*;)\s*\?>\n?'
        . '(?<body>.*)<\?php\s+COUCH::invoke\(\s*(?<arguments>[^;]*?)\s*\)\s*;\s*(?:\?>\s*)?$~s';

    /**
     * @param int $offset The number of lines in front of the template
     */
    private function __construct(
        public string $require,
        public string $body,
        public string $arguments,
        public int $offset = 0,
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

    /** Null if the file holds PHP code other than the two lines of Couch: such a file is left alone. */
    public static function read(string $php): ?self
    {
        $php = str_replace("\r\n", "\n", $php);
        if (preg_match(self::PATTERN, $php, $m) !== 1) {
            return null;
        }
        // (an XML declaration is text, not PHP)
        if (preg_match('~<\?(?!xml\b)~', $m['body']) === 1) {
            return null;
        }

        return new self(trim($m['require']), $m['body'], trim($m['arguments']), substr_count($php, "\n", 0, (int) strpos($php, $m['body'], strlen($m['require']))));
    }

    /** What the page file becomes. */
    public function stub(string $twigFile): string
    {
        return '<?php ' . $this->require . ' COUCH::render( ' . Dialect::string($twigFile) . ($this->arguments !== '' ? ', ' . $this->arguments : '') . " );\n";
    }
}
