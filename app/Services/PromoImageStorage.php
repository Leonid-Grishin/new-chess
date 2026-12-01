<?php

namespace App\Services;

class PromoImageStorage extends NamedImageStorage
{
    protected string $directory = 'images/promos';
    protected string $extension = 'png';
    protected array $alternativeExtensions = ['jpg', 'jpeg'];

    protected function readImage(string $source): \GdImage|false
    {
        $image = imagecreatefrompng($source);
        if ($image !== false) {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        return $image;
    }
}
