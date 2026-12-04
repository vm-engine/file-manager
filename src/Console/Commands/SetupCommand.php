<?php

declare(strict_types=1);

namespace VmEngine\FileManager\Console\Commands;

use Illuminate\Console\Command;
use VmEngine\FileManager\Config\FmConfig;
use VmEngine\FileManager\Support\FilesystemsConfigPatcher;
use VmEngine\FileManager\Support\FolderAccessInspector;

/**
 * Creates the root folders, checks that the web user can use them, and writes the allowed
 * modes into config/filesystems.php. Run it after install and from your deploy script
 * (`--check` exits 1 when a folder is unusable and changes nothing).
 */
class SetupCommand extends Command
{
    protected $signature = 'filemanager:setup
        {--check : Only report; create and change nothing}
        {--fix : Also chmod existing folders to filemanager.permissions.dir}';

    protected $description = 'Create the file manager root folders, check the web user can use them, and set the disk permissions in config/filesystems.php';

    public function handle(FolderAccessInspector $inspector): int
    {
        $disk = FmConfig::getDisk();

        if (config("filesystems.disks.{$disk}.driver") !== 'local') {
            $this->components->info("Disk '{$disk}' is not a local disk; nothing to set up.");

            return self::SUCCESS;
        }

        $root = rtrim((string) config("filesystems.disks.{$disk}.root"), '/');
        $webUser = (string) config('filemanager.permissions.web_user', 'www-data');
        $dirMode = (int) config('filemanager.permissions.dir', 0775);
        $fileMode = (int) config('filemanager.permissions.file', 0664);
        $check = (bool) $this->option('check');
        $fix = (bool) $this->option('fix');

        $rows = [];
        $failed = false;

        foreach (FmConfig::getFolders() as $folder) {
            $relative = trim((string) ($folder['path'] ?? ''), '/');

            if ($relative === '' || in_array('..', explode('/', $relative), true)) {
                $rows[] = [$relative === '' ? '(empty)' : $relative, '-', '-', 'FAIL: invalid path'];
                $failed = true;

                continue;
            }

            [$row, $ok] = $this->handleFolder($inspector, $root, $relative, $webUser, $dirMode, $check, $fix);
            $rows[] = $row;
            $failed = $failed || ! $ok;
        }

        $this->table(['Folder', 'Mode', "{$webUser} access", 'Status'], $rows);
        $this->syncFilesystemsConfig($disk, $dirMode, $fileMode, $check);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Creates or fixes every level of the folder path, then validates it.
     *
     * @return array{0: list<string>, 1: bool}
     */
    private function handleFolder(FolderAccessInspector $inspector, string $root, string $relative, string $webUser, int $dirMode, bool $check, bool $fix): array
    {
        $paths = [];
        $current = $root;

        foreach (explode('/', $relative) as $segment) {
            $current .= '/'.$segment;
            $paths[] = $current;
        }

        $notes = [];

        foreach ($paths as $path) {
            if (! is_dir($path) && ! $check) {
                if (! @mkdir($path, $dirMode)) {
                    return [[$relative, '-', '-', 'FAIL: cannot create '.substr($path, strlen($root) + 1)], false];
                }

                // mkdir() honours the umask and, under a default ACL, resets the mask; chmod() sets it exactly.
                @chmod($path, $dirMode);
                $notes[] = 'created';
            } elseif ($fix && is_dir($path) && (fileperms($path) & 0777) !== $dirMode && @chmod($path, $dirMode)) {
                $notes[] = 'fixed';
            }
        }

        $last = array_key_last($paths);

        foreach ($paths as $index => $path) {
            $result = $inspector->inspect($path, $webUser);
            $needed = $index === $last ? ($result['read'] && $result['write'] && $result['traverse']) : $result['traverse'];

            if (! $needed) {
                $where = substr($path, strlen($root) + 1);

                return [[$relative, $this->modeText($result['mode']), $this->accessText($result), 'FAIL: '.($result['reason'] ?? 'no access').' on '.$where], false];
            }

        }

        // $paths is never empty, so the last $result is the folder itself.
        if ($result['mode'] !== $dirMode) {
            $notes[] = sprintf('mode %s, expected %s (run --fix)', $this->modeText($result['mode']), $this->modeText($dirMode));
        }

        return [[$relative, $this->modeText($result['mode']), $this->accessText($result), $notes === [] ? 'ok' : implode(', ', $notes)], true];
    }

    private function syncFilesystemsConfig(string $disk, int $dirMode, int $fileMode, bool $check): void
    {
        $path = config_path('filesystems.php');

        if (! is_file($path)) {
            $this->components->warn('config/filesystems.php not found; skipped.');

            return;
        }

        $source = (string) file_get_contents($path);
        $patched = FilesystemsConfigPatcher::patch($source, $disk, $dirMode, $fileMode);

        if ($patched === null) {
            $this->components->warn("Could not find the '{$disk}' disk in config/filesystems.php. Add this to it by hand:");
            $this->line(FilesystemsConfigPatcher::render($dirMode, $fileMode, '    '));

            return;
        }

        if ($patched === $source) {
            $this->components->info("config/filesystems.php already sets the '{$disk}' disk permissions.");

            return;
        }

        if ($check) {
            $this->components->warn("config/filesystems.php: the '{$disk}' disk is missing these permissions (run without --check).");

            return;
        }

        file_put_contents($path, $patched);
        $this->components->info("Set the '{$disk}' disk permissions in config/filesystems.php. Run `php artisan config:clear` if your config is cached.");
    }

    private function modeText(?int $mode): string
    {
        return $mode === null ? '-' : sprintf('%04o', $mode);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function accessText(array $result): string
    {
        return (($result['read'] ?? false) ? 'r' : '-').(($result['write'] ?? false) ? 'w' : '-').(($result['traverse'] ?? false) ? 'x' : '-');
    }
}
