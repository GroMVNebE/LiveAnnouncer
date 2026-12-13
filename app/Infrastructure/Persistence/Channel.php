<?php

namespace App\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Model;

final class Channel extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $hidden = ['access_token', 'refresh_token', 'bot_token'];
    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'bot_token' => 'encrypted',
        'validated_at' => 'immutable_datetime',
        'next_sync_at' => 'immutable_datetime',
    ];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
