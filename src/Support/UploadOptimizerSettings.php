<?php

declare(strict_types=1);

namespace Batustun\FilamentMediaLibrary\Support;

use Batustun\FilamentMediaLibrary\Models\MediaSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The upload optimiser's settings: database row > config file > built-in default.
 *
 * Reading NEVER throws. An application that has not run the migration yet, a
 * cache outage or a malformed row all fall back to the config file, because
 * this sits in the upload path and a settings problem must not become a failed
 * upload.
 */
final class UploadOptimizerSettings
{
    public const CACHE_KEY = 'filament-media-library.upload-optimizer';

    private const SETTING_PREFIX = 'upload_optimizer.';

    /** key => [type, min, max] — the single source of truth for validation. */
    public const SCHEMA = [
        'enabled' => ['bool'],
        'max_edge' => ['int', 320, 8000],
        'quality' => ['int', 40, 100],
        'format' => ['enum', ['webp', 'original']],
        'strip_metadata' => ['bool'],
        'skip_under_kb' => ['int', 0, 102400],
    ];

    /**
     * @return array{enabled: bool, max_edge: int, quality: int, format: string, strip_metadata: bool, skip_under_kb: int, max_pixels: int}
     */
    public static function all(): array
    {
        $effective = self::defaults();

        foreach (self::overrides() as $key => $value) {
            if (array_key_exists($key, self::SCHEMA)) {
                $effective[$key] = self::coerce($key, $value, $effective[$key]);
            }
        }

        return $effective;
    }

    /** What the config file (plus built-in defaults) says, ignoring the database. */
    public static function defaults(): array
    {
        $config = (array) config('filament-media-library.upload_optimizer', []);

        return [
            'enabled' => (bool) ($config['enabled'] ?? false),
            'max_edge' => self::coerce('max_edge', $config['max_edge'] ?? 2000, 2000),
            'quality' => self::coerce('quality', $config['quality'] ?? 90, 90),
            'format' => self::coerce('format', $config['format'] ?? 'webp', 'webp'),
            'strip_metadata' => (bool) ($config['strip_metadata'] ?? true),
            'skip_under_kb' => self::coerce('skip_under_kb', $config['skip_under_kb'] ?? 0, 0),
            'max_pixels' => max(1_000_000, (int) ($config['max_pixels'] ?? 80_000_000)),
        ];
    }

    /**
     * Persist the editable settings. Unknown keys are ignored; values are
     * clamped to the schema, so a crafted Livewire payload cannot store
     * quality 9000 or a format the encoder does not know.
     *
     * @param  array<string, mixed>  $input
     */
    public static function save(array $input): void
    {
        $defaults = self::defaults();

        foreach (self::SCHEMA as $key => $_) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            MediaSetting::query()->updateOrCreate(
                ['key' => self::SETTING_PREFIX.$key],
                ['value' => self::coerce($key, $input[$key], $defaults[$key])],
            );
        }

        self::flush();
    }

    /** Drop every saved override: the config file applies again. */
    public static function reset(): void
    {
        MediaSetting::query()->where('key', 'like', self::SETTING_PREFIX.'%')->delete();

        self::flush();
    }

    public static function flush(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Nothing cached to drop.
        }
    }

    /** @return array<string, mixed> */
    private static function overrides(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 300, self::loadOverrides(...));
        } catch (Throwable) {
            return self::loadOverrides();
        }
    }

    /** @return array<string, mixed> */
    private static function loadOverrides(): array
    {
        try {
            if (! Schema::hasTable(MediaLibraryConfig::table('settings'))) {
                return [];
            }

            $rows = [];

            foreach (MediaSetting::query()->where('key', 'like', self::SETTING_PREFIX.'%')->get() as $row) {
                $rows[substr((string) $row->key, strlen(self::SETTING_PREFIX))] = $row->value;
            }

            return $rows;
        } catch (Throwable $e) {
            Log::warning('filament-media-library: upload optimizer settings unreadable, using config', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    private static function coerce(string $key, mixed $value, mixed $fallback): mixed
    {
        $rule = self::SCHEMA[$key];

        return match ($rule[0]) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $fallback,
            'int' => is_numeric($value) ? max($rule[1], min($rule[2], (int) $value)) : $fallback,
            'enum' => in_array($value, $rule[1], true) ? $value : $fallback,
        };
    }
}
