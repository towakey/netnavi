<?php

declare(strict_types=1);

namespace App\Tools;

/**
 * 数式を安全に評価する計算機。evalは使わず再帰下降パーサで評価する。
 * 対応: 四則・剰余・累乗・括弧・単項マイナス・関数(sqrt,abs,round,floor,ceil)・定数(pi,e)
 */
final class CalculatorTool implements ToolInterface
{
    public function key(): string
    {
        return 'calculator';
    }

    public function name(): string
    {
        return '計算機';
    }

    public function description(): string
    {
        return '数式を正確に計算します。四則演算・剰余(%)・累乗(^)・括弧・sqrt/abs/round/floor/ceil関数・定数pi/eが使えます。'
            . '計算が必要な場合は暗算せず必ずこのツールを使ってください。例: (100+250)*1.1、2^10、sqrt(2)';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'expression' => ['type' => 'string', 'description' => '計算式（例: (100+250)*1.1）', 'maxLength' => 500],
            ],
            'required' => ['expression'],
        ];
    }

    public function permissionLevel(): string
    {
        return 'safe';
    }

    public function dangerous(): bool
    {
        return false;
    }

    public function execute(array $input, int $userId): array
    {
        $expression = trim((string)($input['expression'] ?? ''));
        if ($expression === '') {
            throw new \InvalidArgumentException('expressionは必須です。');
        }

        $parser = new ExpressionParser($expression);
        $result = $parser->parse();

        return [
            'expression' => $expression,
            'result' => $result,
            'formatted' => self::formatNumber($result),
        ];
    }

    private static function formatNumber(float $value): string
    {
        if (!is_finite($value)) {
            return (string)$value;
        }
        if (floor($value) === $value && abs($value) < 1e15) {
            return number_format($value, 0, '.', '');
        }

        return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
    }
}

/** @internal 再帰下降パーサ。evalを避けるための専用実装 */
final class ExpressionParser
{
    private int $pos = 0;
    private readonly int $len;

    public function __construct(private readonly string $input)
    {
        $this->len = strlen($input);
    }

    public function parse(): float
    {
        $value = $this->expr();
        $this->skipSpaces();
        if ($this->pos < $this->len) {
            throw new \InvalidArgumentException('式の途中に解釈できない文字があります: ' . substr($this->input, $this->pos));
        }
        if (!is_finite($value)) {
            throw new \InvalidArgumentException('計算結果が発散しました。');
        }

        return $value;
    }

    private function expr(): float
    {
        $value = $this->term();
        while (true) {
            $this->skipSpaces();
            if ($this->consume('+')) {
                $value += $this->term();
            } elseif ($this->consume('-')) {
                $value -= $this->term();
            } else {
                return $value;
            }
        }
    }

    private function term(): float
    {
        $value = $this->factor();
        while (true) {
            $this->skipSpaces();
            if ($this->consume('*')) {
                $value *= $this->factor();
            } elseif ($this->consume('/')) {
                $divisor = $this->factor();
                if ($divisor == 0.0) {
                    throw new \InvalidArgumentException('0で割ることはできません。');
                }
                $value /= $divisor;
            } elseif ($this->consume('%')) {
                $divisor = $this->factor();
                if ($divisor == 0.0) {
                    throw new \InvalidArgumentException('0で割ることはできません。');
                }
                $value = fmod($value, $divisor);
            } else {
                return $value;
            }
        }
    }

    private function factor(): float
    {
        $base = $this->base();
        $this->skipSpaces();
        if ($this->consume('^')) {
            // 累乗は右結合
            $exponent = $this->factor();

            return $base ** $exponent;
        }

        return $base;
    }

    private function base(): float
    {
        $this->skipSpaces();
        if ($this->consume('-')) {
            return -$this->factor();
        }
        if ($this->consume('+')) {
            return $this->factor();
        }
        if ($this->consume('(')) {
            $value = $this->expr();
            $this->skipSpaces();
            if (!$this->consume(')')) {
                throw new \InvalidArgumentException('括弧が閉じられていません。');
            }

            return $value;
        }
        if ($this->consume('pi')) {
            return M_PI;
        }
        if ($this->consume('e') && !$this->alphaAhead()) {
            return M_E;
        }

        foreach (['sqrt', 'abs', 'round', 'floor', 'ceil'] as $fn) {
            if ($this->consume($fn)) {
                $this->skipSpaces();
                if (!$this->consume('(')) {
                    throw new \InvalidArgumentException($fn . 'の後には括弧が必要です。');
                }
                $arg = $this->expr();
                $this->skipSpaces();
                if (!$this->consume(')')) {
                    throw new \InvalidArgumentException('括弧が閉じられていません。');
                }

                return match ($fn) {
                    'sqrt' => $arg < 0 ? throw new \InvalidArgumentException('負の数の平方根は計算できません。') : sqrt($arg),
                    'abs' => abs($arg),
                    'round' => round($arg),
                    'floor' => floor($arg),
                    'ceil' => ceil($arg),
                };
            }
        }

        return $this->number();
    }

    private function number(): float
    {
        $this->skipSpaces();
        if (!preg_match('/\G(\d+(?:\.\d+)?|\.\d+)(?:[eE]([+-]?\d+))?/', $this->input, $m, 0, $this->pos)) {
            $at = $this->pos < $this->len ? substr($this->input, $this->pos, 10) : '末尾';
            throw new \InvalidArgumentException('数値が必要です: ' . $at);
        }
        $this->pos += strlen($m[0]);

        return (float)$m[0];
    }

    private function consume(string $token): bool
    {
        if (substr($this->input, $this->pos, strlen($token)) === $token) {
            $this->pos += strlen($token);

            return true;
        }

        return false;
    }

    private function alphaAhead(): bool
    {
        return $this->pos < $this->len && ctype_alpha($this->input[$this->pos]);
    }

    private function skipSpaces(): void
    {
        while ($this->pos < $this->len && ctype_space($this->input[$this->pos])) {
            $this->pos++;
        }
    }
}
