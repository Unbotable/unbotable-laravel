<?php

namespace Unbotable\Laravel;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Unbotable\Laravel\Blade\UnbotableDirectives;
use Unbotable\Laravel\Middleware\ValidateUnbotableToken;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Services\TokenValidator;

class UnbotableServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/unbotable.php',
            'unbotable'
        );

        $this->app->singleton(TokenValidator::class, fn () => new TokenValidator(
            config('unbotable.url')
        ));

        $this->app->singleton(TimestampSigner::class, fn () => new TimestampSigner(
            (string) config('app.key')
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/unbotable.php' => config_path('unbotable.php'),
            ], 'unbotable-config');

            $this->publishes([
                __DIR__.'/../resources/js' => public_path('vendor/unbotable'),
            ], 'unbotable-assets');
        }

        $this->registerBladeDirectives();
        $this->registerMiddlewareAlias();
    }

    private function registerBladeDirectives(): void
    {
        Blade::directive('unbotableJs', fn () => UnbotableDirectives::unbotableJs());

        Blade::directive('unbotableHoneypot', fn () => UnbotableDirectives::unbotableHoneypot());

        Blade::directive('unbotableTimestamp', fn () => UnbotableDirectives::unbotableTimestamp());

        Blade::directive('unbotableWire', fn ($selector) => UnbotableDirectives::unbotableWire(
            trim($selector, " '\"")
        ));
    }

    private function registerMiddlewareAlias(): void
    {
        Route::aliasMiddleware('unbotable', ValidateUnbotableToken::class);
    }
}
