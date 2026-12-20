<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Sqlite;

use Normalizer;

/**
 * MySQL's full-text search the way CouchCMS relies on it: MATCH ... AGAINST on the MyISAM table
 * couch_fulltext (collation utf8_general_ci), in boolean mode to select rows and in natural language
 * mode to rank them.
 *
 * What is reproduced:
 *  - a word is a run of letters, digits and underscores; everything else separates words
 *  - upper/lower case and accents make no difference ("uber" finds "Über", "strase" finds "Straße")
 *  - only whole words match; "term*" matches words that begin with the term
 *  - words of less than four characters are not indexed: they never match and are dropped from a query
 *  - boolean mode: "+word" is required, "-word" excluded, a bare word optional, '"a phrase"' has to
 *    occur as such; the signs only count at the beginning of a term ("e-mail" is two words)
 *  - natural language mode: the relevance of the MyISAM engine, including words that occur in half of
 *    all rows or more counting for nothing
 *
 * Not reproduced: MySQL's list of English stop words (it would hide ordinary words of other languages),
 * grouping with parentheses and the weighting operators < > ~ (accepted and ignored).
 */
final class FullTextSearch
{
    public const int MIN_WORD_LENGTH = 4;

    private const string WORD_CHAR = '[\p{L}\p{N}_]';

    /** @var array<string, list<array{words: list<string>, prefix: bool, sign: int}>> */
    private array $booleanQueries = [];

    /** @var array<string, array<string, int>> */
    private array $naturalQueries = [];

    /** @var array<string, string> the documents seen last, folded */
    private array $foldedDocuments = [];

    /**
     * MATCH (...) AGAINST ('...' IN BOOLEAN MODE): does the text satisfy the query?
     */
    public function matchesBoolean(string $text, string $query): bool
    {
        $terms = $this->booleanQuery($query);
        if ($terms === []) {
            return false;
        }

        $document = $this->foldDocument($text);
        $hasRequired = false;
        $optionalFound = false;

        foreach ($terms as $term) {
            $found = $this->termOccurs($document, $term);

            if ($term['sign'] < 0) {
                if ($found) {
                    return false;
                }
            } elseif ($term['sign'] > 0) {
                if (!$found) {
                    return false;
                }
                $hasRequired = true;
            } elseif ($found) {
                $optionalFound = true;
            }
        }

        return $hasRequired || $optionalFound;
    }

    /**
     * MATCH (...) AGAINST ('...'): the relevance of the text for the words of the query.
     *
     * @param string|null $statistics what collect() gathered over all rows of the table (JSON); without it
     *                                every word counts the same, however common it is
     */
    public function relevance(string $text, string $query, ?string $statistics = null): float
    {
        $queryWords = $this->naturalQuery($query);
        if ($queryWords === []) {
            return 0.0;
        }

        $frequencies = array_count_values(self::words($this->foldDocument($text), true));
        $unique = count($frequencies);
        if ($unique === 0) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($frequencies as $frequency) {
            $sum += log($frequency) + 1;
        }
        $lengthNorm = $unique / (1 + 0.0115 * $unique);

        [$rows, $rowsWithWord] = self::readStatistics($statistics);

        $relevance = 0.0;
        foreach ($queryWords as $word => $times) {
            $frequency = $frequencies[$word] ?? 0;
            if ($frequency === 0) {
                continue;
            }

            $rarity = 1.0;
            if ($rows !== null) {
                $with = $rowsWithWord[$word] ?? 0;
                $rarity = $with > 0 && $rows > $with ? max(0.0, log(($rows - $with) / $with)) : 0.0;
            }

            $relevance += (log($frequency) + 1) / $sum * $lengthNorm * $rarity * $times;
        }

        return $relevance;
    }

    /**
     * One step of the aggregate that counts, for a natural language query, the rows of the table and
     * the rows each word of the query occurs in.
     *
     * @param array{rows: int, with: array<string, int>}|null $state
     *
     * @return array{rows: int, with: array<string, int>}
     */
    public function collect(?array $state, string $text, string $query): array
    {
        $state ??= ['rows' => 0, 'with' => []];
        ++$state['rows'];

        $queryWords = $this->naturalQuery($query);
        if ($queryWords === []) {
            return $state;
        }

        $document = $this->foldDocument($text);
        foreach (array_keys($queryWords) as $word) {
            $word = (string) $word;
            if ($this->termOccurs($document, ['words' => [$word], 'prefix' => false, 'sign' => 0])) {
                $state['with'][$word] = ($state['with'][$word] ?? 0) + 1;
            }
        }

        return $state;
    }

    /**
     * Lower case without accents, the way the collation utf8_general_ci compares.
     */
    public static function fold(string $text): string
    {
        if ($text === '') {
            return '';
        }
        if (preg_match('/[\x80-\xff]/', $text) !== 1) {
            return strtolower($text);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        $text = mb_strtolower($text, 'UTF-8');
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $text = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $text;
        }

        return str_replace('ß', 's', $text);
    }

