<?php

declare(strict_types=1);

namespace VmEngine\FileManager\Support;

/**
 * Adds or updates `'permissions' => [...]` in one disk of a config/filesystems.php source.
 * Returns null when the disk can't be found, so the caller can print the block instead.
 */
final class FilesystemsConfigPatcher
{
    public static function patch(string $source, string $disk, int $dirMode, int $fileMode): ?string
    {
        $disks = self::findArray($source, "/'disks'\\s*=>\\s*\\[/");

        if ($disks === null) {
            return null;
        }

        $region = substr($source, $disks['open'], $disks['close'] - $disks['open'] + 1);
        $entry = self::findArray($region, "/^([ \\t]*)'".preg_quote($disk, '/')."'\\s*=>\\s*\\[/m");

        if ($entry === null) {
            return null;
        }

        $open = $disks['open'] + $entry['open'];
        $close = $disks['open'] + $entry['close'];
        $block = self::render($dirMode, $fileMode, $entry['indent'].'    ');
        $body = substr($source, $open, $close - $open + 1);

        if (preg_match("/^[ \\t]*'permissions'\\s*=>\\s*\\[/m", $body, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $open + $match[0][1];
            $end = self::closing($source, $start + strlen($match[0][0]) - 1);

            if ($end === null) {
                return null;
            }

            $end++;
            $end += (($source[$end] ?? '') === ',') ? 1 : 0;
            $end += (($source[$end] ?? '') === "\n") ? 1 : 0;

            return substr($source, 0, $start).$block."\n".substr($source, $end);
        }

        // ponytail: assumes the disk's closing bracket is on its own line (Laravel's stock layout)
        $lineStart = (int) strrpos(substr($source, 0, $close), "\n") + 1;

        return substr($source, 0, $lineStart).$block."\n".substr($source, $lineStart);
    }

    /**
     * The block as it goes into the file; private modes drop "other" access.
     */
    public static function render(int $dirMode, int $fileMode, string $indent = ''): string
    {
        $octal = static fn (int $mode): string => sprintf('0%o', $mode);

        return $indent."'permissions' => [\n"
            .$indent."    'dir' => ['public' => ".$octal($dirMode).", 'private' => ".$octal($dirMode & 0770)."],\n"
            .$indent."    'file' => ['public' => ".$octal($fileMode).", 'private' => ".$octal($fileMode & 0660)."],\n"
            .$indent.'],';
    }

    /**
     * @return array{open: int, close: int, indent: string}|null
     */
    private static function findArray(string $text, string $pattern): ?array
    {
        if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $open = $match[0][1] + strlen($match[0][0]) - 1;
        $close = self::closing($text, $open);

        return $close === null ? null : ['open' => $open, 'close' => $close, 'indent' => $match[1][0] ?? ''];
    }

    /**
     * The position of the "]" matching the "[" at $open, skipping strings and comments.
     */
    private static function closing(string $text, int $open): ?int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($text);

        for ($i = $open; $i < $length; $i++) {
            $char = $text[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '/' && ($text[$i + 1] ?? '') === '*') {
                $i = (int) strpos($text, '*/', $i + 2) + 1;
            } elseif (($char === '/' && ($text[$i + 1] ?? '') === '/') || $char === '#') {
                $i = (int) strpos($text, "\n", $i);
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '[') {
                $depth++;
            } elseif ($char === ']' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }
}
