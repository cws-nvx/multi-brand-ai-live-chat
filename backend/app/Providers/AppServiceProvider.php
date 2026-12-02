<?php

namespace App\Providers;

use App\Agent\Model\ModelClient;
use App\Agent\Model\UnavailableModel;
use App\Models\PersonalAccessToken;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One "current brand" for the whole app instance.
        $this->app->singleton(TenantContext::class);

        // Phase 3 (P3-09): no real model yet - every turn that would need one
        // goes quietly to staff. Phase 4 binds the DeepSeek client here.
        $this->app->bind(ModelClient::class, UnavailableModel::class);
    }

    public function boot(): void
    {
        // Login tokens are brand-scoped (see App\Models\PersonalAccessToken).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->keepDatabaseBrandSettingAfterReconnect();
        $this->isolateQueueJobs();
        $this->rateLimits();
    }

    /** P2-12: per-user limits for chat messages and typing signals. */
    private function rateLimits(): void
    {
        RateLimiter::for('chat-send', fn (Request $request) => Limit::perMinute((int) config('chat.player_messages_per_minute'))
            ->by('chat-send:'.$request->user()?->tenant_id.':'.$request->user()?->id));

        RateLimiter::for('chat-typing', fn (Request $request) => Limit::perMinute((int) config('chat.typing_signals_per_minute'))
            ->by('chat-typing:'.$request->user()?->tenant_id.':'.$request->user()?->id));
    }

    /**
     * If the database connection is (re)opened, copy the current brand into
     * the new session too. Without this, a reconnect would show no rows
     * (safe, but confusing); with it, behaviour stays consistent.
     */
    private function keepDatabaseBrandSettingAfterReconnect(): void
    {
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $context = $this->app->make(TenantContext::class);

            if ($context->id() !== null) {
                $context->applyToDatabase($event->connection);
            }
        });
    }

    /**
     * Every queue job starts with NO brand, and whatever was set before the
     * job is restored after it. A job that forgets to set its brand therefore
     * sees no data instead of the previous job's brand. (In tests jobs run
     * inside the request, which is why the previous value is restored.)
     */
    private function isolateQueueJobs(): void
    {
        $stack = [];

        Event::listen(JobProcessing::class, function () use (&$stack): void {
            $context = $this->app->make(TenantContext::class);
            $stack[] = $context->id();
            $context->clear();
        });

        $restore = function () use (&$stack): void {
            if ($stack === []) {
                return;
            }
            $previous = array_pop($stack);
            $context = $this->app->make(TenantContext::class);
            $previous === null ? $context->clear() : $context->set($previous);
        };

        Event::listen(JobProcessed::class, $restore);
        Event::listen(JobFailed::class, $restore);
        Event::listen(JobExceptionOccurred::class, $restore);
    }
}
