<?php

namespace App\Services;

class CampIntroFileStorage extends PublicFileStorage
{
    protected string $directory = 'images/camp';
    protected string $filenamePrefix = 'intro-';
    protected string $writeError = 'Не удалось сохранить файл видеоблока лагеря.';

    // Only generated uploads are owned here; named design assets remain untouched.
    protected string $managedPattern = '~\Aimages/camp/(intro-[a-f0-9-]{36}|[a-z0-9]{40})\.(jpg|jpeg|mp4)\z~i';
}
