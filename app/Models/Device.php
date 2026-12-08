<?php

namespace App\Models;

use App\Models\User;
use App\Models\Work;
use Illuminate\Database\Eloquent\Model;

class Device extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'device_number',
        'status',
        'connection',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function works()
    {
        return $this->hasMany(Work::class);
    }
}
