<?php

namespace App\Services;

class ReviewFileStorage extends PublicFileStorage
{
    protected string $directory = 'video';
    protected string $filenamePrefix = 'review-';
    protected string $writeError = 'Не удалось сохранить файл отзыва.';

    protected string $managedPattern = '~\Avideo/[^/\\\\]+\.(jpg|jpeg|mp4)\z~i';
    protected array $protectedPaths = ['video/poster.jpg', 'video/video.mp4', 'video/video-prev.mp4', 'video/main-video.mp4'];
}
