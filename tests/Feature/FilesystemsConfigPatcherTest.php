<?php

declare(strict_types=1);

use VmEngine\FileManager\Support\FilesystemsConfigPatcher;

function filesystemsSource(string $extra = ''): string
{
    return <<<'PHP'
    <?php

    // don't let this apostrophe confuse the bracket matcher
    return [
        'default' => 'local',
        'disks' => [
            'local' => [
                'driver' => 'local',
                'root' => storage_path('app/private'),
            ],
            'public' => [
                'driver' => 'local',
                'root' => storage_path('app/public'),
                'visibility' => 'public',
            ],
        ],
    ];
    PHP;
}

it('adds a permissions block to the named disk only', function () {
    $patched = FilesystemsConfigPatcher::patch(filesystemsSource(), 'public', 0775, 0664);

    expect($patched)->toContain("            'permissions' => [\n")
        ->toContain("'dir' => ['public' => 0775, 'private' => 0770]")
        ->toContain("'file' => ['public' => 0664, 'private' => 0660]")
        ->and(substr_count($patched, "'permissions'"))->toBe(1);

    // the block sits inside the public disk, after "visibility"
    expect(strpos($patched, "'permissions'"))->toBeGreaterThan(strpos($patched, "'visibility'"));
    expect(eval('?>'.$patched))->toBeArray();
});

it('is idempotent', function () {
    $once = FilesystemsConfigPatcher::patch(filesystemsSource(), 'public', 0775, 0664);

    expect(FilesystemsConfigPatcher::patch((string) $once, 'public', 0775, 0664))->toBe($once);
});

it('updates modes in an existing block', function () {
    $once = (string) FilesystemsConfigPatcher::patch(filesystemsSource(), 'public', 0775, 0664);
    $twice = (string) FilesystemsConfigPatcher::patch($once, 'public', 0770, 0660);

    expect($twice)->toContain("'dir' => ['public' => 0770, 'private' => 0770]")
        ->and(substr_count($twice, "'permissions'"))->toBe(1);
    expect(eval('?>'.$twice))->toBeArray();
});

it('returns null for an unknown disk or a file without disks', function () {
    expect(FilesystemsConfigPatcher::patch(filesystemsSource(), 's3', 0775, 0664))->toBeNull()
        ->and(FilesystemsConfigPatcher::patch("<?php\nreturn [];\n", 'public', 0775, 0664))->toBeNull();
});
