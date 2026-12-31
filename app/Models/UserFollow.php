<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace App\Models;

class UserFollow extends Model
{
    const MARK_TYPE_FOLLOW = 1;
    const MARK_TYPE_BLOCK = 2;

    const TYPE_USER = 1;
    const TYPE_GROUP = 2;
    const TYPE_HASHTAG = 3;
    const TYPE_GEOTAG = 4;
    const TYPE_POST = 5;
    const TYPE_COMMENT = 6;

    protected $casts = [
        'expired_at' => 'datetime',
    ];

    public function scopeMarkType($query, int $markType)
    {
        return $query->where('mark_type', $markType);
    }

    public function scopeType($query, int $type)
    {
        return $query->where('follow_type', $type);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'follow_id', 'id');
    }

    public function group()
    {
        return $this->belongsTo(Group::class, 'follow_id', 'id');
    }

    public function hashtag()
    {
        return $this->belongsTo(Hashtag::class, 'follow_id', 'id');
    }

    public function geotag()
    {
        return $this->belongsTo(Geotag::class, 'follow_id', 'id');
    }

    public function post()
    {
        return $this->belongsTo(Post::class, 'follow_id', 'id');
    }

    public function comment()
    {
        return $this->belongsTo(Comment::class, 'follow_id', 'id');
    }
}
