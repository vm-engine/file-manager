<?php

declare(strict_types=1);

beforeEach(function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root bypasses permissions');
    }

    $this->tmp = sys_get_temp_dir().'/fm-setup-'.bin2hex(random_bytes(4));
    mkdir($this->tmp.'/storage', 0775, true);
    mkdir($this->tmp.'/config', 0775, true);
    file_put_contents($this->tmp.'/config/filesystems.php', <<<'PHP'
    <?php

    return [
        'disks' => [
            'public' => [
                'driver' => 'local',
                'root' => '/replaced',
            ],
        ],
    ];
    PHP);

    $this->app->useConfigPath($this->tmp.'/config');
    pinFmConfig();
    config()->set('filesystems.disks.public.root', $this->tmp.'/storage');
    config()->set('filemanager.permissions', ['web_user' => posix_getpwuid(posix_geteuid())['name'], 'dir' => 0775, 'file' => 0664]);
});

afterEach(function () {
    if (isset($this->tmp) && is_dir($this->tmp)) {
        exec('chmod -R u+rwx '.escapeshellarg($this->tmp).' && rm -rf '.escapeshellarg($this->tmp));
    }
});

it('creates the missing root folder with the configured mode and patches filesystems.php', function () {
    $this->artisan('filemanager:setup')->assertExitCode(0);

    expect(is_dir($this->tmp.'/storage/fm/public'))->toBeTrue()
        ->and(fileperms($this->tmp.'/storage/fm/public') & 0777)->toBe(0775)
        ->and(fileperms($this->tmp.'/storage/fm') & 0777)->toBe(0775)
        ->and(file_get_contents($this->tmp.'/config/filesystems.php'))
        ->toContain("'dir' => ['public' => 0775, 'private' => 0770]");
});

it('changes nothing with --check and fails for a missing folder', function () {
    $this->artisan('filemanager:setup', ['--check' => true])->assertExitCode(1);

    expect(is_dir($this->tmp.'/storage/fm'))->toBeFalse()
        ->and(file_get_contents($this->tmp.'/config/filesystems.php'))->not->toContain("'permissions'");
});

it('fails when the web user cannot write, and --fix repairs the mode', function () {
    mkdir($this->tmp.'/storage/fm', 0775);
    mkdir($this->tmp.'/storage/fm/public', 0555);

    $this->artisan('filemanager:setup')->assertExitCode(1);

    $this->artisan('filemanager:setup', ['--fix' => true])->assertExitCode(0);

    expect(fileperms($this->tmp.'/storage/fm/public') & 0777)->toBe(0775);
});

it('does nothing for a disk that is not local', function () {
    config()->set('filesystems.disks.public.driver', 's3');

    $this->artisan('filemanager:setup')->assertExitCode(0);

    expect(is_dir($this->tmp.'/storage/fm'))->toBeFalse();
});

it('rejects a folder path that climbs out of the disk', function () {
    config()->set('filemanager.folders', [['path' => '../escape', 'name' => 'Bad', 'permissions' => []]]);

    $this->artisan('filemanager:setup')->assertExitCode(1);

    expect(is_dir($this->tmp.'/escape'))->toBeFalse();
});
