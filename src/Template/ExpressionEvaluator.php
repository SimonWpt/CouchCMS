<?php

declare(strict_types=1);

namespace CouchCMS\Template;

use InvalidArgumentException;
use NoDiscard;

/**
 * Safe AST tokenizer and recursive-descent evaluator replacing PHP eval().
 */
final class ExpressionEvaluator
{
    private const array WORD_OPERATORS = [
        'lt' => '<',
        'gt' => '>',
        'le' => '<=',
        'ge' => '>=',
        'eq' => '==',
        'ne' => '!=',
    ];

    /** @var list<array{type: string, value: mixed}> */
    private array $tokens = [];

    private int $cursor = 0;

    /**
     * @param array<string, mixed> $context
     */
    #[NoDiscard]
    public function evaluate(string $expression, array $context = []): mixed
    {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            return false;
        }

        $this->tokens = $this->tokenize($trimmed, $context);
        $this->cursor = 0;

        $result = $this->parseLogicalOr();
        if ($this->currentToken()['type'] !== 'EOF') {
            throw new InvalidArgumentException('Unexpected trailing token in expression.');
        }

        return $result;
    }

    /**
     * Evaluates CouchCMS KParser condition attribute lists safely without eval().
     *
     * @param array<int, array<string, mixed>> $attributes
     * @param callable(string): mixed $varResolver
     * @param ?callable(mixed): mixed $specialResolver
     */
    #[NoDiscard]
    public function evaluateConditionAttributes(
        array $attributes,
        callable $varResolver,
        ?callable $specialResolver = null,
    ): bool {
        if ($attributes === []) {
            return false;
        }

        $tokens = [];

        foreach ($attributes as $attr) {
            if (isset($attr['name']) && is_string($attr['name'])) {
                $tokens[] = ['type' => 'LITERAL', 'value' => $this->normalizeLegacyScalar($varResolver($attr['name']))];
            }

            if (isset($attr['op']) && is_string($attr['op'])) {
                $op = $attr['op'];
                if ($op === '=') {
                    $op = '==';
                } elseif (isset(self::WORD_OPERATORS[$op])) {
                    $op = self::WORD_OPERATORS[$op];
                }

                $tokenType = match ($op) {
                    '(' => 'LPAREN',
                    ')' => 'RPAREN',
                    '&&', '||' => 'LOGIC',
                    '==', '!=', '<', '<=', '>', '>=' => 'CMP',
                    default => throw new InvalidArgumentException('Unknown condition operator: ' . $op),
                };

                $tokens[] = ['type' => $tokenType, 'value' => $op];
            }

            if (array_key_exists('value', $attr)) {
                $valueType = $attr['value_type'] ?? 'literal';
                $rawValue = $attr['value'];

                $resolved = match ($valueType) {
                    2, 'variable' => $varResolver(is_string($rawValue) ? $rawValue : ''),
                    3, 'special' => $specialResolver !== null ? $specialResolver($rawValue) : '',
                    default => $rawValue,
                };

                $tokens[] = ['type' => 'LITERAL', 'value' => $this->normalizeLegacyScalar($resolved)];
            }
        }

        $tokens[] = ['type' => 'EOF', 'value' => null];

        $this->tokens = $tokens;
        $this->cursor = 0;

        $result = $this->parseLogicalOr();
        if ($this->currentToken()['type'] !== 'EOF') {
            throw new InvalidArgumentException('Malformed condition attributes.');
        }

        return (bool) $result;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<array{type: string, value: mixed}>
     */
    private function tokenize(string $expr, array $context): array
    {
        $tokens = [];
        $len = strlen($expr);
        $i = 0;

        while ($i < $len) {
            $ch = $expr[$i];

            if (ctype_space($ch)) {
                ++$i;
                continue;
            }

            if ($ch === '(') {
                $tokens[] = ['type' => 'LPAREN', 'value' => '('];
                ++$i;
                continue;
            }
            if ($ch === ')') {
                $tokens[] = ['type' => 'RPAREN', 'value' => ')'];
                ++$i;
                continue;
            }

            $three = substr($expr, $i, 3);
            if ($three === '===' || $three === '!==') {
                $tokens[] = ['type' => 'CMP', 'value' => $three];
                $i += 3;
                continue;
            }

            $two = substr($expr, $i, 2);
            if ($two === '&&' || $two === '||') {
                $tokens[] = ['type' => 'LOGIC', 'value' => $two];
                $i += 2;
                continue;
            }
            if (in_array($two, ['==', '!=', '<=', '>='], true)) {
                $tokens[] = ['type' => 'CMP', 'value' => $two];
                $i += 2;
                continue;
            }

            if ($ch === '<' || $ch === '>') {
                $tokens[] = ['type' => 'CMP', 'value' => $ch];
                ++$i;
                continue;
            }
            if ($ch === '!') {
                $tokens[] = ['type' => 'NOT', 'value' => '!'];
                ++$i;
                continue;
            }
            if (in_array($ch, ['+', '-', '*', '/', '%'], true)) {
                $tokens[] = ['type' => 'MATH', 'value' => $ch];
                ++$i;
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                ++$i;
                $buf = '';
                $closed = false;
                while ($i < $len) {
                    $c = $expr[$i];
                    if ($c === '\\' && $i + 1 < $len) {
                        $buf .= $expr[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($c === $quote) {
                        $closed = true;
                        ++$i;
                        break;
                    }
                    $buf .= $c;
                    ++$i;
                }
                if (!$closed) {
                    throw new InvalidArgumentException('Unterminated string literal in expression.');
                }
                $tokens[] = ['type' => 'LITERAL', 'value' => $buf];
                continue;
            }

            if (ctype_digit($ch) || ($ch === '.' && $i + 1 < $len && ctype_digit($expr[$i + 1]))) {
                $start = $i;
                $seenDot = false;
                while ($i < $len && (ctype_digit($expr[$i]) || ($expr[$i] === '.' && !$seenDot))) {
                    if ($expr[$i] === '.') {
                        $seenDot = true;
                    }
                    ++$i;
                }
                $numStr = substr($expr, $start, $i - $start);
                $tokens[] = ['type' => 'LITERAL', 'value' => $seenDot ? (float) $numStr : (int) $numStr];
                continue;
            }

            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                while ($i < $len && (ctype_alnum($expr[$i]) || $expr[$i] === '_' || $expr[$i] === '.')) {
                    ++$i;
                }
                // Disallow function calls such as system()
                $lookahead = $i;
                while ($lookahead < $len && ctype_space($expr[$lookahead])) {
                    ++$lookahead;
                }
                if ($lookahead < $len && $expr[$lookahead] === '(') {
                    throw new InvalidArgumentException('Function calls are not permitted inside expressions.');
                }

                $ident = substr($expr, $start, $i - $start);
                $lower = strtolower($ident);

                if (isset(self::WORD_OPERATORS[$lower])) {
                    $tokens[] = ['type' => 'CMP', 'value' => self::WORD_OPERATORS[$lower]];
                } elseif ($lower === 'true') {
                    $tokens[] = ['type' => 'LITERAL', 'value' => true];
                } elseif ($lower === 'false') {
                    $tokens[] = ['type' => 'LITERAL', 'value' => false];
                } elseif ($lower === 'null') {
                    $tokens[] = ['type' => 'LITERAL', 'value' => null];
                } else {
                    $tokens[] = ['type' => 'LITERAL', 'value' => $this->resolvePath($ident, $context)];
                }
                continue;
            }

            throw new InvalidArgumentException('Disallowed character in expression: ' . $ch);
        }

        $tokens[] = ['type' => 'EOF', 'value' => null];

        return $tokens;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolvePath(string $path, array $context): mixed
    {
        if (array_key_exists($path, $context)) {
            return $context[$path];
        }

        $parts = explode('.', $path);
        $current = $context;
        foreach ($parts as $part) {
            if (is_array($current) && array_key_exists($part, $current)) {
                $current = $current[$part];
            } else {
                return null;
            }
        }

        return $current;
    }

    /**
     * @return array{type: string, value: mixed}
     */
    private function currentToken(): array
    {
        return $this->tokens[$this->cursor] ?? ['type' => 'EOF', 'value' => null];
    }

    private function parseLogicalOr(): mixed
    {
        $left = $this->parseLogicalAnd();

        while ($this->currentToken()['type'] === 'LOGIC' && $this->currentToken()['value'] === '||') {
            ++$this->cursor;
            $right = $this->parseLogicalAnd();
            $left = (bool) $left || (bool) $right;
        }

        return $left;
    }

    private function parseLogicalAnd(): mixed
    {
        $left = $this->parseComparison();

        while ($this->currentToken()['type'] === 'LOGIC' && $this->currentToken()['value'] === '&&') {
            ++$this->cursor;
            $right = $this->parseComparison();
            $left = (bool) $left && (bool) $right;
        }

        return $left;
    }

    private function parseComparison(): mixed
    {
        $left = $this->parseAdditive();

        while ($this->currentToken()['type'] === 'CMP') {
            $tokVal = $this->currentToken()['value'];
            $op = is_string($tokVal) ? $tokVal : '';
            ++$this->cursor;
            $right = $this->parseAdditive();

            $left = match ($op) {
                '==' => $this->looseEquals($left, $right),
                '!=' => !$this->looseEquals($left, $right),
                '===' => $left === $right,
                '!==' => $left !== $right,
                '<' => $this->compareOrdered($left, $right) < 0,
                '<=' => $this->compareOrdered($left, $right) <= 0,
                '>' => $this->compareOrdered($left, $right) > 0,
                '>=' => $this->compareOrdered($left, $right) >= 0,
                default => false,
            };
        }

        return $left;
    }

    private function parseAdditive(): mixed
    {
        $left = $this->parseMultiplicative();

        while ($this->currentToken()['type'] === 'MATH' && in_array($this->currentToken()['value'], ['+', '-'], true)) {
            $op = (string) $this->currentToken()['value'];
            ++$this->cursor;
            $right = $this->parseMultiplicative();

            $lNum = is_numeric($left) ? $left + 0 : 0;
            $rNum = is_numeric($right) ? $right + 0 : 0;

            $left = $op === '+' ? ($lNum + $rNum) : ($lNum - $rNum);
        }

        return $left;
    }

    private function parseMultiplicative(): mixed
    {
        $left = $this->parseUnary();

        while ($this->currentToken()['type'] === 'MATH' && in_array($this->currentToken()['value'], ['*', '/', '%'], true)) {
            $op = (string) $this->currentToken()['value'];
            ++$this->cursor;
            $right = $this->parseUnary();

            $lNum = is_numeric($left) ? $left + 0 : 0;
            $rNum = is_numeric($right) ? $right + 0 : 0;

            if ($op === '*') {
                $left = $lNum * $rNum;
            } elseif ($op === '/') {
                if ((float) $rNum === 0.0) {
                    throw new InvalidArgumentException('Division by zero in expression.');
                }
                $left = $lNum / $rNum;
            } else {
                $rInt = (int) $rNum;
                if ($rInt === 0) {
                    throw new InvalidArgumentException('Modulo by zero in expression.');
                }
                $left = (int) $lNum % $rInt;
            }
        }

        return $left;
    }

    private function parseUnary(): mixed
    {
        $tok = $this->currentToken();
        if ($tok['type'] === 'NOT') {
            ++$this->cursor;

            return !(bool) $this->parseUnary();
        }
        if ($tok['type'] === 'MATH' && $tok['value'] === '-') {
            ++$this->cursor;
            $val = $this->parseUnary();

            return -(is_numeric($val) ? $val + 0 : 0);
        }

        return $this->parsePrimary();
    }

    private function parsePrimary(): mixed
    {
        $tok = $this->currentToken();

        if ($tok['type'] === 'LPAREN') {
            ++$this->cursor;
            $val = $this->parseLogicalOr();
            if ($this->currentToken()['type'] !== 'RPAREN') {
                throw new InvalidArgumentException('Unclosed parenthesis in expression.');
            }
            ++$this->cursor;

            return $val;
        }

        if ($tok['type'] === 'LITERAL') {
            ++$this->cursor;

            return $tok['value'];
        }

        throw new InvalidArgumentException('Expected value or parenthesis in expression.');
    }

    private function normalizeLegacyScalar(mixed $value): bool|int|float|string|null
    {
        if (is_bool($value) || is_int($value) || is_float($value) || is_string($value) || $value === null) {
            return $value;
        }

        return '';
    }

    private function looseEquals(mixed $left, mixed $right): bool
    {
        if (is_numeric($left) && is_numeric($right)) {
            // numeric equality across int/float (1 equals 1.0), hence the spaceship instead of ===
            return ($this->toNumber($left) <=> $this->toNumber($right)) === 0;
        }

        $lStr = is_bool($left) ? ($left ? '1' : '') : $this->asString($left);
        $rStr = is_bool($right) ? ($right ? '1' : '') : $this->asString($right);

        return $lStr === $rStr;
    }

    private function compareOrdered(mixed $left, mixed $right): int
    {
        if (is_numeric($left) && is_numeric($right)) {
            return $this->toNumber($left) <=> $this->toNumber($right);
        }

        return strcmp($this->asString($left), $this->asString($right));
    }

    /**
     * Integers stay integers (page ids, timestamps and other large values must not lose precision
     * by going through a float); everything else numeric becomes a float.
     *
     * @param int|float|numeric-string $value
     */
    private function toNumber(int|float|string $value): int|float
    {
        if (is_string($value)) {
            $asInt = filter_var(trim($value), FILTER_VALIDATE_INT);
            if ($asInt === false && preg_match('/^\s*([+-]?)0*(\d+)\s*$/', $value, $m) === 1) {
                $asInt = filter_var(($m[1] === '-' ? '-' : '') . $m[2], FILTER_VALIDATE_INT);
            }

            return $asInt !== false ? $asInt : (float) $value;
        }

        return $value;
    }

    private function asString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return '';
    }
}
