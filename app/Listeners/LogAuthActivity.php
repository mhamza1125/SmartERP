<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Log;

/**
 * Activity Log: logins and logouts (log_name auth). Never stops the login / logout itself.
 */
class LogAuthActivity
{
    public function handle(Login|Logout $event): void
    {
        if (! $event->user) {
            return;
        }
        $login = $event instanceof Login;

        try {
            activity('auth')
                ->causedBy($event->user)
                ->event($login ? 'login' : 'logout')
                ->withProperties(['ip' => request()->ip()])
                ->log($login ? 'Logged in' : 'Logged out');
        } catch (\Throwable $e) {
            Log::warning('Could not log '.($login ? 'login' : 'logout').': '.$e->getMessage());
        }
    }
}
