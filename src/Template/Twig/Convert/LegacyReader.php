<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * Reads a legacy template with the legacy parser itself - the converter sees exactly what Couch would
 * run - and hands the result over as plain values.
 */
final class LegacyReader
{
    /**
     * @return list<Tag|Text>
     *
     * @throws LegacySyntaxError
     */
    public static function read(string $source): array
    {
        if (!class_exists(\KParser::class, false)) {
            require_once (defined('K_COUCH_DIR') && is_string(K_COUCH_DIR) ? K_COUCH_DIR : dirname(__DIR__, 4) . '/couch/') . 'parser/parser.php';
        }
        // Twig reads every line break as "\n": the converted file cannot keep another kind
        $source = str_replace("\r\n", "\n", $source);
        $parser = new class ($source, 1) extends \KParser {
            /**
             * @param mixed $msg
             * @param mixed $line_num
             * @param mixed $pos
             */
            public function raise_error($msg, $line_num, $pos): never
            {
                throw new LegacySyntaxError(is_string($msg) ? $msg : 'Syntax error', is_int($line_num) ? $line_num : 0);
            }
        };
        $dom = $parser->get_DOM();

        // (an addon may have changed the text on the way in: positions refer to what was parsed)
        return self::nodes($dom->children, is_string($parser->str) ? $parser->str : $source, false);
    }

    /**
     * @return list<Tag|Text>
     */
    private static function nodes(mixed $children, string $source, bool $quoted): array
    {
        $out = [];
        foreach (is_array($children) ? $children : [] as $child) {
            if (!$child instanceof \KNode) {
                continue;
            }
            if ($child->type === K_NODE_TYPE_TEXT) {
                $text = is_string($child->text) ? $child->text : '';
                // Where the text began in the file. A text follows a tag directly, or the line break the
                // parser dropped behind that tag. (Inside a quoted parameter every " was written as \".)
                $start = (is_int($child->char_num) ? $child->char_num : 0) - strlen($text) - ($quoted ? substr_count($text, '"') : 0);
                $dropped = $start > 0 && ($source[$start - 1] ?? '') === "\n";
                if ($text !== '' || $dropped) {
                    $out[] = new Text($text, $dropped);
                }

                continue;
            }
            $params = [];
            foreach (is_array($child->attributes) ? $child->attributes : [] as $attr) {
                if (is_array($attr)) {
                    $params[] = self::param($attr, $source);
                }
            }
            $out[] = new Tag(
                is_string($child->name) ? $child->name : '',
                $params,
                self::nodes($child->children, $source, $quoted),
                is_int($child->line_num) ? $child->line_num : 0,
            );
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $attr
     */
    private static function param(array $attr, string $source): Param
    {
        $name = isset($attr['name']) && is_string($attr['name']) ? $attr['name'] : null;
        $op = isset($attr['op']) && is_string($attr['op']) ? $attr['op'] : null;
        if (!array_key_exists('value', $attr)) {
            return new Param($name, $op, Param::NONE);
        }
        $value = $attr['value'];
        $type = $attr['value_type'] ?? null;
        if ($type === K_VAL_TYPE_SPECIAL && $value instanceof \KNode) {
            return new Param($name, $op, Param::SPECIAL, '', self::nodes($value->children, $source, true));
        }

        return new Param($name, $op, $type === K_VAL_TYPE_VARIABLE ? Param::VARIABLE : Param::LITERAL, is_string($value) ? $value : '');
    }
}
