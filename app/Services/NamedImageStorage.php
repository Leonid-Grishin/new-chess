<?php

namespace App\Services;

abstract class NamedImageStorage extends JpegImageStorage
{
    // Older uploads allowed PNG/JPEG originals with an extensionless database name.
    protected array $alternativeExtensions = ['jpeg', 'png'];

    public function pathFor(?string $name): ?string
    {
        if ($name === null || preg_match('~\A[a-z0-9_-]+\z~i', $name) !== 1) {
            return null;
        }

        return $this->directory.'/'.$name.'.'.$this->extension;
    }
}
