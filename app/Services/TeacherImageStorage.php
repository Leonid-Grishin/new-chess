<?php

namespace App\Services;

use App\Models\News;
use App\Models\Teacher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TeacherImageStorage
{
    public function store(UploadedFile $file): string
    {
        $path = 'images/teachers/'.Str::uuid().'.jpg';
        $disk = Storage::disk('public');

        try {
            if ($file->storeAs('images/teachers', basename($path), 'public') === false) {
                throw new RuntimeException('Не удалось сохранить фотографию преподавателя.');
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
            if (!Storage::disk('public')->delete([$path, $this->webpPath($path)])) {
                Log::warning('Не удалось удалить фотографии преподавателя', ['path' => $path]);
            }
        } catch (Throwable $exception) {
            Log::warning('Ошибка удаления фотографий преподавателя', ['path' => $path, 'exception' => $exception]);
        }
    }

    public function deleteIfUnused(?string $path): void
    {
        if ($path === null || !$this->isManagedImage($path) || $path === 'images/news/default-news.jpg') {
            return;
        }

        try {
            if (Teacher::where('image', $path)->orWhere('camp_image', $path)->exists()) {
                return;
            }
            if (str_starts_with($path, 'images/news/') && News::where('image', $path)->exists()) {
                return;
            }

            $this->discard($path);
        } catch (Throwable $exception) {
            Log::warning('Ошибка очистки старой фотографии преподавателя', ['path' => $path, 'exception' => $exception]);
        }
    }

    protected function createWebp(string $source, string $destination): void
    {
        $image = imagecreatefromjpeg($source);
        if ($image === false) {
            throw new RuntimeException('Не удалось прочитать фотографию преподавателя.');
        }

        try {
            if (!imagewebp($image, $destination, 100) || !is_file($destination) || filesize($destination) === 0) {
                throw new RuntimeException('Не удалось создать WEBP-фотографию преподавателя.');
            }
        } finally {
            imagedestroy($image);
        }
    }

    private function webpPath(string $path): string
    {
        return pathinfo($path, PATHINFO_DIRNAME).'/'.pathinfo($path, PATHINFO_FILENAME).'.webp';
    }

    private function isManagedImage(string $path): bool
    {
        return preg_match('~\Aimages/(teachers|news)/[^/\\\\]+\.(jpg|jpeg)\z~i', $path) === 1;
    }
}
