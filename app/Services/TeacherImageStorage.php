<?php

namespace App\Services;

class TeacherImageStorage extends JpegImageStorage
{
    protected string $directory = 'images/teachers';
}
