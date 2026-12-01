<?php

namespace App\Services;

use App\Models\News;
use App\Models\Review;
use App\Models\Student;
use App\Models\Teacher;

class MediaReferences
{
    public static function isUsed(string $path): bool
    {
        return Teacher::where('image', $path)->orWhere('camp_image', $path)->exists()
            || News::where('image', $path)->exists()
            || Student::withTrashed()->where('photo', $path)->exists()
            || Review::where('poster', $path)->orWhere('video', $path)->exists();
    }
}
