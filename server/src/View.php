<?php

declare(strict_types=1);

namespace Chronik;

final class View
{
    public static function render(string $name, array $data = []): void
    {
        $content = self::fragment($name, $data);
        $title = $data['title'] ?? 'Chronik';
        extract(self::helpers(), EXTR_SKIP);
        require __DIR__ . '/views/layout.php';
    }

    public static function fragment(string $name, array $data = []): string
    {
        extract($data + self::helpers(), EXTR_SKIP);
        ob_start();
        require __DIR__ . '/views/' . $name . '.php';
        return (string) ob_get_clean();
    }

    private static function helpers(): array
    {
        return [
            'e' => static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'),
            // The version in the address lets a new file reach browsers at once.
            'asset' => static function (string $path): string {
                $file = dirname(__DIR__) . '/public/assets/' . $path;
                return '/assets/' . $path . '?v=' . (is_file($file) ? filemtime($file) : 0);
            },
        ];
    }
}
