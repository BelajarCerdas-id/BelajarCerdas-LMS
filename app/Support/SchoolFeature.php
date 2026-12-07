<?php

namespace App\Support;

use App\Services\SchoolFeature\SchoolFeatureService;

class SchoolFeature
{
    public static function enabledForCurrentUser(string $key): bool
    {
        return app(SchoolFeatureService::class)->enabledForCurrentUser($key);
    }
}
