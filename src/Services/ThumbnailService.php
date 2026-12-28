<?php

namespace MmesDesign\FilamentFileManager\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\FileExtensionEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use MmesDesign\FilamentFileManager\DTOs\FileItem;

class ThumbnailService
{
    protected ImageManager $imageManager;

    public function __construct()
    {
        $this->imageManager = new ImageManager(new Driver);
    }

    /**
     * Generate a thumbnail (if it doesn't exist) and return its URL.
     */
    public function getThumbnailUrl(string $disk, string $path): ?string
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $thumbnailPath = $this->thumbnailPath($path);
        $storage = Storage::disk($disk);

        if (! $storage->exists($thumbnailPath)) {
            $failedKey = "fm:thumb_failed:{$disk}:{$path}";

            if (Cache::has($failedKey)) {
                return null;
            }

            if (! $this->generate($disk, $path)) {
                Cache::put($failedKey, true, 300);

                return null;
            }
        }

        return $this->resolveUrl($disk, $thumbnailPath);
    }

    /**
     * Return the thumbnail URL only if the thumbnail already exists (no generation).
     */
    public function getExistingThumbnailUrl(string $disk, string $path): ?string
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $thumbnailPath = $this->thumbnailPath($path);

        if (! Storage::disk($disk)->exists($thumbnailPath)) {
            return null;
        }

        return $this->resolveUrl($disk, $thumbnailPath);
    }

    /**
     * Generate a thumbnail for the given file.
     */
    public function generate(string $disk, string $path): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $storage = Storage::disk($disk);

        if (! $storage->exists($path)) {
            return false;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (! in_array($extension, FileItem::THUMBNAILABLE_EXTENSIONS, true)) {
            return false;
        }

        try {
            $contents = $storage->get($path);
            $width = (int) config('filament-file-manager.thumbnails.width', 200);
            $height = (int) config('filament-file-manager.thumbnails.height', 200);
            $quality = (int) config('filament-file-manager.thumbnails.quality', 80);

            $image = $this->decode($contents);
            $image->coverDown($width, $height);

            $encoded = $image->encode(new FileExtensionEncoder($extension, quality: $quality));

            $thumbnailPath = $this->thumbnailPath($path);
            $visibility = config("filesystems.disks.{$disk}.visibility");
            $options = $visibility ? ['visibility' => $visibility] : [];
            $storage->put($thumbnailPath, (string) $encoded, $options);

            return true;
        } catch (\Throwable $e) {
            Log::warning("Failed to generate thumbnail for {$disk}:{$path}", [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Decode binary image data. Intervention Image 4 replaced read() with the decode methods.
     */
    protected function decode(string $contents): ImageInterface
    {
        if (method_exists($this->imageManager, 'decodeBinary')) {
            return $this->imageManager->decodeBinary($contents);
        }

        return $this->imageManager->read($contents);
    }

    /**
     * Delete the thumbnail for a given file path.
     */
    public function delete(string $disk, string $path): void
    {
        $thumbnailPath = $this->thumbnailPath($path);
        $storage = Storage::disk($disk);

        if ($storage->exists($thumbnailPath)) {
            $storage->delete($thumbnailPath);
        }
    }

    /**
     * Build the thumbnail storage path for a given file path.
     */
    public function thumbnailPath(string $path): string
    {
        $directory = config('filament-file-manager.thumbnails.directory', '.thumbnails');

        return $directory.'/'.$path;
    }

    /**
     * Determine if the path is the directory where thumbnails are stored.
     */
    public function isThumbnailDirectory(string $path): bool
    {
        return trim($path, '/') === $this->thumbnailDirectory();
    }

    /**
     * Determine if the path points to something stored inside the thumbnails directory.
     */
    public function isInThumbnailDirectory(string $path): bool
    {
        return str_starts_with(ltrim($path, '/'), $this->thumbnailDirectory().'/');
    }

    protected function thumbnailDirectory(): string
    {
        return trim((string) config('filament-file-manager.thumbnails.directory', '.thumbnails'), '/');
    }

    protected function isEnabled(): bool
    {
        return (bool) config('filament-file-manager.thumbnails.enabled', true);
    }

    protected function resolveUrl(string $disk, string $thumbnailPath): ?string
    {
        try {
            if (config("filesystems.disks.{$disk}.visibility") === 'public') {
                return Storage::disk($disk)->url($thumbnailPath);
            }

            return null;
        } catch (\Throwable $e) {
            Log::warning("Failed to resolve thumbnail URL for {$disk}:{$thumbnailPath}", [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
