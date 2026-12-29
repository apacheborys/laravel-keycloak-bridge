<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A related model, and a model without first_name and last_name split from `name`.
 */
final class Profile extends Model
{
    /** @var array<string> */
    protected $guarded = [];
}
