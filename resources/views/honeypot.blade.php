{{-- Unbotable honeypot field. Include inside any <form> you want to protect.
     Equivalent to @unbotableHoneypot but usable as a Blade component:
     <x-unbotable::honeypot /> --}}
<div style="position:absolute;left:-9999px;top:-9999px;height:1px;width:1px;overflow:hidden" aria-hidden="true">
    <label for="_unbotable_website">Website</label>
    <input type="text" id="_unbotable_website" name="_unbotable_hp" tabindex="-1" autocomplete="off" value="">
</div>
