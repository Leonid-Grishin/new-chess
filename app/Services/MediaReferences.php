<?php

namespace App\Services;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampGallerySlider;
use App\Models\CampLocationSlider;
use App\Models\News;
use App\Models\Review;
use App\Models\Student;
use App\Models\Teacher;

class MediaReferences
{
    public static function isUsed(string $path): bool
    {
        if (str_starts_with($path, 'images/camp/') && (
            Camp::where('intro_video_poster', $path)->orWhere('intro_video_short', $path)->orWhere('intro_video_big', $path)->exists()
            || CampAboutFeature::where('features_image', $path)->exists()
            || CampLocationSlider::where('image_prev', $path)->orWhere('image_big', $path)->exists()
            || CampGallerySlider::where('image_prev', $path)->orWhere('image_big', $path)->exists()
        )) {
            return true;
        }

        return Teacher::where('image', $path)->orWhere('camp_image', $path)->exists()
            || News::where('image', $path)->exists()
            || Student::withTrashed()->where('photo', $path)->exists()
            || Review::where('poster', $path)->orWhere('video', $path)->exists();
    }
}
