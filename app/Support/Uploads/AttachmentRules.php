<?php

declare(strict_types=1);

namespace App\Support\Uploads;

/**
 * Reglas de validación reutilizables por cualquier endpoint que suba archivos
 * a través de App\Services\Storage\AttachmentService, para no repetir los
 * mismos tipos/tamaños permitidos en cada FormRequest.
 */
class AttachmentRules
{
    public const MAX_EQUIPMENT_PHOTOS = 6;

    public const MAX_INVENTORY_PHOTOS = 6;

    public const MAX_ORDER_RECEIPTS = 3;

    private const PHOTO_MIMES = 'jpeg,png,webp,avif';

    private const PHOTO_MAX_KB = 5120;

    private const RECEIPT_MIMES = 'jpeg,png,webp,pdf';

    private const RECEIPT_MAX_KB = 5120;

    /**
     * @return array<int, string>
     */
    public static function photo(): array
    {
        return ['required', 'file', 'mimes:' . self::PHOTO_MIMES, 'max:' . self::PHOTO_MAX_KB];
    }

    /**
     * @return array<int, string>
     */
    public static function receipt(): array
    {
        return ['required', 'file', 'mimes:' . self::RECEIPT_MIMES, 'max:' . self::RECEIPT_MAX_KB];
    }
}
