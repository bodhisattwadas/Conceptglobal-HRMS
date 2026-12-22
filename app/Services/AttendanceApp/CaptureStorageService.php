<?php

namespace App\Services\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Models\AttendanceCapture;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CaptureStorageService
{
    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Strictly validate, strip metadata, normalize to JPEG, and persist privately.
     * Supports Imagick (cPanel PHP 8.4) and GD (local dev fallback).
     *
     * @return array{disk: string, storage_key: string, sha256: string, mime: string, bytes: int, width: int, height: int}
     */
    public function storeNormalized(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new AttendanceAppException(
                'PHOTO_INVALID',
                'The uploaded photo could not be read. Please retake and try again.',
                422
            );
        }

        $maxBytes = ((int) config('attendance_app.photo.max_upload_kb', 2048)) * 1024;
        $size = (int) $file->getSize();

        if ($size <= 0) {
            throw new AttendanceAppException('PHOTO_INVALID', 'Photo upload is empty.', 422);
        }

        if ($size > $maxBytes) {
            throw new AttendanceAppException(
                'PHOTO_TOO_LARGE',
                'Photo exceeds the maximum allowed upload size.',
                413
            );
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || ! is_file($realPath)) {
            throw new AttendanceAppException('PHOTO_INVALID', 'Temporary photo upload is unavailable.', 422);
        }

        $detectedMime = $this->detectMime($realPath);
        if (! in_array($detectedMime, self::ALLOWED_MIMES, true)) {
            throw new AttendanceAppException(
                'PHOTO_TYPE_UNSUPPORTED',
                'Only JPEG, PNG, or WebP live camera photos are supported.',
                415
            );
        }

        $dimensions = @getimagesize($realPath);
        if (! is_array($dimensions) || ($dimensions[0] ?? 0) < 32 || ($dimensions[1] ?? 0) < 32) {
            throw new AttendanceAppException('PHOTO_INVALID', 'Invalid or corrupted image file.', 422);
        }

        $maxDim = (int) config('attendance_app.photo.max_dimension_px', 2048);
        if ((int) $dimensions[0] > $maxDim || (int) $dimensions[1] > $maxDim) {
            throw new AttendanceAppException(
                'PHOTO_INVALID',
                "Image dimensions exceed the maximum allowed {$maxDim}x{$maxDim} px limit.",
                422
            );
        }

        $normalized = $this->reencodeAsJpeg($realPath, $detectedMime);
        $disk = (string) config('attendance_app.photo.disk', 'local');
        $basePath = trim((string) config('attendance_app.photo.base_path', 'attendance-captures'), '/');
        $uuid = (string) Str::uuid();
        $stagingKey = "{$basePath}/staging/{$uuid}.jpg";
        $finalKey = sprintf('%s/verified/%s/%s.jpg', $basePath, Carbon::now('UTC')->format('Y/m'), $uuid);

        $filesystem = Storage::disk($disk);

        if (! $filesystem->put($stagingKey, $normalized['binary'])) {
            throw new AttendanceAppException(
                'SERVER_ERROR',
                'Could not save attendance photo to private storage.',
                500
            );
        }

        if (! $filesystem->move($stagingKey, $finalKey) || ! $filesystem->exists($finalKey)) {
            $this->deleteSafely($disk, $stagingKey);
            $this->deleteSafely($disk, $finalKey);

            throw new AttendanceAppException(
                'SERVER_ERROR',
                'Could not finalize attendance photo in private storage.',
                500
            );
        }

