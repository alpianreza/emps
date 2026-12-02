<?php

namespace App\Modules\Kpi\Services;

use InvalidArgumentException;

/**
 * Safe, deterministic, zero-eval() recursive-descent arithmetic formula evaluator using BCMath.
 * Only whitelisted operators (+, -, *, /, parentheses), whitelisted functions (min, max, clamp, abs, round),
 * numeric literals, and explicitly bound variable names are permitted.
 */
class KpiSafeFormulaEvaluator
{
    private const ALLOWED_FUNCTIONS = ['min', 'max', 'clamp', 'abs', 'round'];

    private const SCALE = 8;

    /** @var list<array{type: string, value: string}> */
    private array $tokens = [];

    private int $pos = 0;

    /** @var array<string, string> */
    private array $variables = [];

    /**
     * Evaluate a whitelisted arithmetic formula expression using BCMath precision.
     *
     * @param  array<string, string|int|float>  $variables
     */
    public function evaluate(string $expression, array $variables = []): string
    {
        $this->tokens = $this->tokenize($expression);
        $this->pos = 0;
        $this->variables = [];

        foreach ($variables as $key => $val) {
            if (! is_numeric($val)) {
                throw new InvalidArgumentException("Nilai variabel formula '{$key}' harus berupa angka.");
            }
            $this->variables[$key] = $this->normalizeNumber((string) $val);
        }

        if ($this->tokens === []) {
            throw new InvalidArgumentException('Ekspresi formula tidak boleh kosong.');
        }

        $result = $this->parseExpression();

        if ($this->pos < count($this->tokens)) {
            $unexpected = $this->tokens[$this->pos]['value'];
            throw new InvalidArgumentException("Token formula tidak terduga: '{$unexpected}'.");
        }

        return $result;
    }

