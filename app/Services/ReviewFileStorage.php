<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ReviewFileStorage
{
    public function store(UploadedFile $file, string $extension): string
    {
        if (!in_array($extension, ['jpg', 'mp4'], true)) {
            throw new \InvalidArgumentException('Неподдерживаемый формат файла отзыва.');
        }

        $path = 'video/review-'.Str::uuid().'.'.$extension;
        try {
            if ($file->storeAs('video', basename($path), 'public') === false) {
                throw new RuntimeException('Не удалось сохранить файл отзыва.');
            }

            return $path;
        } catch (Throwable $exception) {
            $this->discard($path);
            throw $exception;
        }
    }

    public function discard(string $path): void
    {
        if (!$this->isManagedFile($path)) {
            return;
        }

        try {
            if (!Storage::disk('public')->delete($path)) {
                Log::warning('Не удалось удалить файл отзыва', ['path' => $path]);
            }
        } catch (Throwable $exception) {
            Log::warning('Ошибка удаления файла отзыва', ['path' => $path, 'exception' => $exception]);
        }
    }

    public function deleteIfUnused(?string $path): void
    {
        if ($path === null || !$this->isManagedFile($path)) {
            return;
        }

        try {
            if (!MediaReferences::isUsed($path)) {
                $this->discard($path);
            }
        } catch (Throwable $exception) {
            Log::warning('Ошибка очистки старого файла отзыва', ['path' => $path, 'exception' => $exception]);
        }
    }

    private function isManagedFile(string $path): bool
    {
        if (in_array(strtolower($path), ['video/poster.jpg', 'video/video.mp4', 'video/video-prev.mp4', 'video/main-video.mp4'], true)) {
            return false;
        }

        return preg_match('~\Avideo/[^/\\\\]+\.(jpg|jpeg|mp4)\z~i', $path) === 1;
    }
}
