<?php

namespace App\Services;

use App\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

class MediaUploadService
{
    /**
     * Validate, optimize (if raster image), store, and persist an uploaded file.
     */
    public function storeUploadedFile(UploadedFile $upload, ?int $userId = null): ?Media
    {
        $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (str_contains((string) $realMime, 'svg') || str_contains((string) $realMime, 'xml')) {
            return null;
        }

        $mime = $upload->getMimeType();
        $filename = $upload->getClientOriginalName();
        $size = $upload->getSize();
        $width = null;
        $height = null;
        $path = '';

        $shouldOptimize = str_starts_with((string) $mime, 'image/')
            && !in_array($mime, ['image/svg+xml', 'image/gif'], true);

        if ($shouldOptimize) {
            try {
                $manager = new ImageManager(new Driver());
                $image = $manager->decodePath($upload->getRealPath());

                $width = $image->width();
                $height = $image->height();

                if ($width > 1920) {
                    $image->scaleDown(width: 1920);
                    $width = $image->width();
                    $height = $image->height();
                }

                $encoded = $image->encode(new WebpEncoder(quality: 80));
                $filename = pathinfo($filename, PATHINFO_FILENAME) . '.webp';
                $mime = 'image/webp';
                $path = 'media/' . date('Y/m') . '/' . uniqid() . '_' . $filename;

                Storage::disk('public')->put($path, (string) $encoded);
                $size = strlen((string) $encoded);
            } catch (\Throwable $e) {
                $path = $upload->store('media/' . date('Y/m'), 'public');
                [$width, $height] = $this->readDimensions($upload->getRealPath());
            }
        } else {
            $path = $upload->store('media/' . date('Y/m'), 'public');
            if (str_starts_with((string) $mime, 'image/')) {
                [$width, $height] = $this->readDimensions($upload->getRealPath());
            }
        }

        return Media::create([
            'filename' => $filename,
            'disk' => 'public',
            'path' => $path,
            'mime_type' => $mime,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'uploaded_by' => $userId ?? auth()->id(),
        ]);
    }

    private function readDimensions(string $realPath): array
    {
        try {
            $imageSize = getimagesize($realPath);
            if ($imageSize) {
                return [$imageSize[0], $imageSize[1]];
            }
        } catch (\Throwable $e) {
            // Skip unreadable image dimensions
        }

        return [null, null];
    }
}
