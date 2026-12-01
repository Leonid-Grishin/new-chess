<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampGallerySlider;
use App\Models\CampLocationSlider;
use App\Models\ClubCampBlock;
use App\Models\ClubOnlineBlock;
use App\Models\ClubSliderImage;
use App\Models\News;
use App\Models\Promo;
use App\Models\Review;
use App\Models\SchoolGoal;
use App\Models\SchoolSlider;
use App\Models\Student;
use App\Models\StudentGroup;
use App\Models\Teacher;

class MediaReferences
{
    public static function isUsed(string $path): bool
    {
        if (preg_match('~\Aimages/(club/slider|club/camp|location|online|promos|school/gallery|school)/([^/\\\\]+)\.(jpg|jpeg|png|webp)\z~i', $path, $parts) === 1) {
            [$directory, $name] = [$parts[1], $parts[2]];
            $used = match ($directory) {
                'club/slider' => ClubSliderImage::where('filename', $name)->exists(),
                'club/camp' => ClubCampBlock::where('image_1', $name)->orWhere('image_2', $name)->exists(),
                'location' => Address::where('image_1', $name)->orWhere('image_2', $name)->exists(),
                'online' => ClubOnlineBlock::where('image', $name)->exists(),
                'promos' => Promo::where('image', $name)->exists(),
                'school/gallery' => SchoolSlider::where('image', $name)->orWhere('image_big', $name)->exists(),
                'school' => SchoolGoal::where('image', $name)->exists() || StudentGroup::where('image', $name)->exists(),
            };
            if ($used) {
                return true;
            }
        }

        if (preg_match('~\Aimages/(camp/|club/|location/|online/|school/|promos/)~', $path) === 1 && (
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
