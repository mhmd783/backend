<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Work extends Model
{
    protected $fillable = [
        'device_id',
        'timer',
        'status',
    ];

    public function device()
    {
        return $this->belongsTo(Device::class);
    }
}
