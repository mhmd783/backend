<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

final class UploadFileService
{
    public static function store(UploadedFile $file, string $publicStoragePath): string
    {
        return $file->store($publicStoragePath, 'public');
    }

    public static function delete(?string $path): bool
    {
        if (!$path) {
            return false;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);

            return true;
        }

        return false;
    }
}
