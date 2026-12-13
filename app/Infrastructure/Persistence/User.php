<?php

namespace App\Infrastructure\Persistence;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable
{
    protected $attributes = ['role' => 'streamer', 'timezone' => 'Europe/Moscow', 'lead_minutes' => 60, 'disabled' => false];
    protected $fillable = ['name', 'email', 'password', 'timezone', 'lead_minutes', 'templates'];
    protected $hidden = ['password', 'remember_token'];
    protected $casts = ['password' => 'hashed', 'disabled' => 'boolean', 'templates' => 'array'];
}
