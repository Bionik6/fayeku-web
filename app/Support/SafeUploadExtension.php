<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Extension de stockage d'un fichier uploadé, déduite de son contenu réel
 * (type MIME détecté) et jamais du nom fourni par le client : un fichier
 * « facture.php » au contenu PDF est stocké en « .pdf ».
 */
class SafeUploadExtension
{
    /** @var array<string, string> */
    private const EXTENSIONS_BY_MIME = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public static function for(UploadedFile $file, string $fallback): string
    {
        return self::EXTENSIONS_BY_MIME[$file->getMimeType()] ?? $fallback;
    }
}
