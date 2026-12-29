<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Punto único para subir y borrar archivos en cualquier parte de la app
 * (fotos de perfil, equipo, inventario, comprobantes de pago, lo que siga).
 * Sube al disco "r2" (Cloudflare R2) cuando hay credenciales completas;
 * si no, cae al disco "public" local para desarrollo sin bucket.
 */
class AttachmentService
{
    public function __construct(
        private readonly ImageOptimizer $imageOptimizer = new ImageOptimizer()
    ) {}

    public function isLiveConfigured(): bool
    {
        return ! empty(config('filesystems.disks.r2.key'))
            && ! empty(config('filesystems.disks.r2.secret'))
            && ! empty(config('filesystems.disks.r2.bucket'))
            && ! empty(config('filesystems.disks.r2.endpoint'));
    }

    public function resolveDisk(): string
    {
        return $this->isLiveConfigured() ? 'r2' : 'public';
    }

    /**
     * @param  Model&\App\Models\Concerns\HasAttachments  $attachable
     */
    public function store(
        UploadedFile $file,
        Model $attachable,
        string $collection,
        bool $replace = false,
        string $visibility = 'private',
        ?int $uploadedByUserId = null
    ): Attachment {
        // Guardar referencia de los adjuntos anteriores para borrarlos SOLO después
        // de confirmar que el nuevo archivo se subió y registró correctamente.
        $previous = $replace ? $attachable->attachmentsIn($collection)->get() : collect();

        $disk = $this->resolveDisk();
        $directory = $this->buildDirectory($attachable, $collection);

        // Si es una imagen compatible, se redimensiona y convierte a WebP en un temporal.
        // Los PDFs, SVG u otros formatos devuelven null y se almacenan intactos.
        $optimized = $this->imageOptimizer->optimizeToTempWebp($file, $collection);

        try {
            if ($optimized !== null) {
                $extension = $optimized['extension'];
                $mimeType = $optimized['mime_type'];
                $sizeBytes = $optimized['size_bytes'];
                $filename = Str::uuid()->toString() . '.' . $extension;
                $path = "{$directory}/{$filename}";

                $stream = fopen($optimized['temp_path'], 'rb');
                if (! is_resource($stream)) {
                    throw new RuntimeException('No se pudo leer la imagen optimizada para subirla al almacenamiento.');
                }

                try {
                    $stored = Storage::disk($disk)->put($path, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                if (! $stored) {
                    throw new RuntimeException('No se pudo almacenar la imagen optimizada en el almacenamiento configurado.');
                }
            } else {
                // Detectar extensión y MIME desde el contenido binario real, no desde headers del cliente.
                $detectedExt = strtolower((string) ($file->extension() ?: $file->guessExtension() ?: ''));
                if ($detectedExt === 'jpeg') {
                    $detectedExt = 'jpg';
                }
                $extension = $detectedExt !== ''
                    ? $detectedExt
                    : (preg_replace('/[^a-z0-9]/', '', strtolower($file->getClientOriginalExtension())) ?: 'bin');

                $mimeType = $file->getMimeType() ?: $file->getClientMimeType();
                $sizeBytes = $file->getSize();
                $filename = Str::uuid()->toString() . '.' . $extension;

                // storeAs() transmite el archivo en streaming desde el temporal de subida
                // hacia el disco; nunca carga el contenido completo en memoria de PHP.
                $path = $file->storeAs($directory, $filename, $disk);

                if (! is_string($path) || $path === '') {
                    throw new RuntimeException('No se pudo almacenar el archivo en el almacenamiento configurado.');
                }
            }
        } finally {
            if ($optimized !== null && is_file($optimized['temp_path'])) {
                @unlink($optimized['temp_path']);
            }
        }

        $attachment = $attachable->attachments()->create([
            'collection' => $collection,
            'disk' => $disk,
            'path' => $path,
            'original_filename' => $file->getClientOriginalName(),
            'mime_type' => $mimeType,
            'size_bytes' => $sizeBytes,
            'visibility' => $visibility,
            'uploaded_by_user_id' => $uploadedByUserId,
        ]);

        foreach ($previous as $oldAttachment) {
            $this->delete($oldAttachment);
        }

        return $attachment;
    }

    public function delete(Attachment $attachment): void
    {
        Cache::forget($attachment->urlCacheKey());

        try {
            Storage::disk($attachment->disk)->delete($attachment->path);
        } catch (Throwable $e) {
            Log::warning('No se pudo eliminar el objeto remoto del almacenamiento', [
                'attachment_id' => $attachment->id,
                'disk' => $attachment->disk,
                'path' => $attachment->path,
                'error' => $e->getMessage(),
            ]);
        }

        $attachment->delete();
    }

    /**
     * @param  Model&\App\Models\Concerns\HasAttachments  $attachable
     */
    private function buildDirectory(Model $attachable, string $collection): string
    {
        $type = Str::snake(class_basename($attachable));

        return "{$collection}/{$type}/{$attachable->getKey()}";
    }
}
