<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit;

use CouchCMS\Storage\Sqlite\FullTextSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The expected results were taken from MariaDB 10.2 (MyISAM table, utf8_general_ci, ft_min_word_len = 4)
 * holding the same rows: which rows MATCH ... AGAINST (... IN BOOLEAN MODE) selects, and the relevance
 * MATCH ... AGAINST (...) gives each of them.
 */
final class FullTextSearchTest extends TestCase
{
    private const array ROWS = [
        1 => 'Die Realschule an der Burg liegt im Grünen',
        2 => 'Mittagessen an der Schule, Notebook-Klassen und E-Mail',
        3 => "Förderkonzept der Schule: Straße, Maße, O'Neil und C++ sowie foo_bar",
        4 => 'Unterricht unter der Woche; Unterrichtsfächer',
        5 => 'aktuelle Infektionslage in Herne. Die aktuelle Lage. Infektionslage aktuelle',
        6 => 'abc abcd abcde ab1 1234 12 2020 a.b.c.d www.example.com also will',
        7 => 'Schule Schule Schule Schule kurz',
        8 => 'Eine lange Seite über die Schule mit sehr vielen weiteren Wörtern die alle unterschiedlich sind damit die Länge wächst und wächst immer weiter fort',
    ];

    /**
     * MySQL leaves its English stop words ("also", "will", "example") out of a row's length, which is
     * deliberately not reproduced: the relevance of this row differs slightly (1.80 instead of 1.86).
     */
    private const int ROW_WITH_STOP_WORDS = 6;

