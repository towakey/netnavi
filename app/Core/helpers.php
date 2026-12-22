<?php

declare(strict_types=1);

use App\Core\Csrf;

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function csrf_token(): string
{
    return Csrf::token();
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(Csrf::token()) . '">';
}

function set_flash(string $message, string $type = 'success'): void
{
    $_SESSION['_flash'] = ['message' => $message, 'type' => $type];
}

function get_flash(): ?array
{
    $flash = $_SESSION['_flash'] ?? null;
    unset($_SESSION['_flash']);
    return is_array($flash) ? $flash : null;
}

function wants_json(): bool
{
    return str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_flash_response(array $extra = []): never
{
    $flash = get_flash() ?? ['message' => '処理が完了しました。', 'type' => 'success'];
    $type = (string)($flash['type'] ?? 'success');
    json_response(array_merge([
        'ok' => $type !== 'error',
        'type' => $type,
        'message' => (string)($flash['message'] ?? ''),
    ], $extra), $type === 'error' ? 400 : 200);
}

function str_limit(string $value, int $length): string
{
    if (mb_strlen($value) <= $length) {
        return $value;
    }

    return mb_substr($value, 0, $length - 1) . '…';
}
/** 2つのテキストの行差分を+LCSで返す。更新確認用の簡易実装。 */
function simple_line_diff(string $before, string $after, int $maxOutput = 120): array
{
    $a = preg_split('/?
/', rtrim($before, "
")) ?: [];
    $b = preg_split('/?
/', rtrim($after, "
")) ?: [];
    if ($a === $b) {
        return [];
    }

    $n = count($a);
    $m = count($b);
    // 大きすぎる場合は差分計算を諦める（メモリ保護）
    if ($n * $m > 400000) {
        return ['... 差分が大きすぎるため省略（本文を直接確認してください）'];
    }

    // LCSテーブル
    $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $lcs[$i][$j] = $a[$i] === $b[$j]
                ? $lcs[$i + 1][$j + 1] + 1
                : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
        }
    }

    $out = [];
    $i = 0;
    $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) {
            $i++;
            $j++;
        } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
            $out[] = '- ' . $a[$i++];
        } else {
            $out[] = '+ ' . $b[$j++];
        }
        if (count($out) >= $maxOutput) {
            return array_merge($out, ['... 省略']);
        }
    }
    while ($i < $n && count($out) < $maxOutput) {
        $out[] = '- ' . $a[$i++];
    }
    while ($j < $m && count($out) < $maxOutput) {
        $out[] = '+ ' . $b[$j++];
    }
    if (count($out) >= $maxOutput) {
        $out[] = '... 省略';
    }

    return $out;
}
