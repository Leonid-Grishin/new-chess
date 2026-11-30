<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SiteSetting extends Model
{
    protected $fillable = ['phone'];

    public function getPhoneLinkAttribute(): string
    {
        return preg_replace('/[^0-9+]/', '', $this->phone);
    }
}
