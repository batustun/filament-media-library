<?php

declare(strict_types=1);

namespace Batustun\FilamentMediaLibrary\Concerns\Browser;

use Batustun\FilamentMediaLibrary\Support\Authorize;
use Batustun\FilamentMediaLibrary\Support\UploadOptimizerSettings;
use Filament\Notifications\Notification;

/**
 * The upload optimiser's settings, edited from a dialog in the library window
 * itself: no extra page, no sidebar entry.
 *
 * Every entry point authorises on its own. A Livewire method is a public HTTP
 * endpoint, so hiding the button is a courtesy, not the access control.
 *
 * The policy is install-wide on purpose (one optimiser for every panel and
 * tenant). With `permissions.enabled` on, only holders of `media.manage` can
 * change it; with it off, anyone who can open the library can, so enable
 * permissions wherever tenants must not share that control.
 *
 * @method array<string, mixed> validate(array<string, mixed> $rules = null)
 * @method void resetValidation()
 */
trait ManagesUploadSettings
{
    public bool $settingsOpen = false;

    /** @var array<string, mixed> */
    public array $optimizerSettings = [];

    public function canEditSettings(): bool
    {
        return Authorize::settings();
    }

    public function openSettings(): void
    {
        Authorize::ensureSettings();

        $this->loadOptimizerSettings();
        $this->resetValidation();
        $this->settingsOpen = true;
    }

    public function closeSettings(): void
    {
        $this->settingsOpen = false;
        $this->resetValidation();
    }

    public function saveSettings(): void
    {
        Authorize::ensureSettings();

        $rules = [
            'optimizerSettings.enabled' => ['boolean'],
            'optimizerSettings.max_edge' => ['required', 'integer', 'between:'.UploadOptimizerSettings::SCHEMA['max_edge'][1].','.UploadOptimizerSettings::SCHEMA['max_edge'][2]],
            'optimizerSettings.quality' => ['required', 'integer', 'between:'.UploadOptimizerSettings::SCHEMA['quality'][1].','.UploadOptimizerSettings::SCHEMA['quality'][2]],
            'optimizerSettings.format' => ['required', 'in:webp,original'],
            'optimizerSettings.strip_metadata' => ['boolean'],
            'optimizerSettings.skip_under_kb' => ['required', 'integer', 'between:'.UploadOptimizerSettings::SCHEMA['skip_under_kb'][1].','.UploadOptimizerSettings::SCHEMA['skip_under_kb'][2]],
        ];

        $this->validate($rules);

        UploadOptimizerSettings::save($this->optimizerSettings);

        Notification::make()
            ->title(__('filament-media-library::filament-media-library.settings.saved'))
            ->success()
            ->send();

        $this->settingsOpen = false;
    }

    public function resetSettings(): void
    {
        Authorize::ensureSettings();

        UploadOptimizerSettings::reset();
        $this->loadOptimizerSettings();
        $this->resetValidation();

        Notification::make()
            ->title(__('filament-media-library::filament-media-library.settings.reset_done'))
            ->success()
            ->send();
    }

    private function loadOptimizerSettings(): void
    {
        $all = UploadOptimizerSettings::all();

        $this->optimizerSettings = [
            'enabled' => $all['enabled'],
            'max_edge' => $all['max_edge'],
            'quality' => $all['quality'],
            'format' => $all['format'],
            'strip_metadata' => $all['strip_metadata'],
            'skip_under_kb' => $all['skip_under_kb'],
        ];
    }
}
