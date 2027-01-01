    @font-face {
        font-family:'{{ $font['family'] }}';
        src:url("{{ rtrim(config('app.url'), '/') }}/api/email-fonts/{{ $font['asset'] }}") format("woff2");
        font-style:normal; font-weight:400 700; font-display:swap;
    }
