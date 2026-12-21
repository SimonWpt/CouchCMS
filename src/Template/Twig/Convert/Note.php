<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/** One line of the report: something the converter decided that the author should know about. */
final readonly class Note
{
    /** A variable got a name that is valid in Twig. */
    public const string RENAMED = 'renamed';

    /** A `scope` parameter was dropped, or a value now outlives the tag it was set in. */
    public const string SCOPE = 'scope';

    /** `|raw` was added - or, with --no-raw, a value is escaped now. */
    public const string RAW = 'raw';

    /** An embedded file that stays a legacy file. */
    public const string EMBED = 'embed';

    /** Something that has no Twig form and was kept as legacy code. */
    public const string KEPT = 'kept';

    /** Anything else worth a look. */
    public const string INFO = 'info';

    public function __construct(public string $kind, public int $line, public string $message) {}
}
