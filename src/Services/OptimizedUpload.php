<?php

declare(strict_types=1);

namespace Batustun\FilamentMediaLibrary\Services;

use Illuminate\Http\File;

/**
 * The result of {@see UploadOptimizer}: a temporary file standing in for the
 * upload, the type it now has, and the duty to delete it once stored.
 */
final class OptimizedUpload
{
    public function __construct(
        public readonly File $file,
        public readonly string $mimeType,
        public readonly string $extension,
        private readonly string $tempPath,
    ) {}

    public function cleanup(): void
    {
        if (is_file($this->tempPath)) {
            @unlink($this->tempPath);
        }
    }
}
