<style>
    @foreach(\App\Services\Messaging\EmailHandwriting::FONTS as $name => $font)
        @if(str_contains($contentHtml, 'ews-'.$name))
            @include('emails.partials.handwriting-font')
        @endif
    @endforeach
    .ews-ink-copy:last-child, .ews-ink-title { margin-bottom:0 !important; }
    .ews-letter-inset [data-email-style-size="13"]:last-child { margin-bottom:0 !important; }
    .ews-letter-inset .ews-ink-title { margin:0 !important; }
    .ews-ink-caption { padding-top:6px; }
    .ews-letter .atelier-button { background-color:#0c2b4e !important; max-width:280px; margin:auto; font-size:16px !important; }
    .ews-letter hr { border-top-color:#e4d6bb !important; }
    .ews-letter .ews-photo-pair td { padding:0 5px !important; }
    .ews-photo-pair .ews-email-column {display:table-cell !important;width:50% !important;}
    .ws-accent [class*="ews-ink-"]:not([data-email-style-color]) {color:#edf4ff !important;}
    @media only screen and (max-width:600px) {
        .ews-letter-inset { padding-left:23px !important; padding-right:23px !important; }
        .ews-ink-heading { font-size:31px !important; line-height:40px !important; }
        .ews-ink-signature { font-size:43px !important; line-height:57px !important; }
        .ews-ink-date { font-size:19px !important; line-height:27px !important; }
        .ews-ink-caption:not([data-email-style-size]) { font-size:20px !important; line-height:27px !important; }
        .ews-natural.ews-ink-copy:not([data-email-style-size]) { font-size:24px !important; line-height:31px !important; }
        .ews-cursive.ews-ink-copy:not([data-email-style-size]) { font-size:22px !important; line-height:31px !important; }
        .ews-letter .atelier-button { max-width:100%; font-size:15px !important; }
    }
    @if($theme !== 'light')
        @if($theme === null)
        @media (prefers-color-scheme:dark) {
        @endif
            .ews-letter { background-color:#11243a !important; }
            [class*="ews-ink-"]:not([data-email-style-color]) { color:#e1edff !important; }
            .ews-ink-date:not([data-email-style-color]) { color:#f5cf93 !important; }
            .ews-letter .atelier-button { background-color:#f3d5a1 !important; color:#0c2543 !important; }
        @if($theme === null)
        }
        @endif
    @endif
</style>
<!--[if mso]><style>
    .ews-natural, .ews-cursive { font-family:Georgia,serif !important; font-style:italic; }
    .ews-ink-copy { font-size:19px !important; line-height:31px !important; }
    .ews-ink-signature { font-size:32px !important; }
</style><![endif]-->
