<?php

declare(strict_types=1);

namespace App\Services;

final class ThemeService
{
    public const COLOR_KEYS = ['bg', 'panel', 'text', 'cyan', 'blue'];

    public const PRESETS = [
        'cyber' => [
            'label' => 'Cyber Blue',
            'colors' => ['bg' => '#07111f', 'panel' => '#09192b', 'text' => '#e8f7ff', 'cyan' => '#40dcff', 'blue' => '#2878ff'],
        ],
        'violet' => [
            'label' => 'Violet',
            'colors' => ['bg' => '#140b24', 'panel' => '#211137', 'text' => '#f4edff', 'cyan' => '#b87cff', 'blue' => '#7c5cff'],
        ],
        'forest' => [
            'label' => 'Forest',
            'colors' => ['bg' => '#071a13', 'panel' => '#0c2a20', 'text' => '#eafff5', 'cyan' => '#46ffb0', 'blue' => '#2fbf71'],
        ],
        'amber' => [
            'label' => 'Amber',
            'colors' => ['bg' => '#1d1307', 'panel' => '#2b1d0b', 'text' => '#fff7e8', 'cyan' => '#ffd166', 'blue' => '#ff9f43'],
        ],
        'rose' => [
            'label' => 'Rose',
            'colors' => ['bg' => '#1d0912', 'panel' => '#2b1020', 'text' => '#fff0f6', 'cyan' => '#ff6ba9', 'blue' => '#b86bff'],
        ],
    ];

    public const COLOR_LABELS = [
        'bg' => '背景',
        'panel' => 'パネル',
        'text' => '文字',
        'cyan' => 'メインアクセント',
        'blue' => 'サブアクセント',
    ];

    public function defaults(): array
    {
        return ['preset' => 'cyber', 'colors' => self::PRESETS['cyber']['colors']];
    }

    public function forUser(?array $user): array
    {
        $raw = (string)($user['theme_settings_json'] ?? '');
        if ($raw === '') {
            return $this->defaults();
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['colors']) || !is_array($decoded['colors'])) {
            return $this->defaults();
        }
        $colors = $this->validColors($decoded['colors']);
        if ($colors === null) {
            return $this->defaults();
        }

        return ['preset' => $this->detectPreset($colors), 'colors' => $colors];
    }

    public function validateInput(array $input): array
    {
        $preset = (string)($input['preset'] ?? 'custom');
        if ($preset !== 'custom' && isset(self::PRESETS[$preset])) {
            return ['preset' => $preset, 'colors' => self::PRESETS[$preset]['colors']];
        }
        if ($preset !== 'custom') {
            throw new \InvalidArgumentException('不明なテーマプリセットです。');
        }

        $colors = $this->validColors(is_array($input['colors'] ?? null) ? $input['colors'] : []);
        if ($colors === null) {
            throw new \InvalidArgumentException('テーマ色は6桁のカラーコードで指定してください。');
        }

        return ['preset' => $this->detectPreset($colors), 'colors' => $colors];
    }

    public function encode(array $theme): string
    {
        return (string)json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function cssForUser(?array $user): string
    {
        return $this->renderCss($this->forUser($user));
    }

    public function renderCss(array $theme): string
    {
        $colors = $theme['colors'];
        $isCyber = $colors === self::PRESETS['cyber']['colors'];
        $bgDeep = $isCyber ? '#030914' : self::mixHex($colors['bg'], '#000000', 0.45);
        $muted = $isCyber ? '#86a8bd' : self::mixHex($colors['text'], $colors['bg'], 0.58);
        $panelStrong = $isCyber ? '#0b223a' : self::mixHex($colors['panel'], $colors['text'], 0.08);
        $green = '#46ffb0';
        $yellow = '#ffd166';
        $red = '#ff5c7a';

        $colorScheme = self::brightness($colors['bg']) > 0.55 ? 'light' : 'dark';

        return ":root{\n"
            . 'color-scheme:' . $colorScheme . ';'
            . '--bg:' . $colors['bg'] . ';'
            . '--bg-rgb:' . self::rgbList($colors['bg']) . ';'
            . '--bg-deep:' . $bgDeep . ';'
            . '--bg-deep-rgb:' . self::rgbList($bgDeep) . ';'
            . '--panel-rgb:' . self::rgbList($colors['panel']) . ';'
            . '--panel:rgba(var(--panel-rgb),0.88);'
            . '--panel-strong-rgb:' . self::rgbList($panelStrong) . ';'
            . '--panel-strong:rgba(var(--panel-strong-rgb),0.96);'
            . '--text:' . $colors['text'] . ';'
            . '--muted:' . $muted . ';'
            . '--cyan:' . $colors['cyan'] . ';'
            . '--cyan-rgb:' . self::rgbList($colors['cyan']) . ';'
            . '--blue:' . $colors['blue'] . ';'
            . '--blue-rgb:' . self::rgbList($colors['blue']) . ';'
            . '--green:' . $green . ';'
            . '--green-rgb:' . self::rgbList($green) . ';'
            . '--yellow:' . $yellow . ';'
            . '--red:' . $red . ';'
            . '--line:rgba(var(--cyan-rgb),0.25);'
            . '--line-strong:rgba(var(--cyan-rgb),0.62);'
            . "\n}\n";
    }

    private function validColors(array $input): ?array
    {
        $colors = [];
        foreach (self::COLOR_KEYS as $key) {
            $value = self::normalizeHex((string)($input[$key] ?? ''));
            if ($value === null) {
                return null;
            }
            $colors[$key] = $value;
        }

        return $colors;
    }

    private function detectPreset(array $colors): string
    {
        foreach (self::PRESETS as $key => $preset) {
            if ($preset['colors'] === $colors) {
                return $key;
            }
        }

        return 'custom';
    }

    private static function normalizeHex(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/\A#?[0-9a-fA-F]{6}\z/', $value) !== 1) {
            return null;
        }

        return '#' . strtolower(ltrim($value, '#'));
    }

    private static function rgbList(string $hex): string
    {
        return implode(',', self::rgb($hex));
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        return [
            hexdec(substr($hex, 1, 2)),
            hexdec(substr($hex, 3, 2)),
            hexdec(substr($hex, 5, 2)),
        ];
    }

    private static function brightness(string $hex): float
    {
        [$r, $g, $b] = self::rgb($hex);
        return ($r * 299 + $g * 587 + $b * 114) / 255000;
    }

    private static function mixHex(string $a, string $b, float $weightA): string
    {
        $ca = self::rgb($a);
        $cb = self::rgb($b);
        $out = [];
        for ($i = 0; $i < 3; $i++) {
            $out[] = (int)round($ca[$i] * $weightA + $cb[$i] * (1 - $weightA));
        }

        return sprintf('#%02x%02x%02x', $out[0], $out[1], $out[2]);
    }
}