    /**
     * Validate that an expression contains ONLY whitelisted tokens and valid syntax.
     *
     * @param  list<string>|null  $allowedVariables
     */
    public function validateSyntax(string $expression, ?array $allowedVariables = null): void
    {
        $tokens = $this->tokenize($expression);
        if ($tokens === []) {
            throw new InvalidArgumentException('Ekspresi formula tidak boleh kosong.');
        }

        $dummyVars = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]['type'] === 'ident') {
                $name = $tokens[$i]['value'];
                $nextIsParen = isset($tokens[$i + 1]) && $tokens[$i + 1]['type'] === 'lparen';

                if ($nextIsParen) {
                    if (! in_array(strtolower($name), self::ALLOWED_FUNCTIONS, true)) {
                        throw new InvalidArgumentException("Fungsi formula '{$name}' tidak diizinkan (di luar whitelist).");
                    }
                } else {
                    if ($allowedVariables !== null && ! in_array($name, $allowedVariables, true)) {
                        throw new InvalidArgumentException("Variabel formula '{$name}' tidak termasuk dalam daftar variabel yang diizinkan.");
                    }
                    $dummyVars[$name] = '10';
                }
            }
        }

        // Dry-run parse to prove grammatical validity
        $this->evaluate($expression, $dummyVars);
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $expression): array
    {
        $tokens = [];
        $len = strlen($expression);
        $i = 0;

        while ($i < $len) {
            $ch = $expression[$i];

            if (ctype_space($ch)) {
                $i++;

                continue;
            }

            if (ctype_digit($ch) || ($ch === '.' && $i + 1 < $len && ctype_digit($expression[$i + 1]))) {
                $start = $i;
                $dotSeen = false;
                while ($i < $len && (ctype_digit($expression[$i]) || ($expression[$i] === '.' && ! $dotSeen))) {
                    if ($expression[$i] === '.') {
                        $dotSeen = true;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'number', 'value' => substr($expression, $start, $i - $start)];

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                while ($i < $len && (ctype_alnum($expression[$i]) || $expression[$i] === '_')) {
                    $i++;
                }
                $tokens[] = ['type' => 'ident', 'value' => substr($expression, $start, $i - $start)];

                continue;
            }

            $singleMap = [
                '+' => 'plus',
                '-' => 'minus',
                '*' => 'mul',
                '/' => 'div',
                '(' => 'lparen',
                ')' => 'rparen',
                ',' => 'comma',
            ];

            if (isset($singleMap[$ch])) {
                $tokens[] = ['type' => $singleMap[$ch], 'value' => $ch];
                $i++;

                continue;
            }

            throw new InvalidArgumentException("Karakter tidak diizinkan pada formula: '{$ch}'.");
        }

        return $tokens;
    }

    private function parseExpression(): string
    {
        $left = $this->parseTerm();

        while ($this->match('plus') || $this->match('minus')) {
            $op = $this->tokens[$this->pos - 1]['type'];
            $right = $this->parseTerm();
            $left = $op === 'plus'
                ? bcadd($left, $right, self::SCALE)
                : bcsub($left, $right, self::SCALE);
        }

        return $left;
    }

    private function parseTerm(): string
    {
        $left = $this->parseUnary();

        while ($this->match('mul') || $this->match('div')) {
            $op = $this->tokens[$this->pos - 1]['type'];
            $right = $this->parseUnary();

            if ($op === 'mul') {
                $left = bcmul($left, $right, self::SCALE);
            } else {
                if (bccomp($right, '0', self::SCALE) === 0) {
                    $left = '0.00000000';
                } else {
                    $left = bcdiv($left, $right, self::SCALE);
                }
            }
        }

        return $left;
    }

    private function parseUnary(): string
    {
        if ($this->match('plus')) {
            return $this->parseUnary();
        }
        if ($this->match('minus')) {
            return bcmul('-1', $this->parseUnary(), self::SCALE);
        }

        return $this->parsePrimary();
    }

    private function parsePrimary(): string
    {
        if ($this->pos >= count($this->tokens)) {
            throw new InvalidArgumentException('Ekspresi formula tidak lengkap.');
        }

        $token = $this->tokens[$this->pos];

        if ($token['type'] === 'number') {
            $this->pos++;

            return $this->normalizeNumber($token['value']);
        }

        if ($token['type'] === 'ident') {
            $this->pos++;
            $name = $token['value'];

            if ($this->match('lparen')) {
                return $this->parseFunctionCall(strtolower($name));
            }

            if (! array_key_exists($name, $this->variables)) {
                throw new InvalidArgumentException("Variabel formula '{$name}' tidak terdefinisi pada konteks evaluasi.");
            }

            return $this->variables[$name];
        }

        if ($this->match('lparen')) {
            $value = $this->parseExpression();
            if (! $this->match('rparen')) {
                throw new InvalidArgumentException("Kurung tutup ')' tidak ditemukan pada formula.");
            }

            return $value;
        }

        throw new InvalidArgumentException("Token formula tidak valid: '{$token['value']}'.");
    }

    private function parseFunctionCall(string $fn): string
    {
        if (! in_array($fn, self::ALLOWED_FUNCTIONS, true)) {
            throw new InvalidArgumentException("Fungsi formula '{$fn}' tidak diizinkan (di luar whitelist).");
        }

        $args = [];
        if (! $this->check('rparen')) {
            do {
                $args[] = $this->parseExpression();
            } while ($this->match('comma'));
        }

        if (! $this->match('rparen')) {
            throw new InvalidArgumentException("Kurung tutup ')' fungsi '{$fn}' tidak ditemukan.");
        }

        return match ($fn) {
            'min' => $this->fnMin($args),
            'max' => $this->fnMax($args),
            'clamp' => $this->fnClamp($args),
            'abs' => $this->fnAbs($args),
            'round' => $this->fnRound($args),
        };
    }

    /** @param list<string> $args */
    private function fnMin(array $args): string
    {
        if (count($args) < 2) {
            throw new InvalidArgumentException('Fungsi min() memerlukan minimal 2 argumen.');
        }
        $best = $args[0];
        foreach ($args as $val) {
            if (bccomp($val, $best, self::SCALE) < 0) {
                $best = $val;
            }
        }

        return $best;
    }

    /** @param list<string> $args */
    private function fnMax(array $args): string
    {
        if (count($args) < 2) {
            throw new InvalidArgumentException('Fungsi max() memerlukan minimal 2 argumen.');
        }
        $best = $args[0];
        foreach ($args as $val) {
            if (bccomp($val, $best, self::SCALE) > 0) {
                $best = $val;
            }
        }

        return $best;
    }

    /** @param list<string> $args */
    private function fnClamp(array $args): string
    {
        if (count($args) !== 3) {
            throw new InvalidArgumentException('Fungsi clamp(val, min, max) memerlukan tepat 3 argumen.');
        }
        [$val, $min, $max] = $args;
        if (bccomp($val, $min, self::SCALE) < 0) {
            return $min;
        }
        if (bccomp($val, $max, self::SCALE) > 0) {
            return $max;
        }

        return $val;
    }

    /** @param list<string> $args */
    private function fnAbs(array $args): string
    {
        if (count($args) !== 1) {
            throw new InvalidArgumentException('Fungsi abs() memerlukan tepat 1 argumen.');
        }

        return ltrim($args[0], '-');
    }

    /** @param list<string> $args */
    private function fnRound(array $args): string
    {
        if (count($args) < 1 || count($args) > 2) {
            throw new InvalidArgumentException('Fungsi round(val, precision?) memerlukan 1 atau 2 argumen.');
        }
        $val = $args[0];
        $precision = isset($args[1]) ? max(0, min(6, (int) $args[1])) : 2;
        $sign = str_starts_with($val, '-') ? -1 : 1;
        $abs = ltrim($val, '-');
        $half = '0.'.str_repeat('0', $precision).'5';
        $rounded = bcadd($abs, $half, $precision);

        return ($sign < 0 && bccomp($rounded, '0', $precision) !== 0) ? '-'.$rounded : $rounded;
    }

    private function match(string $type): bool
    {
        if ($this->check($type)) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function check(string $type): bool
    {
        return $this->pos < count($this->tokens) && $this->tokens[$this->pos]['type'] === $type;
    }

    private function normalizeNumber(string $value): string
    {
        $trimmed = trim($value);
        if (str_contains(strtolower($trimmed), 'e')) {
            return number_format((float) $trimmed, self::SCALE, '.', '');
        }

        return $trimmed;
    }
}
