<?php

namespace Tests\Feature;

use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Messaging\EmailHandwriting;
use App\Services\Messaging\EmailTemplateDocument;
use App\Services\Messaging\TemplateRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class EmailHandwritingRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_fonts_are_bounded_and_available_to_isolated_previews(): void
    {
        foreach (['caveat', 'dancing-script'] as $asset) {
            $response = $this->withHeader('Origin', 'null')->get('/api/email-fonts/'.$asset);
            $response->assertOk()->assertHeader('Content-Type', 'font/woff2')->assertHeader('Access-Control-Allow-Origin', '*');
            $this->assertSame('wOF2', file_get_contents($response->baseResponse->getFile()->getPathname(), false, null, 0, 4));
        }
        $this->get('/api/email-fonts/not-a-font')->assertNotFound();
    }

    public function test_html_styles_are_scoped_reversible_and_leave_the_original_frame_intact(): void
    {
        $source = '<html><head><!--[if mso]>test<![endif]--></head><body><header>Logo</header>'
            .'<div data-email-content="true"><p>Hi {{recipient_first_name}}</p></div><footer>Help</footer></body></html>';
        $pen = app(EmailHandwriting::class);
        $natural = $pen->styleHtml($source, 'natural');
        $this->assertStringContainsString('/api/email-fonts/caveat', $natural);
        $this->assertStringContainsString('[data-email-content="true"]', $natural);
        $cursive = $pen->styleHtml($natural, 'cursive');
        $this->assertStringContainsString('/api/email-fonts/dancing-script', $cursive);
        $this->assertSame(1, substr_count($cursive, '@font-face'));
        $this->assertSame($source, $pen->styleHtml($cursive, 'standard'));
        $this->expectException(ValidationException::class);
        $pen->styleHtml('<html><head></head><body>Unmarked content</body></html>', 'natural');
    }

    public function test_saved_letters_render_with_personalization_typography_and_original_branding(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        config(['crm.email.company_address' => 'Test mailing address']);
        foreach (['clients' => 'Need help with a shoot', 'photographers' => 'Questions about a shoot', 'sales-reps' => 'Questions about a client'] as $audience => $question) {
            $draft = [
                'channel' => 'EMAIL', 'scope' => 'USER', 'category' => 'GENERAL', 'name' => 'Letter '.$audience, 'subject' => 'Thank you',
                'editor_document_json' => ['version' => 2, 'format' => 'sections', 'letter_audience' => $audience,
                    'sections' => [
                        ['id' => 'cover', 'type' => 'image', 'image_url' => 'https://example.org/cover.jpg'],
                        ['id' => 'note', 'type' => 'text', 'eyebrow' => 'January 1, 2027', 'heading' => 'Hi {{recipient_first_name}},',
                            'body' => 'A **thank you**.', 'styles' => ['handwriting' => 'natural']],
                        ['id' => 'name', 'type' => 'signature', 'heading' => 'Jay Snap', 'body' => 'Founder', 'styles' => ['handwriting' => 'cursive']],
                        ['id' => 'action', 'type' => 'button', 'url' => 'https://example.org/studio', 'heading' => 'Preview'],
                    ]],
            ];
            $id = $this->postJson('/api/messaging/templates', $draft)->assertCreated()->json('id');
            $model = MessageTemplate::findOrFail($id);
            $rendered = app(TemplateRenderer::class)->render($model, ['recipient_first_name'=>'Morgan & Taylor']);
            $html = $rendered['html'];
            foreach (['Hi Morgan &amp; Taylor,', 'ews-ink-date', 'ews-ink-signature', 'font-size:49px', 'font-size:27px',
                'width="638"', 'repro-email-logo-grey.png', 'Elevating your status quo!', 'href="https://example.org/studio"', $question] as $needle) {
                $this->assertStringContainsString($needle, $html);
            }
            $this->assertSame(2, substr_count($html, '@font-face'));
            $this->assertSame(1, substr_count($html, 'data-email-footer="atelier"'));
            $this->assertStringNotContainsString('ews-ink-', explode('data-email-footer="atelier"', $html)[1]);
            $this->assertStringNotContainsString('#preview', $html);
            $this->assertSame($audience === 'clients', str_contains($html, 'Leave a Review'));
            $this->assertSame($audience === 'clients', str_contains($html, 'Unsubscribe from marketing emails'));
            $this->assertStringContainsString('Jay Snap', $rendered['text']);
        }
    }

    public function test_standard_copy_stays_standard_and_nested_font_injection_is_rejected(): void
    {
        $doc = ['version'=>2, 'format'=>'sections', 'sections'=>[['id'=>'intro', 'type'=>'text', 'body'=>'Plain copy']]];
        $html = app(TemplateRenderer::class)->render(new MessageTemplate(['channel'=>'EMAIL', 'editor_document_json'=>$doc]), [])['html'];
        $this->assertStringNotContainsString('@font-face', $html);
        $doc['sections'] = [['id'=>'row','type'=>'columns','columns'=>[
            [['id'=>'a','type'=>'text','styles'=>['handwriting'=>'natural; background:red']]],
            [['id'=>'b','type'=>'text']],
        ]]];
        $this->expectException(ValidationException::class);
        app(EmailTemplateDocument::class)->prepare(['editor_document_json'=>$doc]);
    }
}
