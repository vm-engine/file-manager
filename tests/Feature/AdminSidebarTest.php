<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

it('registers the admin sidebar component and shows nothing to guests', function (): void {
    expect(view()->exists('filemanager::components.admin-sidebar'))->toBeTrue();
    expect(trim(Blade::render('<x-filemanager::admin-sidebar />')))->toBe('');
});
