<?php

namespace Unbotable\Laravel\Blade;

use Unbotable\Laravel\Services\TimestampSigner;

class UnbotableDirectives
{
    /**
     * @unbotableJs
     *
     * Loads unbotable.js from the Unbotable service and initialises it.
     * Place once in your layout <head> or before </body>.
     */
    public static function unbotableJs(): string
    {
        $url = rtrim(config('unbotable.url'), '/');

        return <<<HTML
        <script src="{$url}/unbotable.js" defer></script>
        <script>
            window.UNBOTABLE_URL = '{$url}/api/assess';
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
        // Off-screen via CSS, not display:none — some bots detect display:none
        return <<<'HTML'
        <div style="position:absolute;left:-9999px;top:-9999px;height:1px;width:1px;overflow:hidden" aria-hidden="true">
            <label for="_unbotable_website">Website</label>
            <input type="text" id="_unbotable_website" name="_unbotable_hp" tabindex="-1" autocomplete="off" value="">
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
     * Blade directive `unbotableWire('selector')` — auto-wires Unbotable to a
     * form: calls assess and attaches the token on submit. Use when you can't
     * call Unbotable.wire() yourself. Example: unbotableWire('#contact-form').
     */
    public static function unbotableWire(string $selector): string
    {
        return <<<JS
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                if (typeof Unbotable !== 'undefined') {
                    Unbotable.wire('{$selector}', {
                        honeypot: '[name="_unbotable_hp"]'
                    });
                }
            });
        </script>
        JS;
    }
}
