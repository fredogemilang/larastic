<?php

namespace App\Services;

use App\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

class MediaUploadService
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'];

    /**
     * Validate uploaded files with per-type size limits:
     * - Images: max 1MB (configurable via static-cms.media.max_image_upload_size)
     * - Non-image files: max 50MB (configurable via static-cms.media.max_upload_size)
     *
     * @param array<int, UploadedFile> $uploads
     * @param array<int, string> $allowedExtensions
     */
    public function validateUploads(array $uploads, array $allowedExtensions): void
    {
        $maxImageKb = (int) config('static-cms.media.max_image_upload_size', 1024);
        $maxOtherKb = (int) config('static-cms.media.max_upload_size', 51200);

        foreach ($uploads as $upload) {
            if (!$upload instanceof UploadedFile || !$upload->isValid()) {
                throw ValidationException::withMessages([
                    'uploads' => 'File gagal diunggah. Pastikan ukuran gambar maksimal ' . $this->formatLimitMb($maxImageKb) . ' dan file lain maksimal ' . $this->formatLimitMb($maxOtherKb) . '.',
                ]);
            }

            $filename = $upload->getClientOriginalName();
            $ext = strtolower($upload->getClientOriginalExtension());
            $realMime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
            $clientMime = (string) $upload->getMimeType();

            if (str_contains($realMime, 'svg') || str_contains($realMime, 'xml') || $ext === 'svg') {
                throw ValidationException::withMessages([
                    'uploads' => "File \"{$filename}\" tidak diizinkan. Format SVG/XML diblokir demi keamanan.",
                ]);
            }

            if (!in_array($ext, $allowedExtensions, true)) {
                $allowedList = strtoupper(implode(', ', $allowedExtensions));
                throw ValidationException::withMessages([
                    'uploads' => "Format file \"{$filename}\" (.{$ext}) tidak didukung. Format yang didukung: {$allowedList}.",
                ]);
            }

            $isImage = str_starts_with($realMime, 'image/')
                || str_starts_with($clientMime, 'image/')
                || in_array($ext, self::IMAGE_EXTENSIONS, true);

            $sizeBytes = (int) $upload->getSize();
            $limitKb = $isImage ? $maxImageKb : $maxOtherKb;

            if ($sizeBytes > $limitKb * 1024) {
                $actualMb = number_format($sizeBytes / 1048576, 2);
                $limitLabel = $this->formatLimitMb($limitKb);

                if ($isImage) {
                    throw ValidationException::withMessages([
                        'uploads' => "Ukuran gambar \"{$filename}\" ({$actualMb} MB) melebihi batas maksimal {$limitLabel}. Kompres atau perkecil gambar terlebih dahulu.",
                    ]);
                }

                throw ValidationException::withMessages([
                    'uploads' => "Ukuran file \"{$filename}\" ({$actualMb} MB) melebihi batas maksimal {$limitLabel}.",
                ]);
            }
        }
    }

    /**
     * Validate, optimize (if raster image), store, and persist an uploaded file.
     */
    public function storeUploadedFile(UploadedFile $upload, ?int $userId = null): ?Media
    {
        $realMime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (str_contains($realMime, 'svg') || str_contains($realMime, 'xml')) {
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

    private function formatLimitMb(int $kb): string
    {
        $mb = $kb / 1024;
        return ($mb === (float) (int) $mb ? (int) $mb : number_format($mb, 1)) . ' MB';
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
