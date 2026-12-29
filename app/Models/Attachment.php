<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'collection',
        'disk',
        'path',
        'original_filename',
        'mime_type',
        'size_bytes',
        'visibility',
        'uploaded_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function urlCacheKey(): string
    {
        return "attachment_url:{$this->id}:{$this->disk}:{$this->path}";
    }

    /**
     * URL estable y cacheable para leer el archivo:
     * - Disco público en R2 con R2_URL configurado: URL directa permanente.
     * - Disco local ("public"): URL normal.
     * - Objetos en R2 con URL firmada: cacheados en ventanas amplias para que el
     *   navegador reutilice su caché en lugar de re-descargar en cada recarga.
     */
    public function url(?int $ttlMinutes = null): string
    {
        $disk = Storage::disk($this->disk);

        if ($this->disk !== 'r2') {
            return $disk->url($this->path);
        }

        if ($this->visibility === 'public' && ! empty(config('filesystems.disks.r2.url'))) {
            return $disk->url($this->path);
        }

        $isReceipt = $this->collection === 'payment_receipt';
        $effectiveTtl = $ttlMinutes ?? ($isReceipt ? 60 : 360);
        $cacheMinutes = max(1, $isReceipt ? min(45, $effectiveTtl - 15) : min(300, $effectiveTtl - 60));

        return Cache::remember(
            $this->urlCacheKey(),
            now()->addMinutes($cacheMinutes),
            function () use ($disk, $effectiveTtl): string {
                if (method_exists($disk, 'temporaryUrl')) {
                    try {
                        return $disk->temporaryUrl($this->path, now()->addMinutes($effectiveTtl));
                    } catch (\Throwable) {
                        // El driver no soporta URLs firmadas -> fallback a URL directa.
                    }
                }

                return $disk->url($this->path);
            }
        );
    }
}