    /**
     * @return list<string>
     */
    private static function words(string $folded, bool $indexedOnly): array
    {
        if (preg_match_all('/' . self::WORD_CHAR . ($indexedOnly ? '{' . self::MIN_WORD_LENGTH . ',}' : '+') . '/u', $folded, $m) === false) {
            return [];
        }

        return $m[0];
    }

    /**
     * @param array{words: list<string>, prefix: bool, sign: int} $term
     */
    private function termOccurs(string $document, array $term): bool
    {
        if ($term['words'] === []) {
            return false;
        }

        foreach ($term['words'] as $word) {
            if (!str_contains($document, $word)) {
                return false;
            }
        }

        if (count($term['words']) > 1) {
            // a phrase: the same words in the same order, whatever stands between them
            return str_contains(' ' . implode(' ', self::words($document, false)) . ' ', ' ' . implode(' ', $term['words']) . ' ');
        }

        $word = $term['words'][0];
        if ($term['prefix']) {
            $missing = max(0, self::MIN_WORD_LENGTH - mb_strlen($word, 'UTF-8'));
            $end = $missing > 0 ? self::WORD_CHAR . '{' . $missing . ',}' : '';
        } else {
            $end = '(?!' . self::WORD_CHAR . ')';
        }

        return preg_match('/(?<!' . self::WORD_CHAR . ')' . preg_quote($word, '/') . $end . '/u', $document) === 1;
    }

    private function foldDocument(string $text): string
    {
        $key = hash('xxh3', $text);
        if (!isset($this->foldedDocuments[$key])) {
            if (count($this->foldedDocuments) >= 8) {
                array_shift($this->foldedDocuments);
            }
            $this->foldedDocuments[$key] = self::fold($text);
        }

        return $this->foldedDocuments[$key];
    }

    /**
     * @return array<string, int> word => number of times it is given
     */
    private function naturalQuery(string $query): array
    {
        return $this->naturalQueries[$query] ??= array_count_values(self::words(self::fold($query), true));
    }

    /**
     * @return list<array{words: list<string>, prefix: bool, sign: int}>
     */
    private function booleanQuery(string $query): array
    {
        return $this->booleanQueries[$query] ??= self::parseBooleanQuery($query);
    }

    /**
     * @return list<array{words: list<string>, prefix: bool, sign: int}>
     */
    private static function parseBooleanQuery(string $query): array
    {
        $chars = preg_split('//u', self::fold($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return [];
        }

        $isWordChar = static fn(string $char): bool => preg_match('/^' . self::WORD_CHAR . '$/u', $char) === 1;
        $count = count($chars);
        $terms = [];
        $sign = 0;
        $afterSpace = true; // a sign only counts at the beginning of a term

        for ($i = 0; $i < $count;) {
            $char = $chars[$i];

            if ($isWordChar($char)) {
                $word = '';
                while ($i < $count && $isWordChar($chars[$i])) {
                    $word .= $chars[$i++];
                }
                $prefix = $i < $count && $chars[$i] === '*';
                if ($prefix) {
                    ++$i;
                }
                // too short to be in the index: MySQL drops such a word from the query (unless truncated)
                if ($prefix || mb_strlen($word, 'UTF-8') >= self::MIN_WORD_LENGTH) {
                    $terms[] = ['words' => [$word], 'prefix' => $prefix, 'sign' => $sign];
                }
                $sign = 0;
                $afterSpace = false;

                continue;
            }

            if ($char === '"') {
                $end = array_search('"', array_slice($chars, $i + 1), true);
                $length = $end === false ? $count - $i - 1 : (int) $end; // not closed: up to the end of the query
                $words = self::words(implode('', array_slice($chars, $i + 1, $length)), false);
                $indexed = array_filter($words, static fn(string $w): bool => mb_strlen($w, 'UTF-8') >= self::MIN_WORD_LENGTH);
                if ($words !== []) {
                    // a phrase of nothing but short words cannot be looked up: it is kept, but never found
                    $terms[] = ['words' => $indexed !== [] ? $words : [], 'prefix' => false, 'sign' => $sign];
                }
                $sign = 0;
                $afterSpace = false;
                $i += $length + 2;

                continue;
            }

            if ($afterSpace && ($char === '+' || $char === '-')) {
                $sign = $char === '+' ? 1 : -1;
            } elseif ($afterSpace && ($char === '<' || $char === '>' || $char === '~')) {
                // weighting operators: no influence on which rows match
            } else {
                $afterSpace = $char === '(' || $char === ')' || trim($char) === '';
                $sign = 0;
            }
            ++$i;
        }

        return $terms;
    }

    /**
     * @return array{0: int|null, 1: array<string, int>}
     */
    private static function readStatistics(?string $statistics): array
    {
        if ($statistics === null || $statistics === '') {
            return [null, []];
        }

        $data = json_decode($statistics, true);
        if (!is_array($data) || !is_int($data['rows'] ?? null)) {
            return [null, []];
        }

        $with = [];
        foreach (is_array($data['with'] ?? null) ? $data['with'] : [] as $word => $rows) {
            if (is_int($rows)) {
                $with[(string) $word] = $rows;
            }
        }

        return [$data['rows'], $with];
    }
}
