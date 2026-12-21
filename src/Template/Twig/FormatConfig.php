<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use stdClass;

/**
 * The configuration of djLint (https://djlint.com), the formatter for Twig files: which blocks there are,
 * and which files it has to leave alone. Settings that are in the file already are kept.
 */
final class FormatConfig
{
    /** The comments djLint reads. Nothing between them is touched; Twig drops them and the line break behind. */
    public const string OFF = '{# djlint:off #}';
    public const string ON = '{# djlint:on #}';

    /**
     * What a new configuration starts with. Without the settings from quote_style on djLint rewrites more
     * than white space: Twig reads "#{…}" in double quotes only, and an entity is not the same as its character.
     */
    private const array DEFAULTS = [
        'profile' => 'nunjucks', // (what djLint itself takes for Twig)
        'extension' => 'twig',
        'max_blank_lines' => 1,
        'quote_style' => 'single',
        'no_function_formatting' => true,
        'no_set_formatting' => true,
        'no_entity_formatting' => true,
        'ignore_case' => true,
    ];

    /** Ends the entries of extend_exclude that are ours. (The patterns are "verbose": this is a comment.) */
    private const string MINE = ' # djlint:off';

    /**
     * @param list<string> $blocks  The names of the block tags
     * @param list<string> $exclude Files to leave alone, relative to the folder of the configuration
     * @throws \JsonException if the present file is not a JSON object
     */
    public static function build(?string $present, array $blocks, array $exclude, ?int $indent = null): string
    {
        $settings = $present === null || trim($present) === '' ? new stdClass() : json_decode($present, false, 32, JSON_THROW_ON_ERROR);
        if (!$settings instanceof stdClass) {
            throw new \JsonException('the settings are not a JSON object');
        }
        // (nested settings stay objects: an empty one must not become a list)
        $settings = get_object_vars($settings) + self::DEFAULTS;
        if ($indent !== null) {
            $settings['indent'] = $indent;
        }

        // names somebody added stay
        $names = array_unique([...$blocks, ...self::items($settings['custom_blocks'] ?? [])]);
        sort($names);
        $settings['custom_blocks'] = implode(',', $names);

        $patterns = array_filter(self::items($settings['extend_exclude'] ?? []), static fn(string $pattern): bool => !str_ends_with($pattern, self::MINE));
        sort($exclude);
        foreach ($exclude as $file) {
            $patterns[] = preg_replace('~[^A-Za-z0-9_/\x80-\xff]~', '\\\\$0', $file) . '$' . self::MINE;
        }
        unset($settings['extend_exclude']);
        if ($patterns !== []) {
            $settings['extend_exclude'] = array_values($patterns);
        }

        return json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** Whether a file is marked to be left alone as a whole: "djlint:off" is its first line and never ends. */
    public static function isOff(string $source): bool
    {
        return preg_match('~\A(?:\xEF\xBB\xBF)?\s*\{#-?\s*djlint:off\s*-?#\}[ \t]*(?:\r?\n|\z)~', $source) === 1
            && preg_match('~\{#-?\s*djlint:on\b~', $source) !== 1;
    }

    /**
     * A setting that djLint takes as a list or as one text with commas. (A comma in brackets or braces, or
     * behind a backslash, belongs to a pattern.)
     *
     * @return list<string>
     */
    private static function items(mixed $setting): array
    {
        if (is_string($setting)) {
            preg_match_all('~(?:\\\\.|\[(?:\\\\.|[^\]\\\\])*\]|\{[^}]*\}|[^,])+~s', $setting, $matches);
            $setting = $matches[0];
        }
        $items = array_map(static fn(mixed $item): string => is_string($item) ? trim($item) : '', is_array($setting) ? $setting : []);

        return array_values(array_filter($items, static fn(string $item): bool => $item !== ''));
    }
}
