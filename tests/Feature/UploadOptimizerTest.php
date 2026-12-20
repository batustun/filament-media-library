<?php

declare(strict_types=1);

use Batustun\FilamentMediaLibrary\Models\MediaSetting;
use Batustun\FilamentMediaLibrary\Services\MediaService;
use Batustun\FilamentMediaLibrary\Support\UploadOptimizerSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    config()->set('filament-media-library.default_disk', 'public');
    config()->set('filament-media-library.upload_optimizer.enabled', true);
    Cache::flush();
});

/**
 * A photo-like JPEG: a noisy low-resolution field upscaled smoothly, which gives
 * the soft gradients with fine grain a camera produces (solid blocks would
 * flatter JPEG and make the comparison meaningless).
 */
function photoJpeg(int $w = 2600, int $h = 1800, int $quality = 100): UploadedFile
{
    $small = imagecreatetruecolor(intdiv($w, 4), intdiv($h, 4));
    for ($y = 0; $y < imagesy($small); $y++) {
        for ($x = 0; $x < imagesx($small); $x++) {
            imagesetpixel($small, $x, $y, ((intdiv($x * 200, imagesx($small)) + random_int(0, 55)) << 16)
                | ((intdiv($y * 200, imagesy($small)) + random_int(0, 55)) << 8)
                | random_int(60, 255));
        }
    }
    $img = imagecreatetruecolor($w, $h);
    imagecopyresampled($img, $small, 0, 0, 0, 0, $w, $h, imagesx($small), imagesy($small));
    $path = tempnam(sys_get_temp_dir(), 'fml').'.jpg';
    imagejpeg($img, $path, $quality);

    return new UploadedFile($path, 'holiday photo.jpg', 'image/jpeg', null, true);
}

function transparentPng(int $w = 600, int $h = 400): UploadedFile
{
    $img = imagecreatetruecolor($w, $h);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
    imagefilledellipse($img, $w / 2, $h / 2, $w - 40, $h - 40, imagecolorallocatealpha($img, 12, 200, 99, 0));
    imagefilledrectangle($img, 10, 10, 90, 90, imagecolorallocatealpha($img, 250, 20, 20, 60));
    $path = tempnam(sys_get_temp_dir(), 'fml').'.png';
    imagepng($img, $path);

    return new UploadedFile($path, 'logo.png', 'image/png', null, true);
}

it('downsizes and re-encodes a large photo as webp', function () {
    $upload = photoJpeg();
    $original = filesize($upload->getRealPath());

    $media = app(MediaService::class)->store($upload, 'public');

    expect($media->mime_type)->toBe('image/webp')
        ->and($media->name)->toEndWith('.webp')
        ->and($media->path)->toEndWith('.webp')
        ->and(max($media->width, $media->height))->toBe(2000)
        ->and($media->size)->toBeLessThan($original)
        ->and(Storage::disk('public')->exists($media->path))->toBeTrue();
});

it('never upscales a small image', function () {
    config()->set('filament-media-library.upload_optimizer.max_edge', 2000);

    $media = app(MediaService::class)->store(photoJpeg(800, 600), 'public');

    expect($media->width)->toBe(800)->and($media->height)->toBe(600);
});

it('keeps a png lossless and keeps its transparency', function () {
    $media = app(MediaService::class)->store(transparentPng(), 'public');

    expect($media->mime_type)->toBe('image/webp');

    $stored = imagecreatefromstring(Storage::disk('public')->get($media->path));
    $rgba = imagecolorsforindex($stored, imagecolorat($stored, 300, 200));
    $transparent = imagecolorsforindex($stored, imagecolorat($stored, 2, 2));

    // Lossless: the opaque green survives exactly, and the corner stays clear.
    expect([$rgba['red'], $rgba['green'], $rgba['blue']])->toBe([12, 200, 99])
        ->and($transparent['alpha'])->toBe(127);
});

it('keeps the original format when asked to', function () {
    config()->set('filament-media-library.upload_optimizer.format', 'original');

    $jpeg = app(MediaService::class)->store(photoJpeg(), 'public');
    $png = app(MediaService::class)->store(transparentPng(), 'public');

    expect($jpeg->mime_type)->toBe('image/jpeg')->and($jpeg->name)->toEndWith('.jpg')
        ->and($png->mime_type)->toBe('image/png')->and($png->name)->toEndWith('.png');
});

