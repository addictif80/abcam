<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Support\CoreClient::class, fn () => \App\Support\CoreClient::fromConfig());
        $this->app->bind(\App\Support\Directory\Directory::class, fn ($app) => new \App\Support\Directory\CoreDirectory($app->make(\App\Support\CoreClient::class)));
        $this->app->bind(\App\Support\Mail\MailSender::class, fn () => new \App\Support\Mail\MailSender);
        $this->app->bind(\App\Support\Push\PushGateway::class, \App\Support\Push\WebPushGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
