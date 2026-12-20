<?php

declare(strict_types=1);

use Batustun\FilamentMediaLibrary\Filament\Pages\MediaLibrary;
use Batustun\FilamentMediaLibrary\Livewire\MediaPicker;
use Batustun\FilamentMediaLibrary\Support\Authorize;
use Batustun\FilamentMediaLibrary\Support\UploadOptimizerSettings;
use Batustun\FilamentMediaLibrary\Tests\Fixtures\PermissionedUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    Cache::flush();
});

function settingsAsUserWith(array $permissions): void
{
    config()->set('filament-media-library.permissions.enabled', true);

    $user = new PermissionedUser(['id' => 7]);
    $user->grantedPermissions = $permissions;

    Auth::setUser($user);
}

function settingsPicker()
{
    return Livewire::test(MediaPicker::class, ['targetStatePath' => 'data.image']);
}

it('shows the settings button in the page and in the picker for someone who can manage', function () {
    settingsAsUserWith(['media.view', 'media.manage']);

    expect(Livewire::test(MediaLibrary::class)->html())->toContain('openSettings')
        ->and(settingsPicker()->html())->toContain('openSettings');
});

it('hides the button from someone who cannot manage', function () {
    settingsAsUserWith(['media.view', 'media.upload']);

    expect(settingsPicker()->html())->not->toContain('openSettings');
});

it('opens the dialog with the current values', function () {
    settingsAsUserWith(['media.view', 'media.manage']);
    config()->set('filament-media-library.upload_optimizer.quality', 77);

    $component = settingsPicker()->call('openSettings');

    $component->assertSet('settingsOpen', true)
        ->assertSet('optimizerSettings.quality', 77)
        ->assertSee(__('filament-media-library::filament-media-library.settings.title'));
});

it('saves, closes and applies the new values', function () {
    settingsAsUserWith(['media.view', 'media.manage']);

    settingsPicker()->call('openSettings')
        ->set('optimizerSettings.quality', 72)
        ->set('optimizerSettings.max_edge', 1600)
        ->set('optimizerSettings.format', 'original')
        ->set('optimizerSettings.strip_metadata', false)
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertSet('settingsOpen', false);

    expect(UploadOptimizerSettings::all())->toMatchArray([
        'quality' => 72, 'max_edge' => 1600, 'format' => 'original', 'strip_metadata' => false,
    ]);
});

it('rejects out of range values and stores nothing', function () {
    settingsAsUserWith(['media.view', 'media.manage']);

    settingsPicker()->call('openSettings')
        ->set('optimizerSettings.quality', 5)
        ->set('optimizerSettings.format', 'bmp')
        ->call('saveSettings')
        ->assertHasErrors(['optimizerSettings.quality', 'optimizerSettings.format'])
        ->assertSet('settingsOpen', true);

    expect(UploadOptimizerSettings::all()['quality'])->toBe(90);
});

it('restores the defaults', function () {
    settingsAsUserWith(['media.view', 'media.manage']);
    UploadOptimizerSettings::save(['quality' => 55]);

    settingsPicker()->call('openSettings')->call('resetSettings')->assertSet('optimizerSettings.quality', 90);

    expect(UploadOptimizerSettings::all()['quality'])->toBe(90);
});

it('refuses every settings call from someone who cannot manage, even with the button hidden', function () {
    settingsAsUserWith(['media.view', 'media.upload']);

    foreach (['openSettings', 'saveSettings', 'resetSettings'] as $method) {
        settingsPicker()->call($method)->assertStatus(403);
    }

    expect(UploadOptimizerSettings::all()['quality'])->toBe(90);
});

it('denies settings when permissions are off unless the host supplies an authorize callback', function () {
    config()->set('filament-media-library.permissions.enabled', false);
    Auth::setUser(new PermissionedUser(['id' => 9]));

    expect(Authorize::settings())->toBeFalse();

    config()->set('filament-media-library.upload_optimizer.authorize', fn ($u) => $u->id === 9);

    expect(Authorize::settings())->toBeTrue();

    settingsPicker()->call('openSettings')->call('saveSettings')->assertHasNoErrors();
});

it('lets a host gate veto every ability, permissions on or off', function () {
    config()->set('filament-media-library.permissions.enabled', false);
    Auth::setUser(new PermissionedUser(['id' => 3]));

    expect(Authorize::check('view'))->toBeTrue();

    config()->set('filament-media-library.permissions.gate', fn (string $ability, $u) => false);

    expect(Authorize::check('view'))->toBeFalse();
});
