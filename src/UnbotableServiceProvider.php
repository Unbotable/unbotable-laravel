<?php

namespace Unbotable\Laravel;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Unbotable\Laravel\Blade\UnbotableDirectives;
use Unbotable\Laravel\Middleware\ValidateUnbotableToken;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Services\TokenValidator;
use Unbotable\Laravel\Services\VerdictClient;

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

        $this->app->singleton(VerdictClient::class, fn () => new VerdictClient(
            config('unbotable.url')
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

    /**
     * Every directive compiles to `<?php echo ... ?>`, evaluated PER RENDER.
     *
     * This is not a style preference. A Blade directive callback returns a
     * string spliced into the CACHED compiled view, so returning literal HTML
     * freezes it — in production, behind `view:cache`, it freezes at deploy
     * time. @unbotableTimestamp did exactly that: it baked one `time()` value
     * into the compiled view, so the timing floor measured every submission
     * against the last deploy and never fired once.
     *
     * Emitting echo code costs nothing and makes that class of bug impossible.
     */
    private function registerBladeDirectives(): void
    {
        Blade::directive('unbotableJs', fn () => $this->echoes('unbotableJs'));

        Blade::directive('unbotableHoneypot', fn () => $this->echoes('unbotableHoneypot'));

        Blade::directive('unbotableTimestamp', fn () => $this->echoes('unbotableTimestamp'));

        Blade::directive('unbotableTimestampMeta', fn () => $this->echoes('unbotableTimestampMeta'));

        Blade::directive('unbotableWire', fn ($selector) => $this->echoes(
            'unbotableWire',
            trim($selector, " '\"")
        ));
    }

    /**
     * Compile a directive to a per-render call rather than to its output.
     */
    private function echoes(string $method, ?string $argument = null): string
    {
        $class = UnbotableDirectives::class;
        $args = $argument === null ? '' : var_export($argument, true);

        return "<?php echo \\{$class}::{$method}({$args}); ?>";
    }

    private function registerMiddlewareAlias(): void
    {
        Route::aliasMiddleware('unbotable', ValidateUnbotableToken::class);
    }
}
