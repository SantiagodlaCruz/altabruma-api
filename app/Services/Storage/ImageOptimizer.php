<?php

declare(strict_types=1);

namespace App\Services\Storage;

use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Optimiza imágenes subidas a formato WebP usando GD nativo de PHP
 * (sin dependencias externas ni APIs de terceros).
 *
 * - Corrige orientación EXIF en fotos JPEG tomadas desde móvil.
 * - Preserva transparencia en PNG/WebP y convierte PNG indexados a truecolor.
 * - Redimensiona sin hacer upscale según la colección.
 * - Ignora PDFs y formatos no soportados (devuelve null para guardar el original).
 */
class ImageOptimizer
{
    private const MAX_PIXELS = 40_000_000;

    /**
     * @return array{temp_path: string, extension: string, mime_type: string, size_bytes: int}|null
     */
    public function optimizeToTempWebp(UploadedFile $file, string $collection): ?array
    {
        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            return null;
        }

        $sourcePath = $file->getRealPath();
        if (! is_string($sourcePath) || $sourcePath === '' || ! is_file($sourcePath)) {
            return null;
        }

        $imageInfo = @getimagesize($sourcePath);
        if (! is_array($imageInfo)) {
            return null;
        }

        [$width, $height, $imageType] = $imageInfo;
        if ($width <= 0 || $height <= 0 || ($width * $height) > self::MAX_PIXELS) {
            return null;
        }

        $sourceImage = match ($imageType) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default => false,
        };

        if ($sourceImage === false) {
            return null;
        }

        $tempPath = null;
        $targetImage = null;

        try {
            if ($imageType === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
                $sourceImage = $this->applyExifOrientation($sourceImage, $sourcePath);
                $width = imagesx($sourceImage);
                $height = imagesy($sourceImage);
            }

            if (! imageistruecolor($sourceImage) && function_exists('imagepalettetotruecolor')) {
                imagepalettetotruecolor($sourceImage);
            }

            if ($imageType === IMAGETYPE_PNG || $imageType === IMAGETYPE_WEBP) {
                imagealphablending($sourceImage, false);
                imagesavealpha($sourceImage, true);
            }

            $profile = $this->resolveProfile($collection);
            $maxDimension = $profile['max_dimension'];
            $quality = $profile['quality'];

            $largestSide = max($width, $height);
            $wasResized = $largestSide > $maxDimension;

            if ($wasResized) {
                $ratio = $maxDimension / $largestSide;
                $targetWidth = max(1, (int) round($width * $ratio));
                $targetHeight = max(1, (int) round($height * $ratio));

                $targetImage = imagecreatetruecolor($targetWidth, $targetHeight);
                if ($targetImage === false) {
                    return null;
                }

                imagealphablending($targetImage, false);
                imagesavealpha($targetImage, true);
                $transparent = imagecolorallocatealpha($targetImage, 0, 0, 0, 127);
                if ($transparent !== false) {
                    imagefilledrectangle($targetImage, 0, 0, $targetWidth, $targetHeight, $transparent);
                }

                imagecopyresampled(
                    $targetImage,
                    $sourceImage,
                    0,
                    0,
                    0,
                    0,
                    $targetWidth,
                    $targetHeight,
                    $width,
                    $height
                );
            } else {
                $targetImage = $sourceImage;
            }

            $tempFile = tempnam(sys_get_temp_dir(), 'alt_webp_');
            if (! is_string($tempFile) || $tempFile === '') {
                return null;
            }
            $tempPath = $tempFile;

            $saved = @imagewebp($targetImage, $tempPath, $quality);
            if (! $saved || ! is_file($tempPath)) {
                @unlink($tempPath);

                return null;
            }

            clearstatcache(true, $tempPath);
            $newSize = filesize($tempPath);
            $originalSize = $file->getSize();

            if ($newSize === false || $newSize <= 0) {
                @unlink($tempPath);

                return null;
            }

            // Si ya era WebP, no se redimensionó y el resultado no ahorra espacio, conservar el original.
            if (
                $imageType === IMAGETYPE_WEBP
                && ! $wasResized
                && is_int($originalSize)
                && $newSize >= $originalSize
            ) {
                @unlink($tempPath);

                return null;
            }

            return [
                'temp_path' => $tempPath,
                'extension' => 'webp',
                'mime_type' => 'image/webp',
                'size_bytes' => $newSize,
            ];
        } catch (Throwable) {
            if ($tempPath !== null && is_file($tempPath)) {
                @unlink($tempPath);
            }

            return null;
        } finally {
            unset($targetImage, $sourceImage);
        }
    }

    /**
     * @return array{max_dimension: int, quality: int}
     */
    private function resolveProfile(string $collection): array
    {
        return match ($collection) {
            'avatar' => ['max_dimension' => 512, 'quality' => 82],
            'payment_receipt' => ['max_dimension' => 1600, 'quality' => 84],
            default => ['max_dimension' => 1600, 'quality' => 82],
        };
    }

    private function applyExifOrientation(\GdImage $image, string $sourcePath): \GdImage
    {
        $exif = @exif_read_data($sourcePath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return match ($orientation) {
            2 => $this->flipImage($image, IMG_FLIP_HORIZONTAL),
            3 => $this->rotateImage($image, 180),
            4 => $this->flipImage($image, IMG_FLIP_VERTICAL),
            5 => $this->flipImage($this->rotateImage($image, -90), IMG_FLIP_HORIZONTAL),
            6 => $this->rotateImage($image, -90),
            7 => $this->flipImage($this->rotateImage($image, 90), IMG_FLIP_HORIZONTAL),
            8 => $this->rotateImage($image, 90),
            default => $image,
        };
    }

    private function rotateImage(\GdImage $image, int $angle): \GdImage
    {
        $rotated = @imagerotate($image, $angle, 0);

        return $rotated instanceof \GdImage ? $rotated : $image;
    }

    private function flipImage(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }
}
