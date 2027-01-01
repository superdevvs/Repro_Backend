<?php

namespace Tests\Feature;

use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Messaging\EmailHandwriting;
use App\Services\Messaging\EmailHandwritingRequest;
use App\Services\ReproAi\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class EmailTemplateAssistantHandwritingTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/messaging/templates/assist';

    private function draft(): array
    {
        return [
            'channel' => 'EMAIL', 'name' => 'Year-end letter', 'subject' => 'Thank you, {{recipient_first_name}}',
            'scope' => 'USER', 'category' => 'GENERAL', 'body_html' => '', 'body_text' => '',
            'editor_document_json' => [
                'version' => 2, 'format' => 'sections', 'preheader' => 'Here is what is next.',
                'sections' => [
                    ['id' => 'intro', 'type' => 'hero', 'heading' => 'Welcome', 'body' => 'Hi {{recipient_first_name}},',
                        'styles' => ['color' => '#112233', 'font_size' => 19, 'padding' => 0]],
                    ['id' => 'row', 'type' => 'columns', 'styles' => ['background' => '#eeeeee'], 'columns' => [
                        [['id' => 'photo', 'type' => 'feature', 'image_url' => 'https://example.org/home.jpg',
                            'artwork_id' => (string) Str::uuid(), 'image_prompt' => 'Preserve this art',
                            'media_id' => (string) Str::uuid(), 'image_link' => '{{portal_url}}', 'body' => 'Good news',
                            'rich_text' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
                                ['type' => 'text', 'text' => 'Good news', 'marks' => [['type' => 'bold']]],
                            ]]]]]],
                        [['id' => 'note', 'type' => 'text', 'body' => 'Read [our story](https://example.org/news).']],
                    ]],
                    ['id' => 'closing', 'type' => 'signature', 'heading' => 'Jamie', 'body' => 'Our team'],
                    ['id' => 'action', 'type' => 'button', 'heading' => 'Book', 'url' => '{{portal_url}}'],
                    ['id' => 'media', 'type' => 'image', 'image_url' => 'https://example.org/home.jpg'],
                    ['id' => 'caption', 'type' => 'image', 'image_url' => 'https://example.org/home.jpg', 'caption' => 'Your home'],
                    ['id' => 'video', 'type' => 'video', 'video_url' => 'https://example.org/video', 'heading' => 'Our year'],
                ],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
        config(['services.openai.api_key' => null]);
    }

    public function test_local_styles_change_only_fonts_in_in_scope_copy_without_an_llm_or_artwork_job(): void
    {
        Queue::fake();
        $this->mock(LlmClient::class)->shouldNotReceive('chatCompletion');
        $count = MessageTemplate::count();
        $draft = $this->draft();
        foreach (['Use natural handwriting' => 'natural', 'Use cursive handwriting' => 'cursive',
            'Make the text look hand written' => 'natural', 'Elegant cursive B' => 'cursive',
            'Natural option A' => 'natural', 'Make it look hand-written without changing the text' => 'natural'] as $instruction => $style) {
            $result = $this->postJson(self::ENDPOINT, ['draft' => $draft, 'instruction' => $instruction, 'scope' => 'email'])
                ->assertOk()->assertJsonPath('context.model', 'Robbie · local styling')->assertJsonPath('context.sources', [])
                ->assertJsonPath('draft.subject', $draft['subject'])->json('draft.editor_document_json');
            $expected = $draft['editor_document_json'];
            foreach ([0, 2, 5, 6] as $index) {
                $expected['sections'][$index]['styles']['handwriting'] = $style;
            }
            foreach ([0, 1] as $column) {
                $expected['sections'][1]['columns'][$column][0]['styles']['handwriting'] = $style;
            }
            $this->assertEquals($expected, $result, $instruction);
        }
        Queue::assertNothingPushed();
        $this->assertSame($count, MessageTemplate::count());
    }

    public function test_scoped_styles_cover_one_card_or_a_whole_row_and_revert_removes_only_the_font(): void
    {
        $this->mock(LlmClient::class)->shouldNotReceive('chatCompletion');
        $draft = $this->draft();
        foreach (['photo', 'row'] as $id) {
            $result = $this->postJson(self::ENDPOINT, ['draft' => $draft, 'instruction' => 'Use cursive handwriting', 'scope' => 'section', 'section_id' => $id])
                ->assertOk()->json('draft.editor_document_json');
            $expected = $draft['editor_document_json'];
            $expected['sections'][1]['columns'][0][0]['styles'] = ['handwriting' => 'cursive'];
            if ($id === 'row') {
                $expected['sections'][1]['columns'][1][0]['styles'] = ['handwriting' => 'cursive'];
            }
            $this->assertEquals($expected, $result);
        }
        $original = $draft['editor_document_json'];
        $draft['editor_document_json']['sections'][0]['styles']['handwriting'] = 'cursive';
        foreach (['Revert to regular font', 'Do not use handwriting', 'Remove cursive'] as $instruction) {
            $response = $this->postJson(self::ENDPOINT, ['draft' => $draft, 'instruction' => $instruction, 'scope' => 'email'])->assertOk();
            $this->assertEquals($original, $response->json('draft.editor_document_json'));
        }
        foreach ([['scope' => 'section', 'section_id' => 'action'], ['scope' => 'subject']] as $scope) {
            $this->postJson(self::ENDPOINT, $scope + ['draft' => $draft, 'instruction' => 'Use natural handwriting'])->assertUnprocessable();
        }
    }

    public function test_composite_generation_sets_the_requested_style_even_when_model_omits_it(): void
    {
        $draft = $this->draft();
        $draft['editor_document_json']['sections'] = [];
        $proposal = [
            'subject' => 'A new year', 'preheader' => 'Thanks for being with us.',
            'sections' => [
                ['id' => 'letter', 'type' => 'text', 'body' => 'Thank you for a great year.', 'styles' => ['padding' => 12]],
                ['id' => 'row', 'type' => 'columns', 'columns' => [
                    [['id' => 'left', 'type' => 'quote', 'body' => 'Thank you.']],
                    [['id' => 'right', 'type' => 'button', 'url' => 'https://example.org', 'styles' => ['handwriting' => 'cursive']]],
                ]],
            ],
        ];
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()
            ->withArgs(function ($messages, $tools, $stream, $options) {
                $this->assertSame('cursive', json_decode($messages[1]['content'], true)['requested_handwriting']);
                $schema = $options['response_format']['json_schema']['schema']['properties']['sections']['items']['properties'];
                $this->assertSame(['natural', 'cursive', null], $schema['styles']['properties']['handwriting']['enum']);
                $this->assertContains('handwriting', $schema['styles']['required']);
                $this->assertSame($schema['styles'], $schema['columns']['items']['items']['properties']['styles']);

                return true;
            })->andReturn(['choices' => [['message' => ['content' => json_encode($proposal)]]]]);
        $response = $this->postJson(self::ENDPOINT, ['draft' => $draft, 'scope' => 'email', 'instruction' => 'Create a New Year thank-you email in elegant cursive handwriting.'])
            ->assertOk()->assertJsonPath('draft.editor_document_json.sections.0.styles.handwriting', 'cursive')
            ->assertJsonPath('draft.editor_document_json.sections.0.styles.padding', 12)
            ->assertJsonPath('draft.editor_document_json.sections.1.columns.0.0.styles.handwriting', 'cursive')
            ->assertJsonMissingPath('draft.editor_document_json.sections.1.columns.1.0.styles.handwriting');
        $this->assertStringContainsString('{{recipient_first_name}}', $response->json('draft.editor_document_json.sections.0.body'));
    }

    public function test_mentions_of_handwriting_do_not_opt_in_and_model_cannot_change_the_existing_font(): void
    {
        $draft = $this->draft();
        $sections = array_slice($draft['editor_document_json']['sections'], 0, 1);
        $sections[0]['styles']['handwriting'] = 'natural';
        $draft['editor_document_json']['sections'] = $sections;
        $sections[0]['styles'] = ['color' => '#123456', 'handwriting' => 'cursive'];
        $sections[] = ['id' => 'new', 'type' => 'text', 'body' => 'Read more.', 'styles' => ['handwriting' => 'natural']];
        $proposal = ['subject' => 'How it works', 'preheader' => '', 'sections' => $sections];
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()
            ->withArgs(fn ($messages) => json_decode($messages[1]['content'], true)['requested_handwriting'] === null)
            ->andReturn(['choices' => [['message' => ['content' => json_encode($proposal)]]]]);
        $this->postJson(self::ENDPOINT, ['draft' => $draft, 'scope' => 'email', 'instruction' => 'Explain handwriting recognition'])
            ->assertOk()->assertJsonPath('draft.editor_document_json.sections.0.styles.handwriting', 'natural')
            ->assertJsonMissingPath('draft.editor_document_json.sections.1.styles.handwriting');
        $this->assertNull(EmailHandwritingRequest::parse('Write a guide about handwritten receipts'));
        $this->assertNull(EmailHandwritingRequest::parse('Use a more natural tone'));
        $this->assertNull(EmailHandwritingRequest::parse('Change the heading to Handwriting'));
        $this->assertSame('preserve', EmailHandwritingRequest::parse("Don't change the current handwriting")?->style);
        $this->assertSame('natural', EmailHandwritingRequest::parse('Use natural handwriting, not cursive')?->style);
        $this->assertSame('standard', EmailHandwritingRequest::parse('Write a letter but do not use cursive handwriting')?->style);
    }

    public function test_composite_html_revision_uses_the_same_formatter_after_authorized_copy_changes(): void
    {
        $draft = $this->draft();
        $draft['editor_document_json'] = ['version' => 2, 'format' => 'html', 'preheader' => 'Letter', 'sections' => []];
        $draft['body_html'] = '<html><head></head><body><table><tr><td data-email-content="true"><p>Hello {{recipient_name}}</p></td></tr></table></body></html>';
        $updated = str_replace('Hello', 'Happy New Year,', $draft['body_html']);
        $proposal = ['subject' => 'New Year', 'preheader' => 'Thank you.', 'sections' => [], 'body_html' => $updated,
            'body_text' => 'Happy New Year, {{recipient_name}}'];
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()
            ->andReturn(['choices' => [['message' => ['content' => json_encode($proposal)]]]]);
        $this->postJson(self::ENDPOINT, ['draft' => $draft, 'scope' => 'email', 'instruction' => 'Wish the reader a Happy New Year and use cursive handwriting'])
            ->assertOk()->assertJsonPath('draft.body_html', app(EmailHandwriting::class)->styleHtml($updated, 'cursive'))
            ->assertJsonPath('draft.subject', $proposal['subject'])->assertJsonPath('draft.body_text', $proposal['body_text']);
    }

    public function test_html_uses_the_bounded_formatter_and_legacy_layouts_remain_connected(): void
    {
        $this->mock(LlmClient::class)->shouldNotReceive('chatCompletion');
        $draft = $this->draft();
        $draft['editor_document_json'] = ['version' => 2, 'format' => 'html', 'preheader' => 'Letter', 'sections' => []];
        $draft['body_html'] = '<html><head></head><body><table><tr><td data-email-content="true"><p>Hello {{recipient_name}}</p></td></tr></table></body></html>';
        $draft['body_text'] = 'Hello {{recipient_name}}';
        $expected = app(EmailHandwriting::class)->styleHtml($draft['body_html'], 'natural');
        $this->assertNotSame($draft['body_html'], $expected);
        foreach (['Use natural handwriting', 'Make it look handwritten, keep the header logo, quote and footer intact',
            'Try again keep bottom footer intact and text look like hand written'] as $instruction) {
            $this->postJson(self::ENDPOINT, ['draft' => $draft, 'scope' => 'email', 'instruction' => $instruction])
                ->assertOk()->assertJsonPath('draft.body_html', $expected)->assertJsonPath('draft.subject', $draft['subject'])
                ->assertJsonPath('draft.body_text', $draft['body_text'])->assertJsonPath('context.model', 'Robbie · local styling');
        }
        $this->assertFalse(EmailHandwritingRequest::parse('Keep the header and rewrite the letter in handwriting')->styleOnly);
        $draft['editor_document_json']['format'] = 'legacy';
        $this->postJson(self::ENDPOINT, ['draft' => $draft, 'scope' => 'email', 'instruction' => 'Use cursive handwriting'])->assertUnprocessable();
    }
}
