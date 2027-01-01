<?php

namespace App\Services\Messaging;

use Illuminate\Validation\ValidationException;

final class EmailHandwriting
{
    public const FONTS = [
        'natural' => ['family' => 'Caveat', 'asset' => 'caveat', 'size' => 27, 'leading' => 35, 'weight' => 465],
        'cursive' => ['family' => 'Dancing Script', 'asset' => 'dancing-script', 'size' => 25, 'leading' => 36, 'weight' => 510],
    ];

    public static function stack(string $style): string
    {
        return "'".self::FONTS[$style]['family']."','Segoe Print','Bradley Hand','Chalkboard SE',Georgia,serif";
    }

    /** Inline defaults work even when the client discards our stylesheet. */
    public static function typography(string $pen, string $role, array $styles): array
    {
        $font = self::FONTS[$pen];
        [$size, $line, $weight] = match ($role) {
            'signature' => [49, 63, 575],
            'heading' => [36, 46, 560],
            'date' => [23, 32, 455],
            'title' => [13, 20, 400],
            'caption' => [23, 30, 500],
            default => [$font['size'], $font['leading'], $font['weight']],
        };
        if (isset($styles['font_size']) && in_array($role, ['copy','title','caption'], true)) {
            $size = $styles['font_size'];
            $line = round($size * ($pen === 'cursive' ? 1.44 : 1.3));
        }
        $css = [
            'font-family' => $role === 'title' ? 'Arial,Helvetica,sans-serif' : self::stack($pen),
            'font-size' => $size.'px', 'line-height' => $line.'px', 'font-weight' => (string) $weight,
            'letter-spacing' => $role === 'signature' ? '-1px' : 'normal',
        ];
        if (!isset($styles['color'])) {
            $css['color'] = match ($role) {
                'date' => '#98602d', 'title' => '#52647c',
                'heading', 'signature', 'caption' => '#0b386f', default => '#153963',
            };
        }
        if (in_array($role, ['signature','title','date','caption'], true)) $css['margin'] = '0';

        return $css;
    }

    /** Only inject a removable, scoped stylesheet. Round-tripping authored HTML
     * through a DOM serializer would change Outlook comments and merge fields. */
    public function styleHtml(string $html, string $style): string
    {
        $original = preg_replace('~<style data-email-handwriting="(?:natural|cursive)">.*?</style>~is', '', $html);
        if ($style === 'standard') {
            return $original;
        }
        if (!isset(self::FONTS[$style])) {
            throw ValidationException::withMessages(['instruction' => 'Choose Natural or Cursive handwriting.']);
        }
        if (!preg_match('~<(?:td|div|section|main)\b[^>]*\sdata-email-content\s*=\s*["\']true["\']~i', $original)
            || stripos($original, '</head>') === false) {
            throw ValidationException::withMessages(['instruction' => 'Choose a section layout or an HTML template with a data-email-content="true" message area to keep the header and footer intact.']);
        }
        $css = trim(view('emails.partials.handwriting-html', [
            'style' => $style, 'font' => self::FONTS[$style], 'stack' => self::stack($style),
        ])->render());

        return substr_replace($original, $css, stripos($original, '</head>'), 0);
    }
}
