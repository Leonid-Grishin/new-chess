<?php

namespace App\Services;

class StudentImageStorage extends JpegImageStorage
{
    protected string $directory = 'images/students';
}
