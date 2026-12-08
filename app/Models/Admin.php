<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

final class Admin extends Model
{
    use HasApiTokens;
    use HasFactory;
    use Notifiable;
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'image',
        'otp',
        // 'fcm_token',
    ];

    public function routeNotificationForFcm()
    {
        return $this->fcm_token;
    }
    protected $hidden = [
        'password',
        'remember_token',
    ];
    protected $casts = [
        'password' => 'hashed',
    ];
}
