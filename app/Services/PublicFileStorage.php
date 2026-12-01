<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

abstract class PublicFileStorage
{
    protected string $directory;
    protected string $filenamePrefix;
    protected string $writeError;
    protected string $managedPattern;
    protected array $protectedPaths = [];

    public function store(UploadedFile $file, string $extension): string
    {
        if (!in_array($extension, ['jpg', 'mp4'], true)) {
            throw new \InvalidArgumentException('Неподдерживаемый формат загружаемого файла.');
        }

        $path = $this->directory.'/'.$this->filenamePrefix.Str::uuid().'.'.$extension;
        try {
            if ($file->storeAs($this->directory, basename($path), 'public') === false) {
                throw new RuntimeException($this->writeError);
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
                Log::warning('Не удалось удалить загруженный файл', ['path' => $path]);
            }
        } catch (Throwable $exception) {
            Log::warning('Ошибка удаления загруженного файла', ['path' => $path, 'exception' => $exception]);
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
            Log::warning('Ошибка очистки старого загруженного файла', ['path' => $path, 'exception' => $exception]);
        }
    }

    private function isManagedFile(string $path): bool
    {
        return !in_array(strtolower($path), $this->protectedPaths, true)
            && preg_match($this->managedPattern, $path) === 1;
    }
}
