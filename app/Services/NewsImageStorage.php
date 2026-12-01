<?php

namespace App\Services;

class NewsImageStorage extends JpegImageStorage
{
    protected string $directory = 'images/news';
}
