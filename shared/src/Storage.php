<?php
declare(strict_types=1);

namespace App;

/**
 * Storage abstraction keeping local filesystem default while allowing alternate drivers (#23).
 */
final class Storage
{
    public static function driver(): string
    {
        return strtolower((string)Env::get('STORAGE_DRIVER', 'local')) ?: 'local';
    }

    public static function privateRoot(): string
    {
        $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__);
        return $base . '/storage';
    }

    private const ALLOWED_EXTS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'csv', 'docx'];
    private const MAX_BYTES = 15728640; // 15 MB

    public static function putPrivate(string $subdir, string $tmpFile, string $filename): ?string
    {
        if (!is_file($tmpFile) || filesize($tmpFile) > self::MAX_BYTES) {
            return null;
        }
        $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTS, true)) {
            return null;
        }
        $safeSub = trim(preg_replace('/[^a-zA-Z0-9_\-\/]/', '', $subdir), '/');
        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($filename));
        $dir = self::privateRoot() . '/' . $safeSub;
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $dest = $dir . '/' . $safeName;
        $ok = is_uploaded_file($tmpFile) ? move_uploaded_file($tmpFile, $dest) : @rename($tmpFile, $dest);
        if (!$ok) return null;
        @chmod($dest, 0640);
        return $safeSub . '/' . $safeName;
    }

    public static function resolvePrivate(string $relativePath): ?string
    {
        if (str_contains($relativePath, "\0")) return null;
        $decoded = rawurldecode($relativePath);
        if (str_contains($decoded, '..')) return null;

        $root = realpath(self::privateRoot());
        $target = realpath(self::privateRoot() . '/' . ltrim($relativePath, '/\\'));
        if (!$root || !$target || !str_starts_with($target, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return is_file($target) ? $target : null;
    }
}
