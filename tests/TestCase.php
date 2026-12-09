<?php

namespace Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function actingAs(Authenticatable $user, $guard = null)
    {
        $this->startSession();

        $sessionUserId = session('auth.session_user_id');
        if ($sessionUserId !== null && $sessionUserId !== $user->getAuthIdentifier()) {
            session()->forget([
                'password_hash_web',
                'auth.session_started_at',
                'auth.user_agent_hash',
                'auth.session_user_id',
            ]);
            session()->save();
        }

        return parent::actingAs($user, $guard);
    }
}
