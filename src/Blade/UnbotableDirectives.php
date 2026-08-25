<?php

namespace Unbotable\Laravel\Blade;

use Unbotable\Laravel\Services\TimestampSigner;

/**
 * The rendered output of each directive.
 *
 * IMPORTANT — read before touching the registration in UnbotableServiceProvider.
 *
 * A `Blade::directive` callback returns a string that is spliced into the
 * COMPILED view file, which Laravel caches. If a directive returns literal
 * HTML, that HTML is frozen at compile time and reused for every render until
 * the view is recompiled — which in production, behind `view:cache`, means it
 * is frozen at DEPLOY time.
 *
 * That is exactly what happened to @unbotableTimestamp: it baked one `time()`
 * value into the compiled view, so the timing floor compared every submission
 * against the moment of the last deploy and never once fired. Silently, for
 * months, on a live site.
 *
 * So every directive here returns `<?php echo ... ?>` PHP that runs per render.
 * The methods below produce the VALUE; the provider wraps them in echo code.
 * Keep it that way, and note that no test calling these methods directly can
 * catch a regression — only one that actually renders a view twice.
 */
class UnbotableDirectives
{
    /**
     * @unbotableJs
     *
     * Loads unbotable.js from the Unbotable service and initializes it.
     * Place once in your layout <head> or before </body>.
     */
    public static function unbotableJs(): string
    {
        $url = rtrim(config('unbotable.url'), '/');

        $site = json_encode((string) config('unbotable.site_id', ''));

        return <<<HTML
        <script src="{$url}/unbotable.js" defer></script>
        <script>
            window.UNBOTABLE_URL = '{$url}/api/assess';
            window.UNBOTABLE_SITE = {$site};
        </script>
        HTML;
    }

    /**
     * @unbotableHoneypot
     *
     * Renders a hidden honeypot field. Bots that fill it score +90 instantly.
     * Include once inside any <form> you want to protect.
     */
    public static function unbotableHoneypot(): string
    {
        // Off-screen via CSS, not display:none — some bots detect display:none.
        // The field name comes from config, because the middleware reads it from
        // config: hardcoding it here meant changing `honeypot_field` silently
        // disarmed the trap while looking like it still worked.
        $field = htmlspecialchars((string) config('unbotable.honeypot_field', '_unbotable_hp'), ENT_QUOTES);

        return <<<HTML
        <div style="position:absolute;left:-9999px;top:-9999px;height:1px;width:1px;overflow:hidden" aria-hidden="true">
            <label for="_unbotable_website">Website</label>
            <input type="text" id="_unbotable_website" name="{$field}" tabindex="-1" autocomplete="off" value="">
        </div>
        HTML;
    }

    /**
     * @unbotableTimestamp
     *
     * Drops a signed render-time field into a form. The middleware rejects
     * submissions faster than `min_submit_seconds`. Needs no JavaScript and no
     * Unbotable service — the local floor that survives a Unbotable outage. Include
     * once inside any <form> you want to protect.
     */
    public static function unbotableTimestamp(): string
    {
        $signer = app(TimestampSigner::class);
        $field = config('unbotable.timestamp_field', '_unbotable_ts');
        $value = htmlspecialchars($signer->issue(), ENT_QUOTES);

        return '<input type="hidden" name="'.$field.'" value="'.$value.'">';
    }

    /**
     * @unbotableTimestampMeta
     *
     * The same signed render-time value as @unbotableTimestamp, as a <meta> tag
     * for the page <head>.
     *
     * Inertia and other SPA forms serialise their own data and never see a
     * hidden input sitting in the DOM, so the hidden-field form of the timing
     * floor cannot reach them. Reading it from a meta tag can. Without this,
     * an Inertia site has no timing floor at all — which is the situation
     * kingdomspast has been in.
     */
    public static function unbotableTimestampMeta(): string
    {
        $signer = app(TimestampSigner::class);
        $value = htmlspecialchars($signer->issue(), ENT_QUOTES);

        return '<meta name="unbotable-ts" content="'.$value.'">';
    }

    /**
     * Blade directive `unbotableWire('selector')` — auto-wires Unbotable to a
     * form: calls assess and attaches the token on submit. Use when you can't
     * call Unbotable.wire() yourself. Example: unbotableWire('#contact-form').
     */
    public static function unbotableWire(string $selector): string
    {
        $honeypot = config('unbotable.honeypot_field', '_unbotable_hp');

        return <<<JS
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                if (typeof Unbotable !== 'undefined') {
                    Unbotable.wire('{$selector}', {
                        honeypot: '[name="{$honeypot}"]'
                    });
                }
            });
        </script>
        JS;
    }
}
