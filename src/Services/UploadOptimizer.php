<?php

declare(strict_types=1);

namespace Batustun\FilamentMediaLibrary\Services;

use Batustun\FilamentMediaLibrary\Support\UploadOptimizerSettings;
use GdImage;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optimises an image before it is stored (ext-gd only, no image library).
 *
 * The contract that matters: this either returns a strictly better file or
 * null, and NEVER throws. Every refusal (disabled, not a raster image,
 * animated, too large to decode, would not get smaller) and every failure
 * (decode, encode, out of memory headroom) means "store the original", so the
 * optimiser can lose a saving but can never lose an upload.
 *
 * Quality policy: lossy sources are re-encoded lossy at the configured
 * quality; PNG sources never go through a lossy encoder (lossless WebP, or
 * recompressed PNG), because logos, screenshots and graphics are exactly what
 * lossy compression ruins.
 */
class UploadOptimizer
{
    private const SUPPORTED = ['image/jpeg', 'image/png', 'image/webp'];

    /** Decoded bitmap cost per pixel with GD's truecolor+alpha buffers, plus a working copy. */
    private const BYTES_PER_PIXEL = 9;

    public function optimize(UploadedFile|File $file, ?string $mimeType): ?OptimizedUpload
    {
        try {
            return $this->run($file, strtolower((string) $mimeType));
        } catch (Throwable $e) {
            Log::warning('filament-media-library: upload optimizer failed, storing the original', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function run(UploadedFile|File $file, string $mime): ?OptimizedUpload
    {
        $settings = UploadOptimizerSettings::all();

        if (! $settings['enabled'] || ! in_array($mime, self::SUPPORTED, true) || ! $this->gdReady()) {
            return null;
        }

        $path = $file->getRealPath();

        if (! is_string($path) || ! is_readable($path)) {
            return null;
        }

        $originalBytes = (int) filesize($path);

        if ($originalBytes === 0 || $originalBytes < $settings['skip_under_kb'] * 1024) {
            return null;
        }

        $info = @getimagesize($path);

        if (! is_array($info) || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        [$width, $height] = [(int) $info[0], (int) $info[1]];

        if (! $this->fitsInMemory($width, $height, $settings['max_pixels'])) {
            Log::info('filament-media-library: image too large to optimise safely, stored as uploaded', [
                'width' => $width,
                'height' => $height,
            ]);

            return null;
        }

        if ($this->isAnimated($path, $mime)) {
            return null;
        }

        $image = $this->decode($path, $mime);

        if ($image === null) {
            return null;
        }

        if ($mime === 'image/jpeg') {
            [$image] = $this->orient($image, $path);
        }

        $edge = max(imagesx($image), imagesy($image));

        if ($edge > $settings['max_edge']) {
            $scaled = $this->scaleDown($image, $settings['max_edge']);

            if ($scaled !== null) {
                $image = $scaled;
            }
        }

        $target = $this->targetFormat($mime, $settings['format']);
        $temp = tempnam(sys_get_temp_dir(), 'fml-opt-');

        if ($temp === false) {
            return null;
        }

        if (! $this->encode($image, $target, $mime, $settings['quality'], $temp)) {
            @unlink($temp);

            return null;
        }

        $optimizedBytes = (int) filesize($temp);

        // Keep the result only when it earns its place: it is smaller, or the
        // caller wants metadata gone and this file carries some (privacy beats
        // size). A resize that came out larger means the original was already
        // tightly compressed; the original wins untouched.
        $keep = $optimizedBytes > 0 && (
            $optimizedBytes < $originalBytes
            || ($settings['strip_metadata'] && $this->carriesMetadata($path, $mime))
        );

        if (! $keep) {
            @unlink($temp);

            return null;
        }

        return new OptimizedUpload(new File($temp), $target['mime'], $target['extension'], $temp);
    }

    /** @return array{mime: string, extension: string} */
    private function targetFormat(string $sourceMime, string $setting): array
    {
        if ($setting === 'webp') {
            return ['mime' => 'image/webp', 'extension' => 'webp'];
        }

        return match ($sourceMime) {
            'image/png' => ['mime' => 'image/png', 'extension' => 'png'],
            'image/webp' => ['mime' => 'image/webp', 'extension' => 'webp'],
            default => ['mime' => 'image/jpeg', 'extension' => 'jpg'],
        };
    }

    /** @param array{mime: string, extension: string} $target */
    private function encode(GdImage $image, array $target, string $sourceMime, int $quality, string $to): bool
    {
        if ($target['mime'] === 'image/jpeg') {
            // Only JPEG sources reach here, and JPEG has no alpha to flatten.
            imageinterlace($image, true);   // progressive: renders sooner on slow links

            return imagejpeg($image, $to, $quality);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        if ($target['mime'] === 'image/png') {
            return imagepng($image, $to, 9);
        }

        // PNG never goes through a lossy encoder.
        $webpQuality = $sourceMime === 'image/png' ? IMG_WEBP_LOSSLESS : $quality;

        return imagewebp($image, $to, $webpQuality);
    }

    private function decode(string $path, string $mime): ?GdImage
    {
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };

        if (! $image instanceof GdImage) {
            return null;
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $image;
    }

    /**
     * Apply the EXIF orientation so the pixels, not a tag, carry the rotation:
     * the re-encode drops the tag, and a phone photo would otherwise turn
     * sideways.
     *
     * @return array{0: GdImage, 1: bool}
     */
    private function orient(GdImage $image, string $path): array
    {
        if (! function_exists('exif_read_data')) {
            return [$image, false];
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $oriented = match ($orientation) {
            2 => $this->flip($image, IMG_FLIP_HORIZONTAL),
            3 => imagerotate($image, 180, 0),
            4 => $this->flip($image, IMG_FLIP_VERTICAL),
            5 => $this->flip(imagerotate($image, -90, 0) ?: $image, IMG_FLIP_HORIZONTAL),
            6 => imagerotate($image, -90, 0),
            7 => $this->flip(imagerotate($image, 90, 0) ?: $image, IMG_FLIP_HORIZONTAL),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if (! $oriented instanceof GdImage) {
            return [$image, false];
        }

        return [$oriented, $orientation > 1 && $orientation <= 8];
    }

    private function flip(GdImage $image, int $mode): GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    /**
     * Downscale with imagecopyresampled, which averages source pixels (real
     * area resampling) instead of picking them. imagescale()'s bicubic modes
     * look equivalent but return false on some GD builds, so they are not
     * relied on.
     */
    private function scaleDown(GdImage $image, int $maxEdge): ?GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $ratio = $maxEdge / max($width, $height);
        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));

        $scaled = imagecreatetruecolor($newWidth, $newHeight);

        if ($scaled === false) {
            return null;
        }

        // Carry transparency through: start fully clear and copy without blending.
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagefill($scaled, 0, 0, (int) imagecolorallocatealpha($scaled, 0, 0, 0, 127));

        return imagecopyresampled($scaled, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height)
            ? $scaled
            : null;
    }

    /** Animated WebP/PNG would lose every frame but the first. */
    private function isAnimated(string $path, string $mime): bool
    {
        if ($mime === 'image/jpeg') {
            return false;
        }

        $head = (string) file_get_contents($path, false, null, 0, 65536);

        return match ($mime) {
            'image/webp' => str_contains($head, 'ANIM'),
            'image/png' => str_contains($head, 'acTL'),
            default => false,
        };
    }

    private function carriesMetadata(string $path, string $mime): bool
    {
        if ($mime === 'image/png') {
            return false;
        }

        $head = (string) file_get_contents($path, false, null, 0, 65536);

        return str_contains($head, "Exif\0\0") || str_contains($head, 'EXIF') || str_contains($head, 'XMP');
    }

    /** Decoding allocates a bitmap many times the file's size; refuse what would not fit. */
    private function fitsInMemory(int $width, int $height, int $maxPixels): bool
    {
        $pixels = $width * $height;

        if ($pixels > $maxPixels) {
            return false;
        }

        $limit = $this->memoryLimitBytes();

        if ($limit === null) {
            return true;
        }

        return ($pixels * self::BYTES_PER_PIXEL) < max(0, $limit - memory_get_usage(true)) * 0.8;
    }

    private function memoryLimitBytes(): ?int
    {
        $raw = trim((string) ini_get('memory_limit'));

        if ($raw === '' || $raw === '-1') {
            return null;
        }

        $value = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }

    private function gdReady(): bool
    {
        return extension_loaded('gd')
            && function_exists('imagewebp')
            && defined('IMG_WEBP_LOSSLESS');
    }
}
