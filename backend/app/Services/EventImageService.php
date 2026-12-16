<?php

namespace App\Services;

use App\Models\Event;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class EventImageService
{
    private const DISK = 'public';

    private const DIRECTORY = 'events/uploads';

    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function store(UploadedFile $image): string
    {
        $mime = @getimagesize($image->getRealPath())['mime'] ?? null;
        $extension = self::MIME_EXTENSIONS[$mime] ?? null;

        if ($extension === null) {
            throw new RuntimeException('Unsupported event image MIME type.');
        }

        $path = Storage::disk(self::DISK)->putFileAs(
            self::DIRECTORY,
            $image,
            (string) Str::uuid().".{$extension}"
        );

        if ($path === false) {
            throw new RuntimeException('Unable to store event image.');
        }

        return $path;
    }

    public function delete(string $path): bool
    {
        if (! $this->isManagedPath($path)) {
            return true;
        }

        return Storage::disk(self::DISK)->delete($path);
    }

    public function deleteIfUnused(string $path): bool
    {
        if (! $this->isManagedPath($path) || Event::query()->where('image_path', $path)->exists()) {
            return true;
        }

        return Storage::disk(self::DISK)->delete($path);
    }

    public function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (filter_var($path, FILTER_VALIDATE_URL) !== false) {
            return $path;
        }

        if (
            str_starts_with($path, '/')
            || str_contains($path, '\\')
            || preg_match('/(?:^|\/)\.\.(?:\/|$)/', $path) === 1
        ) {
            return null;
        }

        return Storage::disk(self::DISK)->url($path);
    }

    private function isManagedPath(string $path): bool
    {
        return preg_match(
            '#^'.preg_quote(self::DIRECTORY, '#').'/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.(?:jpg|png|webp)$#',
            $path
        ) === 1;
    }
}
