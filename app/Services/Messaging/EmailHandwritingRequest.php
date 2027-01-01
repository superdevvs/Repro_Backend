<?php

namespace App\Services\Messaging;

use Illuminate\Validation\ValidationException;

/** Only an explicit styling instruction can add a handwriting font to an email. */
final class EmailHandwritingRequest
{
    private function __construct(
        public readonly string $style,
        public readonly bool $styleOnly,
        private readonly bool $signatureOnly,
    ) {}

    public static function parse(string $instruction): ?self
    {
        $text = str_replace(['’', '‑', '–', '—'], ["'", '-', '-', '-'], mb_strtolower($instruction));
        $text = preg_replace('/\b(?:hand[\s-]*(?:written|writing|write)|written by hand)\b/u', 'handwriting', $text);
        $text = preg_replace('/\b(?:regular|normal|default|standard|original|plain)\s+(?:typeface|font|typography)\b/', 'standardfont', $text);
        $text = preg_replace('/\bnatural\s+(?:option|style)\s+a\b/', 'natural handwriting', $text);
        $text = preg_replace('/\belegant\s+(?:option|style)\s+b\b/', 'cursive handwriting', $text);
        $text = str_replace(["don't", 'do not', "it's", "i'd"], ['never', 'never', 'it is', 'i would'], $text);
        $text = preg_replace('/\bno (?:other |copy |content |wording |layout )?changes\b/', '', $text);
        $text = self::withoutPreservationClauses($text);
        $style = null;
        foreach (preg_split('/[,;.!?]|\b(?:but|and|instead of|rather than)\b/', $text) as $part) {
            if (! preg_match('/\b(?:handwriting|cursive|standardfont)\b/', $part)) {
                continue;
            }
            // A topic, quoted copy or an artwork description is not a font instruction.
            if (preg_match('/\b(?:about|explain|describe|teach|mention|discuss|logo|image|illustration|photo|poster|banner)\b.*\b(?:handwriting|cursive)\b/', $part)
                || preg_match('/\b(?:subject|title|heading|headline|button|label)\s+(?:to|says?|reads?)\s+(?:handwriting|cursive)\b/', $part)
                || preg_match('/\b(?:handwriting|cursive)\s+(?:recognition|transcri\w+|sample|worksheet|class|lesson|course|logo|image|illustration|photo|poster|banner)\b/', $part)
                || preg_match('/["“][^"”]*(?:handwriting|cursive)[^"”]*["”]/u', $part)) {
                continue;
            }
            if (preg_match('/\b(?:keep|preserve|retain|never (?:change|modify|touch|remove))\s+(?:the |my |current |existing |natural |elegant )*(?:handwriting|cursive)\b/', $part)) {
                $style ??= 'preserve';
                continue;
            }
            if (preg_match('/\b(?:no|not|never|without|remove|avoid|disable|stop)\b.*\b(?:handwriting|cursive)\b|\b(?:off|standardfont)\b/', $part)) {
                $style ??= 'standard';
                continue;
            }
            $style = preg_match('/\b(?:cursive|elegant|(?:option|style)\s+b)\b/', $part) ? 'cursive' : 'natural';
            break;
        }
        if ($style === null) {
            return null;
        }

        // Keep the fast path narrow. Content, artwork and layout requests still go through Robbie.
        $remaining = preg_replace('/\b(?:
            handwriting|cursive|standardfont|natural|elegant|option|style|font|typeface|typography|
            look|feel|like|if|as|it|was|is|be|a|an|b|the|my|all|entire|whole|every|selected|this|that|existing|current|
            text|copy|letter|e-?mail|message|section|block|card|body|signature|sign-off|only|just|please|can|could|you|i|want|would|to|
            use|make|give|set|apply|switch|change|modify|touch|revert|restore|reset|return|back|remove|turn|off|stop|using|avoid|disable|keep|preserve|retain|
            no|never|not|without|rather|than|instead|of|for|and|but|in|on|with|more|throughout|restyle|redesign
        )\b/x', '', $text);
        $styleOnly = ! preg_match('/[\pL\pN]/u', $remaining);
        $signatureOnly = (bool) preg_match('/\b(?:signature|sign-off)\b/', $text)
            && ! preg_match('/\b(?:entire|whole|all|every|throughout|email|letter|message|body)\b/', $text);

        return new self($style, $styleOnly, $signatureOnly);
    }

    /** “Keep the header, logo and footer intact” adds no generation task. Stop at the next edit verb. */
    private static function withoutPreservationClauses(string $text): string
    {
        $text = preg_replace('/^\s*(?:please\s+)?(?:try again|retry|one more time)\b/', '', $text);
        $item = '(?:(?:the|my|all|original|existing|exact|top|bottom|current|same|brand|company)\s+)*'
            .'(?:header(?:\s+logo)?|footer|logo|quotes?|buttons?|cta|signature|subject|preheader|words|copy|wording|text|content|media|links|images|layout|design|everything else|anything else)\b';

        return preg_replace('/\b(?:leave|keep|preserve|retain|never (?:change|touch|edit|alter)|without (?:changing|rewriting|touching))\s+'
            .$item.'(?:\s*(?:,\s*(?:and |or )?|and |or )'.$item.')*'
            .'(?:\s+(?:unchanged|intact|exactly|the same|as[ -]is|as it is))*\b/', '', $text);
    }

    public static function supports(array $section): bool
    {
        return match ($section['type'] ?? '') {
            'image' => filled($section['caption'] ?? null),
            'hero', 'text', 'feature', 'tips', 'steps', 'details', 'notice', 'quote', 'offer', 'signature', 'faq', 'video' => true,
            default => false,
        };
    }

    public function applyHtml(string $html): string
    {
        if ($this->signatureOnly) {
            throw ValidationException::withMessages(['instruction' => 'To style the signature alone, select it in an editable sections template.']);
        }

        return $this->style === 'preserve' ? $html : app(EmailHandwriting::class)->styleHtml($html, $this->style);
    }

    public function apply(array $sections, ?string $selected): array
    {
        $matched = false;
        $sections = $this->update($sections, $selected, $matched);
        if (! $matched && $this->styleOnly) {
            throw ValidationException::withMessages(['instruction' => 'Select an editable text section to change its handwriting style.']);
        }

        return $sections;
    }

    private function update(array $sections, ?string $selected, bool &$matched): array
    {
        foreach ($sections as &$section) {
            $target = $selected === null || $section['id'] === $selected;
            foreach ($section['columns'] ?? [] as $index => $column) {
                $section['columns'][$index] = $this->update($column, $target ? null : $selected, $matched);
            }
            if (! $target || ! self::supports($section) || ($this->signatureOnly && $section['type'] !== 'signature')) {
                continue;
            }
            // Keep deliberately small technical notes legible on a whole-letter change.
            if ($selected === null && ($section['styles']['font_size'] ?? 16) < 16 && !isset($section['styles']['handwriting'])) {
                continue;
            }
            $matched = true;
            if ($this->style === 'standard') {
                unset($section['styles']['handwriting']);
                if (($section['styles'] ?? null) === []) {
                    unset($section['styles']);
                }
            } elseif ($this->style !== 'preserve') {
                $section['styles']['handwriting'] = $this->style;
            }
        }

        return $sections;
    }
}
