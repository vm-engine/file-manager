{{-- Sidebar entry for hosts with a Flux sidebar, e.g. `php artisan authman:add-menu filemanager::admin-sidebar`. --}}
@if (Route::has('filemanager.index') && auth()->user()?->can(config('filemanager.routes.ability') ?: 'fm.manage'))
    <flux:sidebar.group :heading="__('filemanager::labels.menu')" class="grid">
        <flux:sidebar.item
            icon="folder"
            :href="route('filemanager.index')"
            :current="request()->routeIs('filemanager.*')"
            wire:navigate
        >{{ __('filemanager::labels.menu') }}</flux:sidebar.item>
    </flux:sidebar.group>
@endif