    /**
     * @return iterable<array{string, array<int, float>}>
     */
    public static function mariaDbResults(): iterable
    {
        yield ['+schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+Schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+SCHULE', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+realschule', [1 => 1.860]];
        yield ['+real', []];
        yield ['+real*', [1 => 0.000]];
        yield ['+*schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schul*', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+forderkonzept', [3 => 1.801]];
        yield ['+förderkonzept', [3 => 1.801]];
        yield ['+foerderkonzept', []];
        yield ['+strasse', []];
        yield ['+straße', [3 => 1.801]];
        yield ['+strase', [3 => 1.801]];
        yield ['+masse', []];
        yield ['+mase', [3 => 1.801]];
        yield ['+grunen', [1 => 1.860]];
        yield ['+grünen', [1 => 1.860]];
        yield ['+notebook', [2 => 1.840]];
        yield ['+klassen', [2 => 1.840]];
        yield ['+notebook-klassen', [2 => 3.680]];
        yield ['+Notebook-Klassen', [2 => 3.680]];
        yield ['+e-mail', [2 => 1.840]];
        yield ['+mail', [2 => 1.840]];
        yield ['+email', []];
        yield ['+o\'neil', [3 => 1.801]];
        yield ['+neil', [3 => 1.801]];
        yield ['+oneil', []];
        yield ['+foo_bar', [3 => 1.801]];
        yield ['+foo', []];
        yield ['+bar', []];
        yield ['+c++', []];
        yield ['+abc', []];
        yield ['+abcd', [6 => 1.860]];
        yield ['+abcde', [6 => 1.860]];
        yield ['+ab1', []];
        yield ['+ab*', [6 => 0.000]];
        yield ['+abc*', [6 => 0.000]];
        yield ['+1234', [6 => 1.860]];
        yield ['+12', []];
        yield ['+2020', [6 => 1.860]];
        yield ['+20*', [6 => 0.000]];
        yield ['+a.b.c.d', []];
        yield ['+an', []];
        yield ['+der', []];
        yield ['+an +schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+der +schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+sch', []];
        yield ['+sch*', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+unter', [4 => 1.860]];
        yield ['+unter*', [4 => 1.860, 8 => 0.000]];
        yield ['+unterricht', [4 => 1.860]];
        yield ['+unterricht*', [4 => 1.860]];
        yield ['+"aktuelle +Infektionslage"', [5 => 4.872]];
        yield ['+"Infektionslage +aktuelle"', [5 => 4.872]];
        yield ['+"aktuelle +Lage"', [5 => 3.981]];
        yield ['+"aktuelle +in"', []];
        yield ['+"in +Herne"', [5 => 1.285]];
        yield ['+"Lage. +Infektionslage"', [5 => 3.460]];
        yield ['+schule -burg', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule -kurz', [2 => 0.000, 3 => 0.000, 8 => 0.000]];
        yield ['+schule +kurz', [7 => 1.123]];
        yield ['+schule +gibtesnicht', []];
        yield ['schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+', []];
        yield ['+*', []];
        yield ['+"', []];
        yield ['+""', []];
        yield ['+(schule)', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule)', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+<schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule,', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule.', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule!', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+Schule:', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+über', [8 => 1.505]];
        yield ['+uber', [8 => 1.505]];
        yield ['+ueber', []];
        yield ['+Wörtern', [8 => 1.505]];
        yield ['+wortern', [8 => 1.505]];
        yield ['+wachst', [8 => 2.548]];
        yield ['+notebook-gibtesnicht', [2 => 1.840]];
        yield ['+gibtesnicht-notebook', []];
        yield ['+"an +der"', []];
        yield ['+"der +Schule"', [2 => 0.000, 3 => 0.000]];
        yield ['-schule', []];
        yield ['schule burg', [1 => 1.860, 2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule burg', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule*', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+"schule"', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+schule"', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['"schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+foo_*', [3 => 0.000]];
        yield ['+förder*', [3 => 0.000]];
        yield ['+forder*', [3 => 0.000]];
        yield ['+ÜBER', [8 => 1.505]];
        yield ['+schule +schule', [2 => 0.000, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+1234*', [6 => 1.860]];
        yield ['+a*', [5 => 0.000, 6 => 0.000, 8 => 0.000]];
        yield ['+mittagessen +notebook', [2 => 3.680]];
        yield ['+mittagessen +realschule', []];
        yield ['mittagessen realschule', [1 => 1.860, 2 => 1.840]];
        yield ['-mittagessen realschule schule', [1 => 1.860, 3 => 0.000, 7 => 0.000, 8 => 0.000]];
        yield ['+"notebook +klassen"', [2 => 3.680]];
        yield ['+"notebook-klassen"', [2 => 3.680]];
        yield ['+"klassen +notebook"', []];
        yield ['+"E-Mail"', [2 => 1.840]];
        yield ['+schule +"an +der"', []];
    }

    /**
     * @param array<int, float> $expected row => relevance
     */
    #[DataProvider('mariaDbResults')]
    public function testSelectsAndRanksLikeMariaDb(string $query, array $expected): void
    {
        $search = new FullTextSearch();

        $statistics = null;
        foreach (self::ROWS as $text) {
            $statistics = $search->collect($statistics, $text, $query);
        }
        $statistics = json_encode($statistics, JSON_THROW_ON_ERROR);

        $found = [];
        foreach (self::ROWS as $id => $text) {
            if ($search->matchesBoolean($text, $query)) {
                $found[$id] = round($search->relevance($text, $query, $statistics), 3);
            }
        }

        self::assertSame(array_keys($expected), array_keys($found), 'rows found');
        foreach ($found as $id => $relevance) {
            if ($id === self::ROW_WITH_STOP_WORDS) {
                continue;
            }
            self::assertEqualsWithDelta($expected[$id], $relevance, 0.0011, 'relevance of row ' . $id);
        }
    }

    public function testWordsOfEveryLengthCountInsideAPhraseOnly(): void
    {
        $search = new FullTextSearch();

        self::assertFalse($search->matchesBoolean('Tag der offenen Tür', '+der'), 'too short to be indexed');
        self::assertTrue($search->matchesBoolean('Tag der offenen Tür', '+der +offenen'), 'a short word is dropped from the query');
        self::assertTrue($search->matchesBoolean('Tag der offenen Tür', '+"der +offenen"'));
        self::assertFalse($search->matchesBoolean('Tag der offenen Tür', '+"offenen +der"'));
        self::assertFalse($search->matchesBoolean('Tag der offenen Tür', '+offenen +"Tag +der"'), 'a phrase of short words is never found');
    }

    public function testWithoutStatisticsEveryWordCountsTheSame(): void
    {
        $search = new FullTextSearch();

        self::assertGreaterThan(0.0, $search->relevance(self::ROWS[7], '+schule'));
        self::assertGreaterThan($search->relevance(self::ROWS[8], '+schule'), $search->relevance(self::ROWS[2], '+schule'), 'shorter text, same word');
        self::assertSame(0.0, $search->relevance(self::ROWS[1], '+schule'));
        self::assertSame(0.0, $search->relevance('', '+schule'));
        self::assertSame(0.0, $search->relevance(self::ROWS[7], '+der'));
        self::assertSame(0.0, $search->relevance(self::ROWS[7], '+schule', '{"rows":"x"}') - $search->relevance(self::ROWS[7], '+schule'), 'unreadable statistics are ignored');
    }

    public function testFoldingComparesLikeTheGeneralCiCollation(): void
    {
        self::assertSame('uber strase munchen', FullTextSearch::fold('Über STRAßE München'));
        self::assertSame('cafe naive', FullTextSearch::fold('Café Naïve'));
        self::assertSame('plain ascii 123', FullTextSearch::fold('Plain ASCII 123'));
        self::assertSame('', FullTextSearch::fold(''));
        self::assertSame('ab?cd', FullTextSearch::fold("ab\xFFcd"), 'invalid UTF-8 does not break the search');
    }
}
