<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Instituição financeira (global, dado público). */
class Bank extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name', 'segment'];
}
