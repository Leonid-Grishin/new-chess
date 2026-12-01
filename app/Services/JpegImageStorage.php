<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

abstract class JpegImageStorage
{
    protected string $directory;
    protected string $extension = 'jpg';
    protected array $alternativeExtensions = [];

    public function store(UploadedFile $file): string
    {
        $path = $this->directory.'/'.Str::uuid().'.'.$this->extension;
        $disk = Storage::disk('public');

        try {
            if ($file->storeAs($this->directory, basename($path), 'public') === false) {
                throw new RuntimeException('Не удалось сохранить изображение.');
            }

            $this->createWebp($disk->path($path), $disk->path($this->webpPath($path)));

            return $path;
        } catch (Throwable $exception) {
            $this->discard($path);
            throw $exception;
        }
    }

    public function discard(string $path): void
    {
        if (!$this->isManagedImage($path)) {
            return;
        }

        try {
            $files = [$path, $this->webpPath($path)];
            foreach ($this->alternativeExtensions as $extension) {
                $files[] = pathinfo($path, PATHINFO_DIRNAME).'/'.pathinfo($path, PATHINFO_FILENAME).'.'.$extension;
            }
            if (!Storage::disk('public')->delete(array_unique($files))) {
                Log::warning('Не удалось удалить изображение и WEBP', ['path' => $path]);
            }
        } catch (Throwable $exception) {
            Log::warning('Ошибка удаления изображения и WEBP', ['path' => $path, 'exception' => $exception]);
        }
    }

    public function deleteIfUnused(?string $path): void
    {
        if ($path === null || !$this->isManagedImage($path) || in_array($path, ['images/news/default-news.jpg', 'images/students/default-photo.jpg'], true)) {
            return;
        }

        try {
            if (MediaReferences::isUsed($path)) {
                return;
            }

            $this->discard($path);
        } catch (Throwable $exception) {
            Log::warning('Ошибка очистки старого изображения', ['path' => $path, 'exception' => $exception]);
        }
    }

    protected function createWebp(string $source, string $destination): void
    {
        $image = $this->readImage($source);
        if ($image === false) {
            throw new RuntimeException('Не удалось прочитать изображение.');
        }

        try {
            if (!imagewebp($image, $destination, 100) || !is_file($destination) || filesize($destination) === 0) {
                throw new RuntimeException('Не удалось создать WEBP-изображение.');
            }
        } finally {
            imagedestroy($image);
        }
    }

    protected function readImage(string $source): \GdImage|false
    {
        return imagecreatefromjpeg($source);
    }

    private function webpPath(string $path): string
    {
        return pathinfo($path, PATHINFO_DIRNAME).'/'.pathinfo($path, PATHINFO_FILENAME).'.webp';
    }

    private function isManagedImage(string $path): bool
    {
        return preg_match('~\Aimages/(teachers|news|students)/[^/\\\\]+\.(jpg|jpeg)\z~i', $path) === 1
            || preg_match('~\Aimages/camp/(location/|gallery/)?([a-f0-9-]{36}|[a-z0-9]{40}|intro-[a-f0-9-]{36})\.(jpg|jpeg)\z~i', $path) === 1
            || preg_match('~\Aimages/(club/slider|club/camp|location|online)/[a-f0-9-]{36}\.jpg\z~i', $path) === 1
            || preg_match('~\Aimages/club/slider/[0-9]{10}_[a-z0-9_-]+\.jpg\z~i', $path) === 1
            || preg_match('~\Aimages/(location/location_[12]|online/online|club/camp/camp_[12])_[a-f0-9-]{36}\.jpg\z~i', $path) === 1
            || preg_match('~\Aimages/(promos|school|school/gallery)/[a-f0-9-]{36}\.jpg\z~i', $path) === 1
            || preg_match('~\Aimages/(promos/promo|school/(school_goal|student_group)|school/gallery/school_slider(_big)?)_[a-f0-9-]{36}\.jpg\z~i', $path) === 1
            || preg_match('~\Aimages/promos/(promo_)?[a-f0-9-]{36}\.png\z~i', $path) === 1;
    }
}
