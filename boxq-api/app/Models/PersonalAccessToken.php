<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Sanctum\Contracts\HasAbilities;
use MongoDB\Laravel\Eloquent\Model;

class PersonalAccessToken extends Model implements HasAbilities
{
    protected $connection = 'mongodb';

    protected $collection = 'personal_access_tokens';

    protected $keyType = 'string';

    protected $casts = [
        'abilities' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected $fillable = [
        'name',
        'token',
        'abilities',
        'expires_at',
    ];

    protected $hidden = [
        'token',
    ];

    public function tokenable(): MorphTo
    {
        return $this->morphTo('tokenable');
    }

    public static function findToken($token): ?static
    {
        if (strpos($token, '|') === false) {
            return static::query()->where('token', hash('sha256', $token))->first();
        }

        [$id, $plainTextToken] = explode('|', $token, 2);

        $instance = static::query()->find($id);

        if (! $instance) {
            return null;
        }

        return hash_equals($instance->token, hash('sha256', $plainTextToken)) ? $instance : null;
    }

    public function can($ability): bool
    {
        return in_array('*', $this->abilities ?? [], true)
            || array_key_exists($ability, array_flip($this->abilities ?? []));
    }

    public function cant($ability): bool
    {
        return ! $this->can($ability);
    }
}