it('stores the original untouched when the optimizer is off', function () {
    config()->set('filament-media-library.upload_optimizer.enabled', false);

    $upload = photoJpeg();
    $bytes = filesize($upload->getRealPath());

    $media = app(MediaService::class)->store($upload, 'public');

    expect($media->mime_type)->toBe('image/jpeg')
        ->and($media->size)->toBe($bytes)
        ->and($media->width)->toBe(2600);
});

it('leaves svg and gif alone', function () {
    $gif = tempnam(sys_get_temp_dir(), 'fml').'.gif';
    $img = imagecreatetruecolor(40, 40);
    imagegif($img, $gif);

    $media = app(MediaService::class)->store(new UploadedFile($gif, 'a.gif', 'image/gif', null, true), 'public');

    expect($media->mime_type)->toBe('image/gif');
});

it('falls back to the original when the bytes cannot be decoded', function () {
    $path = tempnam(sys_get_temp_dir(), 'fml').'.jpg';
    file_put_contents($path, str_repeat('not really a jpeg ', 500));

    $media = app(MediaService::class)->store(new UploadedFile($path, 'broken.jpg', 'image/jpeg', null, true), 'public');

    expect($media->name)->toEndWith('.jpg')
        ->and(Storage::disk('public')->exists($media->path))->toBeTrue();
});

it('skips files below the configured minimum size', function () {
    config()->set('filament-media-library.upload_optimizer.skip_under_kb', 100000);

    $media = app(MediaService::class)->store(photoJpeg(), 'public');

    expect($media->mime_type)->toBe('image/jpeg');
});

it('skips an image above the pixel ceiling instead of exhausting memory', function () {
    config()->set('filament-media-library.upload_optimizer.max_pixels', 1_000_000);

    $media = app(MediaService::class)->store(photoJpeg(2600, 1800), 'public');

    expect($media->mime_type)->toBe('image/jpeg')->and($media->width)->toBe(2600);
});

it('leaves no temporary file behind', function () {
    $before = count(glob(sys_get_temp_dir().'/fml-opt-*') ?: []);

    app(MediaService::class)->store(photoJpeg(), 'public');

    expect(count(glob(sys_get_temp_dir().'/fml-opt-*') ?: []))->toBe($before);
});

it('still detects a duplicate upload of the same original', function () {
    $upload = photoJpeg();
    $copy = new UploadedFile($upload->getRealPath(), 'copy.jpg', 'image/jpeg', null, true);

    $first = app(MediaService::class)->store($upload, 'public');
    $hash = $first->hash;

    expect($hash)->toBe(hash_file('sha256', $copy->getRealPath()))
        ->and(app(MediaService::class)->findDuplicate('public', $hash)?->is($first))->toBeTrue();
});

describe('settings', function () {
    it('lets a saved database value win over the config file', function () {
        UploadOptimizerSettings::save(['quality' => 60, 'max_edge' => 1200, 'enabled' => true]);

        expect(UploadOptimizerSettings::all())->toMatchArray(['quality' => 60, 'max_edge' => 1200]);

        $media = app(MediaService::class)->store(photoJpeg(), 'public');

        expect(max($media->width, $media->height))->toBe(1200);
    });

    it('can be switched off from the saved settings even when config turns it on', function () {
        UploadOptimizerSettings::save(['enabled' => false]);

        $media = app(MediaService::class)->store(photoJpeg(), 'public');

        expect($media->mime_type)->toBe('image/jpeg');
    });

    it('clamps crafted values instead of storing them', function () {
        UploadOptimizerSettings::save(['quality' => 9000, 'max_edge' => -5, 'format' => 'bmp', 'bogus' => 1]);

        expect(UploadOptimizerSettings::all())->toMatchArray(['quality' => 100, 'max_edge' => 320, 'format' => 'webp'])
            ->and(MediaSetting::query()->where('key', 'like', '%bogus%')->exists())->toBeFalse();
    });

    it('resets to the config file', function () {
        UploadOptimizerSettings::save(['quality' => 50]);
        UploadOptimizerSettings::reset();

        expect(UploadOptimizerSettings::all()['quality'])->toBe(90);
    });

    it('falls back to the config file when the settings table does not exist', function () {
        Schema::drop(config('filament-media-library.tables.settings', 'media_library_settings'));
        Cache::flush();

        expect(UploadOptimizerSettings::all()['enabled'])->toBeTrue();

        $media = app(MediaService::class)->store(photoJpeg(), 'public');

        expect($media->mime_type)->toBe('image/webp');
    });
});
