<style data-email-handwriting="{{ $style }}">
    @include('emails.partials.handwriting-font')
    [data-email-content="true"] p:not(.ws-eyebrow), [data-email-content="true"] li,
    [data-email-content="true"] blockquote, [data-email-content="true"] h1,
    [data-email-content="true"] h2, [data-email-content="true"] h3 {
        font-family:{!! $stack !!} !important; font-size:{{ $font['size'] }}px !important;
        line-height:{{ $font['leading'] }}px !important; font-weight:{{ $font['weight'] }};
    }
    [data-email-content="true"] h1, [data-email-content="true"] h2, [data-email-content="true"] h3 {
        font-size:36px !important; line-height:46px !important; font-weight:560 !important;
    }
    [data-email-content="true"] .atelier-button, [data-email-content="true"] .button, [data-email-content="true"] .cta-button {
        font-family:Inter,Arial,Helvetica,sans-serif !important; font-size:16px !important; line-height:22px !important;
    }
    @media only screen and (max-width:600px) {
        [data-email-content="true"] p:not(.ws-eyebrow), [data-email-content="true"] li, [data-email-content="true"] blockquote {
            font-size:{{ $font['size'] - 3 }}px !important; line-height:31px !important;
        }
    }
</style>
