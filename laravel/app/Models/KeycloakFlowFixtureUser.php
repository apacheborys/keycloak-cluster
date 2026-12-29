<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A fixture user of the custom-mapper and local-id fallback flows (TASK-074), as the Symfony app's entity.
 */
class KeycloakFlowFixtureUser extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'email_verified' => 'boolean',
            'enabled' => 'boolean',
            'roles' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
