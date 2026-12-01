<?php

namespace App\Services;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MainVideoStorage
{
    private const ASSETS = [
        'poster' => ['target' => 'poster.jpg', 'variants' => ['poster.jpg', 'poster.jpeg', 'poster.png', 'poster.webp']],
        'video' => ['target' => 'video.mp4', 'variants' => ['video.mp4', 'video.webm', 'video.ogg']],
        'video_prev' => ['target' => 'video-prev.mp4', 'variants' => ['video-prev.mp4', 'video-prev.webm', 'video-prev.ogg']],
    ];

    public function __construct(private Filesystem $files)
    {
    }

    /** @param array<string, UploadedFile> $uploads */
    public function replace(array $uploads): void
    {
        $assets = array_intersect_key(self::ASSETS, $uploads);
        if ($assets === []) {
            return;
        }

        $directory = public_path('video');
        // Staging on the destination filesystem allows rename to replace each file directly.
        $stage = $directory.'/.main-video-'.Str::uuid();
        $lock = null;
        $backups = [];
        $touched = [];
        $keepBackups = false;

        try {
            $this->files->ensureDirectoryExists($stage.'/new', 0755, true);
            $this->files->ensureDirectoryExists($stage.'/backup', 0755, true);
            foreach ($assets as $field => $asset) {
                $this->copyFile($uploads[$field]->getPathname(), $stage.'/new/'.$asset['target']);
            }

            $lock = $this->acquireLock($directory);
            foreach ($assets as $asset) {
                foreach ($asset['variants'] as $name) {
                    if ($this->files->isFile($directory.'/'.$name)) {
                        $this->copyFile($directory.'/'.$name, $stage.'/backup/'.$name);
                        $backups[$name] = $stage.'/backup/'.$name;
                    }
                }
            }

            foreach ($assets as $asset) {
                $touched[] = $asset['target'];
                $this->moveFile($stage.'/new/'.$asset['target'], $directory.'/'.$asset['target']);
            }

            foreach ($assets as $asset) {
                foreach ($asset['variants'] as $name) {
                    if ($name !== $asset['target'] && $this->files->isFile($directory.'/'.$name)) {
                        $touched[] = $name;
                        $this->deleteFile($directory.'/'.$name);
                    }
                }
            }
        } catch (Throwable $exception) {
            $failures = $this->restore($directory, $touched, $backups);
            if ($failures !== []) {
                $keepBackups = true;
                Log::critical('Не удалось полностью восстановить главный видеоблок', [
                    'backup_directory' => $stage.'/backup',
                    'failures' => $failures,
                    'exception' => $exception,
                ]);
            }

            throw $exception;
        } finally {
            if (!$keepBackups) {
                $this->cleanup($stage, $directory);
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    protected function copyFile(string $source, string $destination): void
    {
        if (!$this->files->copy($source, $destination)) {
            throw new RuntimeException('Не удалось скопировать файл видеоблока.');
        }
        clearstatcache(true, $destination);
        if ($this->files->size($source) !== $this->files->size($destination)) {
            throw new RuntimeException('Файл видеоблока скопирован не полностью.');
        }
    }

    protected function moveFile(string $source, string $destination): void
    {
        if (!$this->files->move($source, $destination)) {
            throw new RuntimeException('Не удалось заменить файл видеоблока.');
        }
    }

    protected function deleteFile(string $path): void
    {
        if (!$this->files->delete($path)) {
            throw new RuntimeException('Не удалось удалить старый файл видеоблока.');
        }
    }

    private function acquireLock(string $directory)
    {
        // Keep the lock file: removing it could let another request lock a different inode.
        $lock = fopen($directory.'/.main-video.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Не удалось открыть блокировку видеоблока.');
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException('Не удалось заблокировать обновление видеоблока.');
        }

        return $lock;
    }

    private function restore(string $directory, array $touched, array $backups): array
    {
        $failures = [];
        foreach (array_reverse(array_unique($touched)) as $name) {
            try {
                if (isset($backups[$name])) {
                    $this->moveFile($backups[$name], $directory.'/'.$name);
                } elseif ($this->files->isFile($directory.'/'.$name)) {
                    $this->deleteFile($directory.'/'.$name);
                }
            } catch (Throwable $exception) {
                $failures[$name] = $exception->getMessage();
            }
        }

        return $failures;
    }

    private function cleanup(string $stage, string $directory): void
    {
        if (!$this->files->isDirectory($stage)) {
            return;
        }

        // Recursive cleanup is limited to this request's own staging directory.
        $resolvedStage = realpath($stage);
        $resolvedDirectory = realpath($directory);
        if ($resolvedStage === false || $resolvedDirectory === false || is_link($stage)
            || dirname($resolvedStage) !== $resolvedDirectory
            || preg_match('/\A\.main-video-[a-f0-9-]{36}\z/', basename($resolvedStage)) !== 1) {
            Log::warning('Не удалось проверить временную папку видеоблока', ['path' => $stage]);
            return;
        }

        try {
            if (!$this->files->deleteDirectory($resolvedStage)) {
                Log::warning('Не удалось очистить временные файлы видеоблока', ['path' => $stage]);
            }
        } catch (Throwable $exception) {
            Log::warning('Ошибка очистки временных файлов видеоблока', ['path' => $stage, 'exception' => $exception]);
        }
    }
}
