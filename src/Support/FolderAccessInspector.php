<?php

declare(strict_types=1);

namespace VmEngine\FileManager\Support;

/**
 * What an OS user can do in a folder, from owner, group, mode and the POSIX ACL (read with
 * getfacl when it is installed). It never writes. The ACL mask caps every group and
 * named-user entry, which is how a folder can list "group:www-data:rwx" and still be
 * read-only to www-data.
 *
 * @phpstan-type Acl array{user: int, group: int, other: int, mask: int|null, users: array<int, int>, groups: array<int, int>}
 */
final class FolderAccessInspector
{
    public const READ = 4;

    public const WRITE = 2;

    public const TRAVERSE = 1;

    /**
     * @return array{exists: bool, mode: int|null, read: bool, write: bool, traverse: bool, reason: string|null}
     */
    public function inspect(string $path, string $user): array
    {
        $result = ['exists' => false, 'mode' => null, 'read' => false, 'write' => false, 'traverse' => false, 'reason' => null];
        $stat = is_dir($path) ? stat($path) : false;

        if ($stat === false) {
            return [...$result, 'reason' => 'folder does not exist'];
        }

        $result['exists'] = true;
        $result['mode'] = $stat['mode'] & 0777;
        $account = function_exists('posix_getpwnam') ? posix_getpwnam($user) : false;

        if ($account === false) {
            return [...$result, 'reason' => "user '{$user}' not found"];
        }

        $acl = $this->readAcl($path, $stat['mode']);
        $permissions = $account['uid'] === 0
            ? 7
            : self::effective($account['uid'], $this->groupIds($user, $account['gid']), $stat['uid'], $stat['gid'], $acl);

        $reason = null;

        if ($permissions !== 7) {
            $reason = "{$user} has ".self::rwx($permissions);

            if ($acl['mask'] !== null && $acl['mask'] !== 7) {
                $reason .= ' (ACL mask '.self::rwx($acl['mask']).')';
            }
        }

        return [
            ...$result,
            'read' => ($permissions & self::READ) !== 0,
            'write' => ($permissions & self::WRITE) !== 0,
            'traverse' => ($permissions & self::TRAVERSE) !== 0,
            'reason' => $reason,
        ];
    }

    /**
     * The 0-7 permission set the kernel grants: owner gets the user entry unmasked; a named
     * user, the owning group and named groups are ANDed with the mask; otherwise "other".
     *
     * @param  list<int>  $gids  every group the user belongs to
     * @param  Acl  $acl
     */
    public static function effective(int $uid, array $gids, int $ownerUid, int $ownerGid, array $acl): int
    {
        if ($uid === $ownerUid) {
            return $acl['user'];
        }

        $mask = $acl['mask'] ?? 7;

        if (isset($acl['users'][$uid])) {
            return $acl['users'][$uid] & $mask;
        }

        $matched = null;

        if (in_array($ownerGid, $gids, true)) {
            $matched = $acl['group'] & $mask;
        }

        foreach ($acl['groups'] as $gid => $permissions) {
            if (in_array($gid, $gids, true)) {
                $matched = ($matched ?? 0) | ($permissions & $mask);
            }
        }

        return $matched ?? $acl['other'];
    }

    /**
     * @return Acl
     */
    public static function aclFromMode(int $mode): array
    {
        return ['user' => ($mode >> 6) & 7, 'group' => ($mode >> 3) & 7, 'other' => $mode & 7, 'mask' => null, 'users' => [], 'groups' => []];
    }

    /**
     * Parses `getfacl -p -n` output; "default:" entries and comments never match.
     *
     * @return Acl
     */
    public static function parseAcl(string $output, int $mode): array
    {
        $acl = self::aclFromMode($mode);

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^(user|group|mask|other):(\d*):([r-][w-][x-])/', trim($line), $match) !== 1) {
                continue;
            }

            $bits = (str_contains($match[3], 'r') ? 4 : 0) | (str_contains($match[3], 'w') ? 2 : 0) | (str_contains($match[3], 'x') ? 1 : 0);
            $id = $match[2] === '' ? null : (int) $match[2];

            match ($match[1]) {
                'user' => $id === null ? $acl['user'] = $bits : $acl['users'][$id] = $bits,
                'group' => $id === null ? $acl['group'] = $bits : $acl['groups'][$id] = $bits,
                'mask' => $acl['mask'] = $bits,
                default => $acl['other'] = $bits,
            };
        }

        return $acl;
    }

    public static function rwx(int $permissions): string
    {
        return (($permissions & 4) !== 0 ? 'r' : '-').(($permissions & 2) !== 0 ? 'w' : '-').(($permissions & 1) !== 0 ? 'x' : '-');
    }

    /**
     * @return Acl
     */
    private function readAcl(string $path, int $mode): array
    {
        $output = function_exists('shell_exec') ? shell_exec('getfacl -p -n '.escapeshellarg($path).' 2>/dev/null') : null;

        return self::parseAcl(is_string($output) ? $output : '', $mode);
    }

    /**
     * @return list<int>
     */
    private function groupIds(string $user, int $primaryGid): array
    {
        $ids = [$primaryGid];
        $output = function_exists('shell_exec') ? shell_exec('id -G '.escapeshellarg($user).' 2>/dev/null') : null;

        foreach (is_string($output) ? (preg_split('/\s+/', trim($output)) ?: []) : [] as $gid) {
            if (ctype_digit($gid)) {
                $ids[] = (int) $gid;
            }
        }

        return array_values(array_unique($ids));
    }
}
