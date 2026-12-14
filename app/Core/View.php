<?php

declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function render(App $app, string $view, array $data = []): void
    {
        $viewFile = $app->root('app/Views/' . $view . '.php');
        if (!is_file($viewFile)) {
            throw new \RuntimeException("ビューが見つかりません: {$view}");
        }

        extract($data, EXTR_SKIP);
        ob_start();
        require $viewFile;
        $content = ob_get_clean();

        require $app->root('app/Views/layout.php');
    }
}
