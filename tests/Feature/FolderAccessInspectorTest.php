<?php

declare(strict_types=1);

use VmEngine\FileManager\Support\FolderAccessInspector;

/** getfacl -p -n output for a folder owned by uid 1000 / gid 33 whose mask is r-x (the real bug). */
function maskedAcl(string $mask = 'r-x'): string
{
    return <<<ACL
    # file: fm/public
    # owner: 1000
    # group: 33
    user::rwx
    user:1000:rwx\t#effective:r-x
    group::rwx\t#effective:r-x
    group:33:rwx\t#effective:r-x
    mask::{$mask}
    other::r-x
    default:user::rwx
    default:mask::rwx
    ACL;
}

it('caps a named group entry with the ACL mask', function () {
    $acl = FolderAccessInspector::parseAcl(maskedAcl('r-x'), 0755);

    // www-data: uid 33, group 33. Group entry says rwx but the mask is r-x.
    expect(FolderAccessInspector::effective(33, [33], 1000, 33, $acl))->toBe(5);
});

it('lets the same user write once the mask is rwx', function () {
    $acl = FolderAccessInspector::parseAcl(maskedAcl('rwx'), 0775);

    expect(FolderAccessInspector::effective(33, [33], 1000, 33, $acl))->toBe(7);
});

it('gives the owner the unmasked user entry', function () {
    $acl = FolderAccessInspector::parseAcl(maskedAcl('r-x'), 0755);

    expect(FolderAccessInspector::effective(1000, [1000], 1000, 33, $acl))->toBe(7);
});

it('falls back to the other bits when no group matches', function () {
    $acl = FolderAccessInspector::aclFromMode(0750);

    expect(FolderAccessInspector::effective(99, [99], 1000, 33, $acl))->toBe(0);
});

it('uses the owning group bits when there is no ACL', function () {
    $acl = FolderAccessInspector::aclFromMode(0775);

    expect(FolderAccessInspector::effective(33, [33, 100], 1000, 33, $acl))->toBe(7)
        ->and(FolderAccessInspector::effective(33, [100], 1000, 33, FolderAccessInspector::aclFromMode(0755)))->toBe(5);
});

it('ignores default: lines when parsing', function () {
    $acl = FolderAccessInspector::parseAcl(maskedAcl('r-x'), 0755);

    expect($acl['mask'])->toBe(5)->and($acl['groups'])->toBe([33 => 7])->and($acl['users'])->toBe([1000 => 7]);
});

it('inspects a real folder for the current user', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root bypasses permissions');
    }

    $dir = sys_get_temp_dir().'/fm-inspect-'.bin2hex(random_bytes(4));
    mkdir($dir, 0775);
    $me = posix_getpwuid(posix_geteuid())['name'];
    $inspector = new FolderAccessInspector;

    $writable = $inspector->inspect($dir, $me);
    chmod($dir, 0500);
    $readOnly = $inspector->inspect($dir, $me);
    chmod($dir, 0775);
    rmdir($dir);

    expect($writable['write'])->toBeTrue()
        ->and($readOnly['write'])->toBeFalse()->and($readOnly['reason'])->toContain($me)
        ->and($inspector->inspect($dir, $me)['exists'])->toBeFalse();
});

it('reports an unknown user', function () {
    $result = (new FolderAccessInspector)->inspect(sys_get_temp_dir(), 'no-such-user-xyz');

    expect($result['write'])->toBeFalse()->and($result['reason'])->toContain('not found');
});
