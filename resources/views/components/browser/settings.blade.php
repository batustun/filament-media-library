@php
    $t = 'filament-media-library::filament-media-library';
@endphp

{{--
    Upload optimiser settings. Rendered server-side only while open, so it adds
    nothing to the page otherwise and needs no Alpine state of its own. Every
    value is a wire:model on $optimizerSettings; the component validates and
    authorises it again on save.
--}}
@if ($settingsOpen && $this->canMedia('manage'))
    <div class="fml-modal fml-modal--settings" wire:key="fml-settings" wire:keydown.escape.window="closeSettings">
        <div class="fml-modal__window fml-settings" role="dialog" aria-modal="true" aria-labelledby="fml-settings-title">
            <div class="fml-modal__body">
                <h3 class="fml-modal__title" id="fml-settings-title">{{ __($t.'.settings.title') }}</h3>
                <p class="fml-modal__desc">{{ __($t.'.settings.description') }}</p>

                <div class="fml-settings__grid">
                    <label class="fml-settings__row fml-settings__row--toggle">
                        <x-filament::input.checkbox wire:model.live="optimizerSettings.enabled" />
                        <span>
                            <strong>{{ __($t.'.settings.enabled') }}</strong>
                            <span class="fml-hint fml-muted">{{ __($t.'.settings.enabled_hint') }}</span>
                        </span>
                    </label>

                    <div @class(['fml-settings__fields', 'fml-settings__fields--off' => ! ($optimizerSettings['enabled'] ?? false)])>
                        <div class="fml-field">
                            <span class="fml-label">{{ __($t.'.settings.format') }}</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select wire:model="optimizerSettings.format">
                                    <option value="webp">{{ __($t.'.settings.format_webp') }}</option>
                                    <option value="original">{{ __($t.'.settings.format_original') }}</option>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="fml-field">
                            <span class="fml-label">{{ __($t.'.settings.max_edge') }}</span>
                            <x-filament::input.wrapper :valid="! $errors->has('optimizerSettings.max_edge')">
                                <x-filament::input type="number" min="320" max="8000" step="50" wire:model="optimizerSettings.max_edge" />
                            </x-filament::input.wrapper>
                            <p class="fml-hint fml-muted">{{ __($t.'.settings.max_edge_hint') }}</p>
                            @error('optimizerSettings.max_edge') <p class="fml-hint fml-danger">{{ $message }}</p> @enderror
                        </div>

                        <div class="fml-field">
                            <span class="fml-label">{{ __($t.'.settings.quality') }}</span>
                            <x-filament::input.wrapper :valid="! $errors->has('optimizerSettings.quality')">
                                <x-filament::input type="number" min="40" max="100" step="1" wire:model="optimizerSettings.quality" />
                            </x-filament::input.wrapper>
                            <p class="fml-hint fml-muted">{{ __($t.'.settings.quality_hint') }}</p>
                            @error('optimizerSettings.quality') <p class="fml-hint fml-danger">{{ $message }}</p> @enderror
                        </div>

                        <label class="fml-settings__row fml-settings__row--toggle">
                            <x-filament::input.checkbox wire:model="optimizerSettings.strip_metadata" />
                            <span>
                                <strong>{{ __($t.'.settings.strip_metadata') }}</strong>
                                <span class="fml-hint fml-muted">{{ __($t.'.settings.strip_metadata_hint') }}</span>
                            </span>
                        </label>

                        <div class="fml-field">
                            <span class="fml-label">{{ __($t.'.settings.skip_under_kb') }}</span>
                            <x-filament::input.wrapper :valid="! $errors->has('optimizerSettings.skip_under_kb')">
                                <x-filament::input type="number" min="0" step="10" wire:model="optimizerSettings.skip_under_kb" />
                            </x-filament::input.wrapper>
                            <p class="fml-hint fml-muted">{{ __($t.'.settings.skip_under_kb_hint') }}</p>
                            @error('optimizerSettings.skip_under_kb') <p class="fml-hint fml-danger">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>
            </div>

            <div class="fml-modal__footer fml-settings__footer">
                <x-filament::link tag="button" color="gray" size="sm" wire:click="resetSettings" wire:confirm="{{ __($t.'.settings.reset') }}?">
                    {{ __($t.'.settings.reset') }}
                </x-filament::link>

                <span class="fml-settings__spacer"></span>

                <x-filament::button color="gray" size="sm" wire:click="closeSettings">
                    {{ __($t.'.actions.cancel') }}
                </x-filament::button>

                <x-filament::button size="sm" wire:click="saveSettings" wire:loading.attr="disabled" wire:target="saveSettings">
                    {{ __($t.'.actions.save') }}
                </x-filament::button>
            </div>
        </div>
    </div>
@endif
