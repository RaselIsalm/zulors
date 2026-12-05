<!DOCTYPE html>
<html>
    <head><title>{{ config('app.name') }}</title></head>
    <body data-business-editor-shell>
        @if(request()->routeIs('business.ads.edit'))
            <template data-editor-mobile-create>
                @include('business::ads.parts.create-draft', ['class' => 'business-mobile-icon-btn', 'iconOnly' => true])
            </template>
        @endif
        <div data-business-refresh-region>
            <x-messages.primary></x-messages.primary>
            <div class="app-min-vh">@yield('pageContent')</div>
        </div>
    </body>
</html>