        return [
            'disk' => $disk,
            'storage_key' => $finalKey,
            'sha256' => hash('sha256', $normalized['binary']),
            'mime' => 'image/jpeg',
            'bytes' => strlen($normalized['binary']),
            'width' => $normalized['width'],
            'height' => $normalized['height'],
        ];
    }

    public function deleteSafely(string $disk, string $key): bool
    {
        try {
            $fs = Storage::disk($disk);
            if (! $fs->exists($key)) {
                return true;
            }

            return $fs->delete($key);
        } catch (Throwable $e) {
            Log::warning('Failed to delete private attendance capture file.', [
                'disk' => $disk,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function streamPrivateResponse(AttendanceCapture $capture): StreamedResponse
    {
        if ($capture->purged_at !== null) {
            throw new AttendanceAppException(
                'RESOURCE_NOT_FOUND',
                'This attendance photo has been purged under the retention policy.',
                404
            );
        }

        $fs = Storage::disk($capture->storage_disk);
        if (! $fs->exists($capture->storage_key)) {
            throw new AttendanceAppException(
                'RESOURCE_NOT_FOUND',
                'Attendance photo file is unavailable.',
                404
            );
        }

        return response()->stream(function () use ($fs, $capture): void {
            $stream = $fs->readStream($capture->storage_key);
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $capture->mime ?: 'image/jpeg',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="capture-'.$capture->id.'.jpg"',
        ]);
    }

    private function detectMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);

        return is_string($mime) ? strtolower(trim($mime)) : '';
    }

    /**
     * @return array{binary: string, width: int, height: int}
     */
    private function reencodeAsJpeg(string $path, string $mime): array
    {
        $targetEdge = (int) config('attendance_app.photo.target_max_edge_px', 720);
        $quality = (int) config('attendance_app.photo.jpeg_quality', 82);

        if (extension_loaded('imagick') && class_exists(\Imagick::class)) {
            try {
                return $this->reencodeWithImagick($path, $targetEdge, $quality);
            } catch (AttendanceAppException $e) {
                if (! extension_loaded('gd')) {
                    throw $e;
                }
            }
        }

        if (extension_loaded('gd')) {
            return $this->reencodeWithGd($path, $mime, $targetEdge, $quality);
        }

        throw new AttendanceAppException(
            'SERVER_ERROR',
            'Server image processing extension (Imagick or GD) is unavailable.',
            500
        );
    }

    /**
     * @return array{binary: string, width: int, height: int}
     */
    private function reencodeWithImagick(string $path, int $targetEdge, int $quality): array
    {
        try {
            $rawBytes = @file_get_contents($path);
            if (! is_string($rawBytes) || $rawBytes === '') {
                throw new AttendanceAppException('PHOTO_INVALID', 'Unable to read uploaded photo.', 422);
            }

            $imagick = new \Imagick;
            $imagick->readImageBlob($rawBytes);
            $imagick->setIteratorIndex(0);

            if (method_exists($imagick, 'autoOrient')) {
                $imagick->autoOrient();
            }

            $width = $imagick->getImageWidth();
            $height = $imagick->getImageHeight();

            if ($width > $targetEdge || $height > $targetEdge) {
                $imagick->thumbnailImage($targetEdge, $targetEdge, true, false);
                $width = $imagick->getImageWidth();
                $height = $imagick->getImageHeight();
            }

            $imagick->stripImage();
            $imagick->setImageFormat('jpeg');
            $imagick->setImageCompression(\Imagick::COMPRESSION_JPEG);
            $imagick->setImageCompressionQuality($quality);

            $binary = $imagick->getImageBlob();
            $imagick->clear();
            $imagick->destroy();

            if (! is_string($binary) || $binary === '') {
                throw new AttendanceAppException('PHOTO_INVALID', 'Unable to normalize image.', 422);
            }

            return [
                'binary' => $binary,
                'width' => $width,
                'height' => $height,
            ];
        } catch (AttendanceAppException $e) {
            throw $e;
        } catch (Throwable) {
            throw new AttendanceAppException(
                'PHOTO_INVALID',
                'The uploaded file is not a valid decodable image.',
                422
            );
        }
    }

    /**
     * @return array{binary: string, width: int, height: int}
     */
    private function reencodeWithGd(string $path, string $mime, int $targetEdge, int $quality): array
    {
        $source = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };

        if ($source === false) {
            throw new AttendanceAppException(
                'PHOTO_INVALID',
                'The uploaded file is not a valid decodable image.',
                422
            );
        }

        $origWidth = imagesx($source);
        $origHeight = imagesy($source);

        $scale = min(1.0, $targetEdge / max($origWidth, $origHeight));
        $newWidth = max(1, (int) round($origWidth * $scale));
        $newHeight = max(1, (int) round($origHeight * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if ($canvas === false) {
            imagedestroy($source);
            throw new AttendanceAppException('SERVER_ERROR', 'Failed to allocate image buffer.', 500);
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $origWidth, $origHeight);

        ob_start();
        $ok = imagejpeg($canvas, null, $quality);
        $binary = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($source);

        if (! $ok || ! is_string($binary) || $binary === '') {
            throw new AttendanceAppException('PHOTO_INVALID', 'Failed to encode normalized JPEG.', 422);
        }

        return [
            'binary' => $binary,
            'width' => $newWidth,
            'height' => $newHeight,
        ];
    }
}
