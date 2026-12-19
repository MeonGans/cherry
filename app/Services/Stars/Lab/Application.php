<?php

namespace App\Services\Stars\Lab;

// Production's route cache must never supply routes in a test process.
final class Application extends \Illuminate\Foundation\Application
{
    public function routesAreCached()
    {
        return false;
    }
}
