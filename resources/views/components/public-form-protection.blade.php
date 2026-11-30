@props(['context'])

@php
    $protectionToken = app(\App\Services\ContactFormProtectionService::class)->issue(request(), $context);
@endphp

<input type="hidden" name="_contact_token" value="{{ $protectionToken }}">
<div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">
    <label for="company_website_{{ $protectionToken }}">Não preencha este campo</label>
    <input id="company_website_{{ $protectionToken }}" type="text" name="company_website" value="" tabindex="-1" autocomplete="off">
</div>
