<?php

declare(strict_types=1);

namespace Batustun\FilamentMediaLibrary\Models;

use Batustun\FilamentMediaLibrary\Support\MediaLibraryConfig;
use Illuminate\Database\Eloquent\Model;

/**
 * One setting edited from the library window. See UploadOptimizerSettings.
 *
 * @property string $key
 * @property mixed $value
 */
class MediaSetting extends Model
{
    protected $guarded = [];

    protected $casts = ['value' => 'json'];

    public function getTable(): string
    {
        return MediaLibraryConfig::table('settings');
    }
}
