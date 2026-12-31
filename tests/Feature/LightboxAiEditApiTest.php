<?php

namespace Tests\Feature;

use App\Jobs\{DetectLightboxScene, FinalizeShootJob, ProcessLightboxAiEdit, RenderHolidayVideo};
use App\Models\{LightboxAiEdit, ListingStudioSubscription, Service, Shoot, ShootFile, ShootFileVersion, StudioHolidayVideo, User};
use App\Services\LightboxAi\{EditAllowance, EditAreaMasks, EditFiles, EditGeneration, EditRecipes, EditSources, RenderEdit, SkyMask};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Http, Mail, Notification, Queue, Storage};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class LightboxAiEditApiTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $manager;
    private Shoot $shoot;
    private ShootFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lightbox-ai.enabled' => true, 'lightbox-ai.tools.golden-hour.enabled' => true,
            'lightbox-ai.tools.extend-vertically.enabled' => true, 'services.fal.key' => 'fixture-key']);
        Queue::fake();
        Storage::fake(LightboxAiEdit::DISK);
        foreach (array_keys(\App\Services\LightboxAi\EditRecipes::REFERENCES) as $name) {
            Storage::disk(LightboxAiEdit::DISK)->put(\App\Services\LightboxAi\EditRecipes::referencePath($name), 'reference fixture');
        }
        $this->manager = User::factory()->create(['role' => 'editing_manager']);
        $this->client = User::factory()->create(['role' => 'client', 'secondary_roles' => []]);
        $this->shoot = Shoot::factory()->create(['client_id' => $this->client->id, 'status' => 'delivered',
            'workflow_status' => 'delivered', 'payment_status' => 'paid', 'total_quote' => 400]);
        $this->file = $this->file();
        Sanctum::actingAs($this->client);
    }

    private function file(array $attributes = []): ShootFile
    {
        return ShootFile::create($attributes + ['shoot_id' => $this->shoot->id, 'filename' => 'Exterior.jpg',
            'stored_filename' => 'exterior.jpg', 'path' => 'test/exterior.jpg', 'file_type' => 'image/jpeg',
            'file_size' => 800, 'media_type' => 'edited', 'workflow_stage' => 'verified', 'uploaded_by' => $this->manager->id,
            'scan_status' => 'clean', 'content_version' => 1, 'metadata' => ['width' => 1200, 'height' => 800]])->fresh();
    }

    public function test_staff_can_preview_edited_photos_before_delivery_without_an_editing_order(): void
    {
        $this->shoot->update(['status' => 'editing', 'workflow_status' => 'editing', 'payment_status' => 'unpaid']);
        $line = $this->shoot->serviceItems()->create(['service_id' => Service::factory()->create(['name' => '35 HDR Photos'])->id,
            'quantity' => 1, 'price' => 199, 'is_deliverable' => true, 'workflow_status' => 'in_progress']);
        $this->file->update(['workflow_stage' => 'completed', 'shoot_service_id' => $line->id]);
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            $actor = User::factory()->create(['role' => $role, 'secondary_roles' => []]);
            Sanctum::actingAs($actor);
            $this->getJson($this->url())->assertOk()->assertJsonPath('data.source.kind', 'review')
                ->assertJsonPath('data.destination', 'edited');
            $this->correct();
            $id = $this->postJson($this->url(), $this->request())->assertAccepted()->json('data.id');
            $this->assertDatabaseHas('lightbox_ai_edits', ['id' => $id, 'source_kind' => 'review',
                'quota_owner_id' => $actor->id, 'quota_bucket' => app(EditAllowance::class)->period($actor)['bucket']]);
        }
        $this->assertDatabaseMissing('lightbox_ai_edits', ['quota_owner_id' => $this->client->id]);
    }

    public function test_review_mode_does_not_override_role_file_or_shoot_restrictions(): void
    {
        $editor = User::factory()->create(['role' => 'editor', 'secondary_roles' => []]);
        $this->shoot->update(['status' => 'editing', 'workflow_status' => 'editing', 'editor_id' => $editor->id]);
        $this->file->update(['workflow_stage' => 'completed']);
        foreach ([$editor, $this->client, User::factory()->photographer()->create()] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson($this->url())->assertForbidden();
            $this->getJson($this->url().'?source_kind=review')->assertForbidden();
            $this->postJson($this->url(), $this->request(['source_kind' => 'review']))->assertForbidden();
        }
        Sanctum::actingAs($this->manager);
        foreach ([['is_hidden' => true], ['is_client_hidden' => true], ['scan_status' => 'quarantined'],
            ['media_type' => 'floorplan'], ['is_extra' => true], ['metadata' => ['reference_only' => true]],
            ['file_type' => 'video/mp4', 'filename' => 'tour.mp4']] as $change) {
            $this->getJson($this->url($this->file($change + ['workflow_stage' => 'completed'])).'?source_kind=review')->assertForbidden();
        }
        $this->shoot->update(['status' => 'cancelled', 'workflow_status' => 'cancelled']);
        $this->getJson($this->url().'?source_kind=review')->assertForbidden();
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
    }

    public function test_review_save_and_undo_keep_the_photo_private_even_if_an_order_is_added(): void
    {
        Sanctum::actingAs($this->manager);
        $this->shoot->update(['status' => 'editing', 'workflow_status' => 'editing']);
        $this->file->update(['workflow_stage' => 'completed']);
        $disk = Storage::fake(config('media.local_disk', 'local'));
        $original = UploadedFile::fake()->image('original.jpg', 120, 80)->get();
        $disk->put($this->file->path, $original);
        $this->correct();
        $this->postJson($this->url(), $this->request(['source_kind' => 'review']))->assertAccepted();
        $edit = LightboxAiEdit::sole();
        $this->readyDraft($edit);
        $this->shoot->serviceItems()->create(['service_id' => Service::factory()->create(['name' => 'Digital Twilight/Dusk'])->id,
            'quantity' => 1, 'price' => 50, 'is_deliverable' => true, 'workflow_status' => 'in_progress']);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.source.kind', 'ordered')
            ->assertJsonPath('data.can_switch_mode', true)->assertJsonCount(0, 'data.jobs');
        $review = $this->url().'?source_kind=review';
        $this->getJson($review)->assertOk()->assertJsonPath('data.can_switch_mode', true)->assertJsonPath('data.jobs.0.id', $edit->id);
        $publisher = app(\App\Services\LightboxAi\EditPublisher::class);
        foreach (['publish' => 1, 'undo' => 2] as $action => $expected) {
            $this->postJson($this->url().'/'.$edit->id.'/'.$action, ['expected_version' => $expected])->assertAccepted();
            $publisher->stage($edit->fresh(), $expected, $action === 'undo');
            $version = ShootFileVersion::findOrFail($action === 'undo' ? $edit->fresh()->undo_version_id : $edit->fresh()->version_id);
            $this->assertSame($this->file->id, $version->target_file_id);
            $this->assertSame('published', $this->finishVersion($version)->status);
            $current = $this->file->fresh();
            $this->assertSame($expected + 1, $current->content_version);
            $this->assertSame('completed', $current->workflow_stage);
            $this->assertNull($current->verified_at);
            $this->assertSame($action === 'undo' ? $original : EditFiles::disk()->get('draft.jpg'), $disk->get($current->path));
            $this->assertSame($original, $disk->get($this->file->path));
            $this->getJson($review)->assertOk()->assertJsonPath('data.jobs.0.can_undo', $action === 'publish');
            $this->assertDatabaseCount('shoot_files', 1);
            $this->assertDatabaseCount('shoot_delivery_receipts', 0);
            $this->assertSame('editing', $this->shoot->fresh()->workflow_status);
        }
    }

    public function test_a_queued_correction_cannot_replace_a_photo_released_while_saving(): void
    {
        Sanctum::actingAs($this->manager);
        $this->shoot->update(['status' => 'review', 'workflow_status' => 'review']);
        $this->correct();
        $this->postJson($this->url(), $this->request(['source_kind' => 'ordered']))->assertConflict();
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        $this->postJson($this->url(), $this->request(['source_kind' => 'review']))->assertAccepted();
        $edit = LightboxAiEdit::sole();
        $this->readyDraft($edit);
        $this->postJson($this->url().'/'.$edit->id.'/publish', ['expected_version' => 1])->assertAccepted();
        app(\App\Services\LightboxAi\EditPublisher::class)->stage($edit->fresh(), 1, false);
        $version = ShootFileVersion::findOrFail($edit->fresh()->version_id);
        $this->shoot->update(['status' => 'delivered', 'workflow_status' => 'delivered']);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.source.kind', 'delivered');
        $this->assertSame('conflict', $this->finishVersion($version)->status);
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->assertSame($this->file->path, $this->file->fresh()->path);
    }

    public function test_ordered_edits_are_private_limited_and_saved_for_review_without_releasing_source(): void
    {
        $editor = User::factory()->create(['role' => 'editor', 'secondary_roles' => []]);
        $this->shoot->update(['workflow_status' => 'editing', 'status' => 'editing', 'editor_id' => $editor->id]);
        $add = fn ($name) => $this->shoot->serviceItems()->create(['service_id' => \App\Models\Service::factory()->create(['name' => $name])->id,
            'editor_id' => $editor->id, 'quantity' => 1, 'price' => 50, 'workflow_status' => 'in_progress']);
        $photos = $add('HDR Photos');
        $twilight = $add('Digital Twilight/Dusk');
        $this->file->update(['workflow_stage' => 'completed', 'shoot_service_id' => $photos->id]);
        $this->getJson($this->url())->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'editor', 'secondary_roles' => []]));
        $this->getJson($this->url())->assertForbidden();
        foreach (['admin', 'superadmin'] as $role) {
            Sanctum::actingAs(User::factory()->create(compact('role')));
            $this->getJson($this->url())->assertOk()->assertJsonPath('data.destination', 'review');
        }
        Sanctum::actingAs($editor);
        $this->getJson($this->url().'?source_kind=review')->assertForbidden();
        $this->postJson($this->url(), $this->request(['source_kind' => 'review']))->assertForbidden();
        $this->correct();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.source.kind', 'ordered')
            ->assertJsonCount(1, 'data.tools')->assertJsonPath('data.tools.0.order_label', 'Digital Twilight/Dusk');
        $this->postJson($this->url(), $this->request())->assertConflict();
        $input = $this->request(['tool' => 'twilight']);
        $this->postJson($this->url(), $input)->assertAccepted();
        $this->postJson($this->url(), $input)->assertAccepted();
        $edit = LightboxAiEdit::sole();
        $this->assertSame('ordered-'.$twilight->id, $edit->quota_bucket);
        $this->assertSame($editor->id, $edit->quota_owner_id);
        $other = $this->file(['workflow_stage' => 'completed', 'shoot_service_id' => $photos->id]);
        $this->correct($other);
        $this->postJson($this->url($other), $this->request(['tool' => 'twilight']))->assertConflict();
        $add('Green Grass Enhancement');
        $twilight->update(['editor_id' => $this->manager->id]);
        $this->getJson($this->url())->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->postJson($this->url(), $input)->assertForbidden();
        $this->getJson($this->url().'/'.$edit->id)->assertForbidden();
        $twilight->update(['editor_id' => $editor->id]);
        $this->publishOrderedReview($edit, $twilight->id);
    }

    private function readyDraft(LightboxAiEdit $edit): void
    {
        $edit->update(['status' => 'ready', 'result_path' => 'draft.jpg', 'preview_path' => 'draft.jpg']);
        $image = imagecreatetruecolor(500, 400);
        ob_start();
        imagejpeg($image);
        EditFiles::disk()->put('draft.jpg', ob_get_clean());
    }

    private function finishVersion(ShootFileVersion $version): ShootFileVersion
    {
        $version->update(['status' => 'ready', 'snapshot' => $version->snapshot + ['scan_status' => 'clean', 'processed_at' => now()->toISOString(),
            'thumbnail_path' => 'thumb.jpg', 'grid_path' => 'grid.jpg', 'web_path' => 'web.jpg', 'placeholder_path' => 'placeholder.jpg']]);
        return app(\App\Services\Shoots\MediaVersionPublisher::class)->publish($version);
    }

    private function publishOrderedReview(LightboxAiEdit $edit, int $serviceId): ShootFile
    {
        $this->readyDraft($edit);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.jobs.0.has_download', false);
        $this->getJson($this->url().'/'.$edit->id.'/download')->assertForbidden();
        $this->getJson($this->url().'/'.$edit->id.'/video')->assertForbidden();
        $publisher = app(\App\Services\LightboxAi\EditPublisher::class);
        $this->postJson($this->url().'/'.$edit->id.'/publish', ['expected_version' => 1])->assertAccepted();
        $publisher->stage($edit->fresh(), 1, false);
        $version = ShootFileVersion::findOrFail($edit->fresh()->version_id);
        $this->assertNull($version->target_file_id);
        $published = $this->finishVersion($version);
        $copy = ShootFile::findOrFail($published->published_file_id);
        $this->assertSame('completed', $copy->workflow_stage);
        $this->assertSame($serviceId, $copy->shoot_service_id);
        $this->assertSame($this->file->id, $copy->source_file_id);
        $this->assertSame($edit->id, $copy->metadata['ordered_studio_edit_id']);
        $this->assertNull($copy->verified_at);
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->assertDatabaseCount('shoot_delivery_receipts', 0);
        return $copy;
    }

    private function prepareVerifiedFotelloPhoto(): array
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('public');
        $editor = User::factory()->create(['role' => 'editor', 'secondary_roles' => []]);
        $this->shoot->update(['workflow_status' => 'ready', 'status' => 'ready', 'editor_id' => $editor->id,
            'scheduled_at' => now()->subDay(), 'scheduled_date' => now()->subDay()->toDateString(), 'timezone' => 'UTC']);
        $add = function (string $name) use ($editor) {
            $service = Service::factory()->create(['name' => $name, 'upload_intake_type' => 'photo', 'requires_editing' => true,
                'included_components' => [['name' => 'Photos', 'upload_intake_type' => 'photo', 'uses_hdr_brackets' => false]]]);
            return $this->shoot->serviceItems()->create(['service_id' => $service->id, 'editor_id' => $editor->id,
                'quantity' => 1, 'price' => 50, 'is_deliverable' => true, 'workflow_status' => 'ready',
                'delivery_status' => 'ready', 'scheduled_at' => now()->subDay()]);
        };
        $photos = $add('HDR Photos');
        $twilight = $add('Digital Twilight/Dusk');
        // Grouped full-shoot outputs are verified in Edited before a client release exists.
        $this->file->update(['shoot_service_id' => $photos->id, 'media_type' => 'photo', 'mime_type' => 'image/jpeg',
            'workflow_stage' => 'verified', 'verified_at' => now(), 'is_ai_edited' => true, 'required_for_editing' => false,
            'ai_editing_metadata' => ['provider' => 'fotello', 'source_file_ids' => [101, 102, 103, 104, 105], 'requires_review' => false]]);
        return [$editor, $twilight];
    }

    public static function orderedStaffRoles(): array
    {
        return ['assigned editor' => ['editor'], 'admin' => ['admin'], 'super admin' => ['superadmin']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('orderedStaffRoles')]
    public function test_staff_can_save_a_verified_fotello_photo_as_a_private_order_before_delivery(string $role): void
    {
        [$editor, $twilight] = $this->prepareVerifiedFotelloPhoto();
        $actor = $role === 'editor' ? $editor : User::factory()->create(['role' => $role, 'secondary_roles' => []]);
        $allowance = app(EditAllowance::class);
        $period = $allowance->period($this->client);
        $credits = $allowance->balances($this->client, $period);
        foreach ([$this->client, User::factory()->create(['role' => 'editor', 'secondary_roles' => []])] as $denied) {
            Sanctum::actingAs($denied);
            $this->getJson($this->url())->assertForbidden();
            $this->postJson($this->url(), $this->request(['tool' => 'twilight']))->assertForbidden();
        }
        Sanctum::actingAs($actor);
        $this->correct();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.source.kind', 'ordered')
            ->assertJsonPath('data.destination', 'review')->assertJsonCount(1, 'data.tools')
            ->assertJsonPath('data.tools.0.id', 'twilight')->assertJsonPath('data.tools.0.remaining', 1);
        $this->postJson($this->url(), $this->request())->assertConflict();
        $this->postJson($this->url(), $this->request(['tool' => 'twilight']))->assertAccepted();
        $edit = LightboxAiEdit::sole();
        $this->assertSame('ordered-'.$twilight->id, $edit->quota_bucket);
        $this->assertSame($actor->id, $edit->quota_owner_id);
        $this->assertSame([$this->file->id], $edit->source_ids);
        $copy = $this->publishOrderedReview($edit, $twilight->id);
        $this->assertSame($credits, $allowance->balances($this->client, $period));
        $this->assertSame('verified', $this->file->fresh()->workflow_stage);
        $this->assertSame($this->file->path, $this->file->fresh()->path);
        Sanctum::actingAs($this->client);
        $this->getJson('/api/shoots/'.$this->shoot->id.'/files/'.$copy->id.'/preview')->assertForbidden();
    }

    public function test_batch_respects_each_photos_review_or_ordered_mode_and_credit_source(): void
    {
        [, $twilight] = $this->prepareVerifiedFotelloPhoto();
        Sanctum::actingAs($this->manager);
        $other = $this->file(['shoot_service_id' => $this->file->shoot_service_id, 'workflow_stage' => 'completed']);
        $entries = [];
        foreach (['review' => $this->file, 'ordered' => $other] as $kind => $photo) {
            $catalog = $this->postJson($this->url($photo).'/scene', ['source_kind' => $kind, 'scene' => 'exterior',
                'signals' => ['daylight' => true]])->assertOk()->assertJsonPath('data.source.kind', $kind)->json('data');
            $entries[] = ['file_id' => $photo->id, 'source_version' => 1, 'source_signature' => $catalog['source']['signature'],
                'idempotency_key' => (string) Str::uuid(), 'source_kind' => $kind];
        }
        $this->postJson('/api/shoots/'.$this->shoot->id.'/ai-edits/batch', ['tool' => 'twilight', 'photos' => $entries])
            ->assertAccepted()->assertJsonCount(2, 'data');
        $this->assertDatabaseHas('lightbox_ai_edits', ['shoot_file_id' => $this->file->id, 'source_kind' => 'review',
            'quota_bucket' => EditAllowance::MANAGER_BUCKET, 'quota_owner_id' => $this->manager->id]);
        $this->assertDatabaseHas('lightbox_ai_edits', ['shoot_file_id' => $other->id, 'source_kind' => 'ordered',
            'quota_bucket' => 'ordered-'.$twilight->id]);
    }

    public function test_partial_release_keeps_only_the_unreleased_verified_photo_in_ordered_mode(): void
    {
        [$editor] = $this->prepareVerifiedFotelloPhoto();
        $other = $this->file(['shoot_service_id' => $this->file->shoot_service_id, 'filename' => 'Neighbor.jpg',
            'path' => 'test/neighbor.jpg', 'mime_type' => 'image/jpeg', 'verified_at' => now()]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->correct($other, ['source_kind' => 'review']);
        $this->postJson($this->url($other), $this->request(['source_kind' => 'review']))->assertAccepted();
        $draft = LightboxAiEdit::sole();
        $this->readyDraft($draft);
        $url = '/api/shoots/'.$this->shoot->id.'/media-release';
        $revision = $this->getJson($url)->assertOk()->json('data.revision');
        $this->postJson($url, ['action' => 'release', 'file_ids' => [$other->id], 'revision' => $revision,
            'confirmed' => true, 'reason' => 'Reviewed this photo only', 'idempotency_key' => (string) Str::uuid()])->assertAccepted();
        Queue::pushed(FinalizeShootJob::class)->sole()->handle(app(\App\Services\ShootActivityLogger::class));
        $this->assertDatabaseCount('shoot_delivery_receipts', 1);
        $this->getJson($this->url($other))->assertOk()->assertJsonPath('data.source.kind', 'delivered')
            ->assertJsonPath('data.destination', 'gallery')->assertJsonCount(0, 'data.jobs');
        $this->postJson($this->url($other).'/'.$draft->id.'/publish', ['expected_version' => 1])->assertConflict();
        $this->assertSame(1, $other->fresh()->content_version);
        $this->assertSame('ready', $draft->fresh()->status);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.destination', 'review');
        Sanctum::actingAs($editor);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.source.kind', 'ordered');
        $this->getJson($this->url($other))->assertForbidden();
        Sanctum::actingAs($this->client);
        $this->getJson($this->url())->assertForbidden();
    }

    public function test_staff_can_fulfil_both_products_in_one_twilight_and_grass_booking(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'superadmin']));
        $this->shoot->update(['workflow_status' => 'editing', 'status' => 'editing']);
        $service = \App\Models\Service::factory()->create(['name' => '1 Digital Twilight 2 Green Grass Bundle']);
        $line = $this->shoot->serviceItems()->create(['service_id' => $service->id, 'quantity' => 1,
            'price' => 50, 'workflow_status' => 'in_progress']);
        $attributes = ['workflow_stage' => 'completed', 'shoot_service_id' => $line->id];
        $this->file->update($attributes);
        $signals = ['signals' => ['daylight' => true, 'lawn' => true]];
        $this->correct(null, $signals);
        $tools = collect($this->getJson($this->url())->assertOk()->json('data.tools'))->keyBy('id');
        $this->assertCount(2, $tools);
        $this->assertSame(1, $tools['twilight']['remaining']);
        $this->assertSame(2, $tools['green-grass']['remaining']);
        foreach (['twilight', 'green-grass'] as $tool) {
            $this->postJson($this->url(), $this->request(compact('tool')))->assertAccepted();
        }
        $second = $this->file($attributes);
        $this->correct($second, $signals);
        $this->postJson($this->url($second), $this->request(['tool' => 'twilight']))->assertConflict();
        $this->postJson($this->url($second), $this->request(['tool' => 'green-grass']))->assertAccepted();
        $third = $this->file($attributes);
        $this->correct($third, $signals);
        $this->postJson($this->url($third), $this->request(['tool' => 'green-grass']))->assertConflict();
        $this->assertSame(3, LightboxAiEdit::where('quota_bucket', 'ordered-'.$line->id)->count());
        $line->update(['quantity' => 2]);
        $tools = collect($this->getJson($this->url($third))->assertOk()->json('data.tools'))->keyBy('id');
        $this->assertSame(1, $tools['twilight']['remaining']);
        $this->assertSame(2, $tools['green-grass']['remaining']);
    }

    private function url(?ShootFile $file = null): string
    {
        return '/api/shoots/'.$this->shoot->id.'/files/'.($file ?? $this->file)->id.'/ai-edits';
    }

    private function correct(?ShootFile $file = null, array $extra = []): void
    {
        $this->postJson($this->url($file).'/scene', $extra + ['scene' => 'exterior',
            'signals' => ['daylight' => true, 'portraitSuitable' => true]])->assertOk();
    }

    private function request(array $extra = []): array
    {
        return $extra + ['idempotency_key' => (string) Str::uuid(), 'source_version' => 1, 'tool' => 'golden-hour'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('detectedClutter')]
    public function test_declutter_item_detection_is_private_cached_and_reviewed_before_spending(array $objects, int $count): void
    {
        config(['studio_providers.scene_classifier.gemini_api_key' => 'fixture-vision']);
        $this->correct(extra: ['scene' => 'interior', 'signals' => ['clutter' => true]]);
        $signature = $this->getJson($this->url())->assertOk()->json('data.source.signature');
        $input = ['tool' => 'declutter', 'source_signature' => $signature];
        $url = $this->url().'/selection-mask';
        $this->getJson($url.'?'.http_build_query($input))->assertNotFound();
        $token = $this->postJson($url, $input)->assertAccepted()->json('data.token');
        $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.token', $token);
        $image = imagecreatetruecolor(160, 120);
        ob_start(); imagejpeg($image); $jpeg = ob_get_clean();
        EditFiles::put('qa-declutter.jpg', $jpeg);
        $this->mock(EditSources::class)->shouldReceive('prepare')->once()->andReturn('qa-declutter.jpg');
        $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class)->shouldReceive('locateObjects')
            ->once()->andReturn(['items' => $objects]);
        $job = Queue::pushed(\App\Jobs\DetectLightboxArea::class)->first();
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $answer = $this->getJson($url.'?'.http_build_query($input + ['mask_token' => $token]))
            ->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonCount($count, 'data.items')->json('data.items');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.items', $answer);
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 1);
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        $this->getJson($url.'?'.http_build_query($input + ['mask_token' => str_repeat('a', 64)]))->assertConflict();
        $this->postJson($this->url(), $this->request(['tool' => 'declutter', 'settings' => ['auto_mask' => $token]]))->assertUnprocessable();
        if ($count) {
            $this->assertSame('spray bottle', $answer[0]['label']);
            $this->assertSame([[0.394,0.194],[0.606,0.194],[0.606,0.506],[0.394,0.506]], $answer[0]['region']);
            $this->postJson($this->url(), $this->request(['tool' => 'declutter', 'settings' => ['regions' => [$answer[0]['region']]]]))->assertAccepted();
        }
        Sanctum::actingAs($this->manager);
        $this->getJson($url.'?'.http_build_query($input + ['mask_token' => $token]))->assertNotFound();
    }

    public static function detectedClutter(): array
    {
        $valid = ['label' => 'spray bottle', 'box_2d' => [200,400,500,600], 'outline' => [200,400,200,600,500,600,500,400]];
        return ['empty room' => [[], 0], 'two objects with duplicate and oversized predictions' => [[
            $valid, $valid, ['label' => 'entire room', 'box_2d' => [0,0,1000,1000]], ['label' => 'invalid', 'box_2d' => [0,-2,500,400]],
            ['label' => 'crossing outline', 'box_2d' => [0,0,100,100], 'outline' => [[0,0],[100,100],[100,0],[0,50]]],
            ['label' => 'misplaced outline', 'box_2d' => [200,700,320,790], 'outline' => [[10,10],[50,65],[61,12]]],
            ['label' => 'loose mail', 'box_2d' => [590,100,640,170], 'outline' => [[590,100],[610,170],[640,165],[605,100]]],
        ], 2]];
    }

    public function test_declutter_failed_provider_call_can_be_retried_explicitly_without_replaying_its_worker(): void
    {
        config(['studio_providers.scene_classifier.gemini_api_key' => 'fixture-vision']);
        $this->correct(extra: ['scene' => 'interior', 'signals' => ['clutter' => true]]);
        $input = ['tool' => 'declutter', 'source_signature' => $this->getJson($this->url())->json('data.source.signature')];
        $url = $this->url().'/selection-mask';
        $token = $this->postJson($url, $input)->assertAccepted()->json('data.token');
        $image = imagecreatetruecolor(100, 100); ob_start(); imagejpeg($image);
        EditFiles::put('declutter-retry.jpg', ob_get_clean());
        $this->mock(EditSources::class)->shouldReceive('prepare')->twice()->andReturn('declutter-retry.jpg');
        $detector = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $detector->shouldReceive('locateObjects')->once()->ordered()->andThrow(new \App\Exceptions\GeminiRequestFailure(429));
        $detector->shouldReceive('locateObjects')->once()->ordered()->andReturn(['items' => []]);
        $worker = Queue::pushed(\App\Jobs\DetectLightboxArea::class)->first();
        app()->call([$worker, 'handle']);
        app()->call([$worker, 'handle']);
        $this->getJson($url.'?'.http_build_query($input + ['mask_token' => $token]))
            ->assertServiceUnavailable()->assertJsonPath('code', 'declutter_detection_unavailable');
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        $new = $this->postJson($url, $input)->assertAccepted()->json('data.token');
        $this->assertNotSame($token, $new);
        app()->call([Queue::pushed(\App\Jobs\DetectLightboxArea::class)->last(), 'handle']);
        $this->getJson($url.'?'.http_build_query($input + ['mask_token' => $new]))->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($url.'?'.http_build_query($input + ['mask_token' => $token]))->assertConflict();
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 2);
    }

    public function test_lighting_lawn_and_sky_styles_are_validated_and_reserved_by_look(): void
    {
        config(['services.autoenhance.api_key' => 'fixture-auto']);
        $this->correct(extra: ['signals' => ['daylight' => true, 'lawn' => true, 'sky' => true]]);
        $url = $this->url();
        $catalog = collect($this->getJson($url)->assertOk()->json('data.tools'))->keyBy('id');
        $tests = ['green-grass' => ['natural', 'spring', 'deep', 'sunlit'], 'twilight' => ['classic', 'blue-hour', 'rose', 'indigo'],
            'golden-hour' => ['classic', 'honey', 'peach', 'soft'], 'sky-replacement' => ['CLEAR', 'LOW_CLOUD', 'HIGH_CLOUD', 'LOW_CLOUD_LOW_SAT']];
        foreach ($tests as $tool => $styles) {
            config(['lightbox-ai.tools.'.$tool.'.limits.free' => 8]);
            $this->assertSame($styles, array_column($catalog[$tool]['styles'], 'value'));
            $field = $tool === 'sky-replacement' ? 'sky' : 'style';
            $base = $this->request(['tool' => $tool]);
            $default = $this->postJson($url, $base)->assertAccepted()->json('data.id');
            $ids = [];
            foreach ($styles as $index => $style) {
                $input = $this->request(['tool' => $tool, 'settings' => [$field => $style]]);
                $response = $this->postJson($url, $input)->assertAccepted();
                $ids[] = $response->json('data.id');
                if ($index === 0) {
                    $this->assertSame($default, $ids[0]);
                    $this->postJson($url, ['settings' => [$field => $style]] + $base)->assertAccepted()->assertJsonPath('data.id', $default);
                } else {
                    $response->assertJsonPath('data.settings.'.$field, $style);
                    $this->postJson($url, ['settings' => [$field => $style]] + $base)->assertConflict();
                }
            }
            $this->assertCount(4, array_unique($ids));
            $this->postJson($url, $this->request(['tool' => $tool, 'settings' => [$field => 'unsupported']]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('lightbox_ai_edits', 16);
        Queue::assertPushed(ProcessLightboxAiEdit::class, 16);
    }

    public function test_holiday_preview_uses_the_selected_exterior_and_can_replay_after_the_window_closes(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 23));
        $url = $this->url();
        $settings = ['snow' => 'none', 'decorations' => 'maximum', 'style' => 'woodland'];
        $input = $this->request(['tool' => 'holiday', 'settings' => $settings]);
        $this->correct(extra: ['scene' => 'interior']);
        $this->postJson($url, $input)->assertUnprocessable();
        $this->correct(extra: ['signals' => []]);
        $tool = collect($this->getJson($url)->assertOk()->json('data.tools'))->firstWhere('id', 'holiday');
        $this->assertTrue($tool['enabled']);
        $this->assertSame('2027-01-07T00:00:00-05:00', $tool['availableUntil']);
        $this->assertSame(['classic', 'champagne', 'nordic', 'woodland', 'jewel'], array_column($tool['styles'], 'value'));
        $this->postJson($url, ['settings' => ['prompt' => 'swap the house']] + $input)->assertUnprocessable();
        $first = $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.settings', $settings)->json('data.id');
        $edit = LightboxAiEdit::findOrFail($first);
        $this->assertSame([$this->file->id], $edit->source_ids);
        $this->assertSame('reserved', $edit->quota_state);
        $this->assertFalse(in_array('holiday', app(\App\Services\LightboxAi\EditScenes::class)
            ->present('ready', ['scene' => 'exterior'], $edit)['tools'], true));
        $second = $this->request(['tool' => 'holiday', 'settings' => ['snow' => 'light'] + $settings]);
        $this->assertNotSame($first, $this->postJson($url, $second)->assertAccepted()->json('data.id'));

        $this->travelTo(now()->setDate(2027, 1, 7)->setTime(5, 0));
        $this->assertNotContains('holiday', array_column($this->getJson($url)->assertOk()->json('data.tools'), 'id'));
        $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.id', $first);
        $this->postJson($url, $this->request(['tool' => 'holiday', 'variation' => true]))->assertStatus(503);
        $this->assertDatabaseCount('lightbox_ai_edits', 2);
        Queue::assertPushed(ProcessLightboxAiEdit::class, 2);
    }

    public function test_holiday_video_beta_leaves_still_photos_available(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 23));
        Http::preventStrayRequests();
        $this->correct();
        foreach (['santa', 'video'] as $flag) {
            $this->postJson($this->url(), $this->request(['tool' => 'holiday', 'settings' => [$flag => true]]))
                ->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
        }
        $this->assertSame(0, LightboxAiEdit::count());
        $this->postJson($this->url(), $this->request(['tool' => 'holiday', 'settings' => []]))->assertAccepted();
        Queue::assertPushed(ProcessLightboxAiEdit::class, 1);
    }

    public function test_holiday_motion_starts_once_from_the_finished_private_photo_only_when_requested(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        Http::preventStrayRequests();
        $this->correct();
        $url = $this->url();
        foreach (['santa', 'video'] as $flag) {
            $this->postJson($url, $this->request(['tool' => 'holiday', 'settings' => [$flag => 'true']]))->assertUnprocessable();
        }
        $photo = UploadedFile::fake()->image('listing.jpg', 640, 480);
        $jpeg = file_get_contents($photo->getRealPath());
        EditFiles::put('fixture.jpg', $jpeg);
        $this->mock(EditSources::class)->shouldReceive('neutral')->times(3)->andReturn('fixture.jpg');
        $this->mock(EditGeneration::class)->shouldReceive('run')->times(3)->andReturn($jpeg);
        foreach ([[], ['video' => true], ['santa' => true]] as $settings) {
            $input = $this->request(['tool' => 'holiday', 'settings' => $settings]);
            $id = $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.videoStatus', null)->json('data.id');
            $this->getJson($url.'/'.$id.'/video')->assertConflict();
            $worker = new ProcessLightboxAiEdit($id);
            $worker->handle(app(RenderEdit::class));
            $worker->handle(app(RenderEdit::class));
            $expected = $settings ? 'queued' : null;
            $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.id', $id)
                ->assertJsonPath('data.videoStatus', $expected);
            $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('data.status', 'ready')
                ->assertJsonPath('data.videoStatus', $expected)->assertJsonMissingPath('data.provider_state');
            $this->getJson($url)->assertOk()->assertJsonPath('data.jobs.0.videoStatus', $expected);
            $this->getJson($url.'/'.$id.'/video')->assertNotFound();
            $this->get($url.'/'.$id.'/download')->assertOk()->assertStreamedContent($jpeg);
            if (! $settings) {
                $this->assertDatabaseCount('studio_holiday_videos', 0);
                $this->postJson($url, ['settings' => ['video' => true]] + $input)->assertConflict();
            }
            if (isset($settings['santa'])) {
                $this->postJson($url, ['settings' => $settings + ['video' => true]] + $input)
                    ->assertAccepted()->assertJsonPath('data.id', $id);
            }
        }
        $this->assertSame(3, LightboxAiEdit::where('quota_state', 'consumed')->count());
        $this->assertDatabaseCount('studio_holiday_videos', 2);
        Queue::assertPushed(ProcessLightboxAiEdit::class, 3);
        Queue::assertPushed(RenderHolidayVideo::class, 2);
        Http::assertNothingSent();
    }

    public function test_holiday_video_respects_edit_ownership_delivery_access_and_private_retention(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        Http::preventStrayRequests();
        $this->correct();
        $url = $this->url();
        $id = $this->postJson($url, $this->request(['tool' => 'holiday', 'settings' => ['video' => true]]))
            ->assertAccepted()->json('data.id');
        $edit = LightboxAiEdit::findOrFail($id);
        $photo = UploadedFile::fake()->image('listing.jpg', 640, 480);
        $jpeg = file_get_contents($photo->getRealPath());
        $still = EditFiles::path($id, 'clean.jpg');
        EditFiles::put($still, $jpeg);
        $edit->update(['status' => 'ready', 'quota_state' => 'consumed', 'result_path' => $still, 'expires_at' => now()->addDays(30)]);
        // A redelivered worker can recover a finished still with no video reservation yet.
        (new ProcessLightboxAiEdit($id))->handle(app(RenderEdit::class));
        $video = StudioHolidayVideo::where('source_type', 'edit')->where('source_id', (string) $id)->sole();
        $video->update(['status' => 'failed']);
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('data.videoStatus', 'failed')->assertJsonPath('data.has_download', true);
        $mp4 = "\x00\x00\x00\x18ftypmp42".str_repeat("\x00", 1024);
        $clip = EditFiles::path($id, 'holiday.mp4');
        EditFiles::disk()->put($clip, $mp4);
        $video->update(['status' => 'completed', 'output_sha256' => hash('sha256', $mp4), 'input_sha256' => hash('sha256', $jpeg)]);
        $this->travel(16)->days();
        $endpoint = $url.'/'.$id.'/video';
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('data.videoStatus', 'completed')
            ->assertJsonMissingPath('data.output_sha256')->assertJsonMissingPath('data.provider_state');
        $this->get($endpoint)->assertOk()->assertHeader('Content-Type', 'video/mp4')->assertStreamedContent($mp4);
        Sanctum::actingAs($this->manager);
        $this->getJson($endpoint)->assertNotFound();
        Sanctum::actingAs($this->client);
        $this->getJson($this->url($this->file()).'/'.$id.'/video')->assertNotFound();
        $this->shoot->update(['payment_status' => 'unpaid']);
        $this->getJson($endpoint)->assertForbidden();
        $this->shoot->update(['payment_status' => 'paid']);
        $this->travel(15)->days();
        $this->getJson($endpoint)->assertGone();
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('data.videoStatus', null);
        $this->artisan('lightbox-ai:maintain')->assertSuccessful();
        EditFiles::disk()->assertMissing([$still, $clip]);
        Http::assertNothingSent();
    }

    public function test_local_sky_selection_runs_once_and_binds_the_mask_to_actor_source_and_tool(): void
    {
        config(['services.autoenhance.api_key' => 'qa-auto', 'services.fal.key' => '', 'lightbox-ai.tools.sky-replacement.limits.free' => 1]);
        $sky = $this->mock(SkyMask::class);
        $sky->shouldReceive('ready')->andReturn(true);
        $this->correct(extra: ['signals' => ['sky' => true, 'lawn' => true]]);
        $signature = $this->getJson($this->url())->json('data.source.signature');
        $input = ['source_signature' => $signature, 'tool' => 'sky-replacement'];
        $endpoint = $this->url().'/selection-mask';
        $this->getJson($endpoint.'?'.http_build_query($input))->assertNotFound();
        $token = $this->postJson($endpoint, $input)->assertAccepted()->json('data.token');
        $this->postJson($endpoint, $input)->assertAccepted()->assertJsonPath('data.token', $token);
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 1);
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        $image = imagecreatetruecolor(100, 80);
        imagefilledrectangle($image, 0, 0, 99, 32, 0xffffff);
        imagefilledrectangle($image, 30, 8, 35, 20, 0);
        ob_start(); imagepng($image); $png = ob_get_clean();
        \App\Services\LightboxAi\EditFiles::put('source.png', $png);
        $this->mock(\App\Services\LightboxAi\EditSources::class)->shouldReceive('prepare')->once()->andReturn('source.png');
        $transport = $this->mock(\App\Services\IguideLab\LabMachineSegmentationTransport::class);
        $transport->shouldNotReceive('submit', 'poll', 'mask');
        $sky->shouldReceive('detect')->once()->andReturn($png);
        $job = Queue::pushed(\App\Jobs\DetectLightboxArea::class)->first();
        for ($i = 0; $i < 4; $i++) app()->call([$job, 'handle']);
        $this->assertSame($png, EditFiles::disk()->get(EditAreaMasks::path($token)));
        $this->assertDatabaseHas('lightbox_area_selections', ['token' => $token, 'receipt' => null, 'account' => null, 'width' => 100, 'height' => 80]);
        $this->get($endpoint.'?'.http_build_query($input))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->postJson($this->url(), $this->request(['tool' => 'green-grass', 'settings' => ['auto_mask' => $token]]))->assertUnprocessable();
        $this->postJson($this->url(), $this->request(['tool' => 'sky-replacement', 'settings' => ['auto_mask' => $token]]))->assertAccepted();
        $other = $this->file();
        $this->correct($other, ['signals' => ['sky' => true]]);
        $otherSignature = $this->getJson($this->url($other))->json('data.source.signature');
        $this->postJson($this->url($other), $this->request(['tool' => 'sky-replacement', 'settings' => ['auto_mask' => $token]]))->assertUnprocessable();
        $this->postJson($this->url($other).'/selection-mask', ['source_signature' => $otherSignature, 'tool' => 'sky-replacement'])->assertStatus(429);
        Sanctum::actingAs($this->manager);
        $this->getJson($endpoint.'?'.http_build_query($input))->assertNotFound();
        Sanctum::actingAs($this->client);
        $this->file->update(['content_version' => 2]);
        $this->getJson($endpoint.'?'.http_build_query($input))->assertStatus(409);
    }

    public function test_existing_sky_receipt_finishes_and_its_edit_keeps_the_frozen_mask_after_a_new_selection(): void
    {
        config(['services.autoenhance.api_key' => 'qa-auto']);
        $this->correct(extra: ['signals' => ['sky' => true]]);
        $signature = $this->getJson($this->url())->json('data.source.signature');
        $tool = 'sky-replacement';
        $endpoint = $this->url().'/selection-mask';
        $input = ['source_signature' => $signature, 'tool' => $tool];
        $oldToken = bin2hex(random_bytes(32));
        $legacyKey = hash('sha256', json_encode(['sam-3.1-v1', $this->client->id, $this->shoot->id, $this->file->id, $signature, null, $tool]));
        DB::table('lightbox_area_selections')->insert([
            'source_key' => $legacyKey, 'token' => $oldToken, 'actor_id' => $this->client->id, 'tool' => $tool,
            'state' => 'polling', 'receipt' => 'paid-before-deploy', 'account' => hash('sha256', 'fixture-key'), 'width' => 100, 'height' => 80,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $image = imagecreatetruecolor(100, 80);
        imagefilledrectangle($image, 0, 0, 99, 29, 0xffffff);
        ob_start(); imagepng($image); $png = ob_get_clean();
        $transport = $this->mock(\App\Services\IguideLab\LabMachineSegmentationTransport::class);
        $transport->shouldNotReceive('submit');
        $transport->shouldReceive('poll')->once()->with('paid-before-deploy')->andReturn(['status' => 'completed',
            'result' => ['masks' => [['url' => 'legacy-mask']], 'scores' => [.94]]]);
        $transport->shouldReceive('mask')->once()->with('legacy-mask')->andReturn($png);
        $job = new \App\Jobs\DetectLightboxArea($this->client->id, $this->shoot->id, $this->file->id, $signature, null, $tool, $oldToken);
        app()->call([$job, 'handle']);
        $this->mock(SkyMask::class)->shouldReceive('ready')->once()->andReturn(true);
        $newToken = $this->postJson($endpoint, $input)->assertAccepted()->json('data.token');
        $this->assertNotSame($oldToken, $newToken);
        $this->get($endpoint.'?'.http_build_query($input + ['mask_token' => $oldToken]))->assertOk()->assertHeader('Content-Type', 'image/png');
        $editId = $this->postJson($this->url(), $this->request(['tool' => $tool, 'settings' => ['auto_mask' => $oldToken]]))->assertAccepted()->json('data.id');
        $edit = LightboxAiEdit::findOrFail($editId);
        $frozen = EditAreaMasks::forEdit($edit);
        $this->assertSame(EditFiles::disk()->get(EditAreaMasks::path($oldToken)), $frozen);
        DB::table('lightbox_area_selections')->where('token', $oldToken)->delete();
        EditFiles::disk()->delete(EditAreaMasks::path($oldToken));
        $this->assertSame($frozen, EditAreaMasks::forEdit($edit));
    }

    public function test_sky_model_unavailable_and_empty_selection_allow_manual_recovery_without_spending_quota(): void
    {
        config(['services.autoenhance.api_key' => 'qa-auto', 'lightbox-ai.sky_model_path' => null]);
        $this->correct(extra: ['signals' => ['sky' => true]]);
        $signature = $this->getJson($this->url())->json('data.source.signature');
        $endpoint = $this->url().'/selection-mask';
        $input = ['source_signature' => $signature, 'tool' => 'sky-replacement'];
        $this->postJson($endpoint, $input)->assertStatus(503);
        $sky = $this->mock(SkyMask::class);
        $sky->shouldReceive('ready')->once()->andReturn(true);
        $sky->shouldReceive('detect')->once()->andReturn(null);
        $this->postJson($endpoint, $input)->assertAccepted();
        $image = imagecreatetruecolor(100, 80);
        ob_start(); imagejpeg($image); $photo = ob_get_clean();
        EditFiles::put('source.jpg', $photo);
        $this->mock(EditSources::class)->shouldReceive('prepare')->andReturn('source.jpg');
        $job = Queue::pushed(\App\Jobs\DetectLightboxArea::class)->first();
        $slot = \Illuminate\Support\Facades\Cache::store('database')->lock('lightbox:sky-matte:inference', 60);
        $this->assertTrue($slot->get());
        try {
            app()->call([$job, 'handle']);
            $this->assertDatabaseHas('lightbox_area_selections', ['state' => 'queued']);
        } finally {
            $slot->release();
        }
        app()->call([$job, 'handle']);
        $this->getJson($endpoint.'?'.http_build_query($input))->assertUnprocessable()->assertJsonPath('message', 'No sky could be selected confidently. Mark the sky manually.');
        $this->postJson($endpoint, $input)->assertUnprocessable();
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 1);
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
    }

    public function test_ambiguous_selection_is_never_resubmitted_and_a_different_source_can_be_selected_without_spending_edit_credits(): void
    {
        config(['lightbox-ai.tools.green-grass.limits.free' => 1]);
        $this->correct(extra: ['signals' => ['lawn' => true]]);
        $input = ['tool' => 'green-grass', 'source_signature' => $this->getJson($this->url())->json('data.source.signature')];
        $token = $this->postJson($this->url().'/selection-mask', $input)->assertAccepted()->json('data.token');
        DB::table('lightbox_area_selections')->where('token', $token)->update(['state' => 'submitting']);
        $transport = $this->mock(\App\Services\IguideLab\LabMachineSegmentationTransport::class);
        $transport->shouldNotReceive('submit');
        $job = Queue::pushed(\App\Jobs\DetectLightboxArea::class)->first();
        app()->call([$job, 'handle']);
        $this->postJson($this->url().'/selection-mask', $input)->assertUnprocessable();
        $other = $this->file();
        $this->correct($other, ['signals' => ['lawn' => true]]);
        $transport->shouldReceive('ready')->andReturn(true);
        $this->postJson($this->url($other).'/selection-mask', ['tool' => 'green-grass', 'source_signature' =>
            $this->getJson($this->url($other))->json('data.source.signature')])->assertAccepted();
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 2);
    }

    public function test_expired_masks_get_a_new_generation_and_recent_missing_masks_reuse_the_completed_receipt(): void
    {
        $this->correct(extra: ['signals' => ['lawn' => true]]);
        $input = ['tool' => 'green-grass', 'source_signature' => $this->getJson($this->url())->json('data.source.signature')];
        $endpoint = $this->url().'/selection-mask';
        $token = $this->postJson($endpoint, $input)->assertAccepted()->json('data.token');
        $rows = DB::table('lightbox_area_selections');
        $oldWorker = Queue::pushed(\App\Jobs\DetectLightboxArea::class)->first();
        $disk = Storage::disk(LightboxAiEdit::DISK);
        $oldPath = \App\Services\LightboxAi\EditAreaMasks::path($token);
        $disk->put($oldPath, 'old selection');
        $rows->where('token', $token)->update(['state' => 'ready', 'receipt' => 'old', 'updated_at' => now()->subDays(31)]);
        $this->artisan('lightbox-ai:maintain')->assertSuccessful();
        $disk->assertMissing($oldPath);
        $new = $this->postJson($endpoint, $input)->assertAccepted()->json('data.token');
        $this->assertNotSame($token, $new);
        $this->postJson($endpoint, $input)->assertAccepted()->assertJsonPath('data.token', $new);
        $this->getJson($endpoint.'?'.http_build_query($input + ['mask_token' => $token]))->assertStatus(409);
        $this->assertDatabaseCount('lightbox_area_selections', 1);
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 2);
        $oldWorker->failed(null);
        $this->assertDatabaseHas('lightbox_area_selections', ['token' => $new, 'state' => 'queued']);
        DB::table('lightbox_area_selections')->where('token', $new)->update(['state' => 'ready', 'receipt' => 'confirmed-2']);
        $this->postJson($endpoint, $input)->assertAccepted()->assertJsonPath('data.token', $new);
        $this->assertDatabaseHas('lightbox_area_selections', ['token' => $new, 'state' => 'polling', 'receipt' => 'confirmed-2']);
        $this->postJson($endpoint, $input)->assertAccepted();
        Queue::assertPushed(\App\Jobs\DetectLightboxArea::class, 3);
        $newPath = \App\Services\LightboxAi\EditAreaMasks::path($new);
        $disk->put($newPath, 'restored selection');
        touch($disk->path($newPath), now()->subDays(32)->timestamp);
        DB::table('lightbox_area_selections')->where('token', $new)->update(['state' => 'ready', 'updated_at' => now()]);
        $this->artisan('lightbox-ai:maintain')->assertSuccessful();
        $disk->assertExists($newPath);
    }

    public function test_eligibility_flags_scene_constraints_and_user_settings_are_enforced_before_reserving(): void
    {
        $url = $this->url();
        $this->getJson($url)->assertOk()->assertJsonCount(7, 'data.tools')->assertJsonPath('data.scene.status', 'pending');
        $this->getJson($url)->assertOk();
        Queue::assertPushed(DetectLightboxScene::class, 1);
        $this->postJson($url, $this->request())->assertUnprocessable();
        $this->correct();
        $this->postJson($url, $this->request(['settings' => ['endpoint' => 'untrusted']]))->assertUnprocessable();
        config(['lightbox-ai.tools.twilight.enabled' => false]);
        $this->postJson($url, $this->request(['tool' => 'twilight']))->assertStatus(503);
        $this->postJson($url, $this->request(['tool' => 'green-grass']))->assertUnprocessable();
        $this->postJson($url, $this->request(['tool' => 'extend-vertically', 'settings' => ['ratio' => '1:1']]))->assertUnprocessable();
        config(['services.fal.key' => '']);
        $this->postJson($url, $this->request())->assertStatus(503);
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        Queue::assertNotPushed(ProcessLightboxAiEdit::class);
        config(['lightbox-ai.enabled' => false]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_extend_can_be_reserved_before_any_scene_lookup(): void
    {
        $url = $this->url();
        $this->postJson($url, $this->request(['tool' => 'extend-vertically', 'settings' => ['ratio' => '9:16']]))
            ->assertAccepted()->assertJsonPath('data.settings.ratio', '9:16');
        Queue::assertNotPushed(DetectLightboxScene::class);
        $catalog = $this->getJson($url)->assertOk()->assertJsonPath('data.scene.status', 'pending');
        $this->assertSame(['extend-vertically'], $catalog->json('data.scene.tools'));
        $this->assertTrue(collect($catalog->json('data.tools'))->firstWhere('id', 'extend-vertically')['enabled']);
    }

    public function test_featured_staging_styles_and_existing_furniture_choices_are_accepted(): void
    {
        $url = $this->url();
        config(['studio_providers.scene_classifier.gemini_api_key' => 'fixture', 'studio_providers.virtualstagingai.api_key' => 'fixture',
            'lightbox-ai.tools.virtual-staging.limits.free' => 10]);
        $catalog = $this->postJson($url.'/scene', ['scene' => 'interior', 'signals' => ['emptyRoom' => true]])->assertOk();
        $staging = collect($catalog->json('data.tools'))->firstWhere('id', 'virtual-staging');
        $this->assertSame(['modern', 'scandinavian', 'midcentury', 'coastal'], array_column($staging['styles'], 'value'));
        foreach ($staging['styles'] as $look) $this->assertNotEmpty($look['description']);
        $default = $this->postJson($url, $this->request(['tool' => 'virtual-staging']))->assertAccepted()
            ->assertJsonPath('data.settings.style', 'modern')->json('data.id');
        foreach (array_keys(\App\Services\Studio\VirtualStagingOptions::STYLES) as $style) {
            $response = $this->postJson($url, $this->request(['tool' => 'virtual-staging', 'settings' => ['style' => $style]]))
                ->assertAccepted()->assertJsonPath('data.settings.style', $style);
            if ($style === 'modern') $response->assertJsonPath('data.id', $default);
        }
    }

    public function test_region_shapes_and_scene_routing_are_validated_before_reservation(): void
    {
        $url = $this->url();
        $this->postJson($url.'/scene', ['scene' => 'interior', 'signals' => ['clutter' => true, 'daylight' => true]])->assertOk();
        $job = $this->request();
        $id = $this->postJson($url, $job)->assertAccepted()->assertJsonMissingPath('data.settings.source_scene')->json('data.id');
        $this->assertSame('interior', LightboxAiEdit::findOrFail($id)->options['source_scene']);
        $this->postJson($url, $this->request(['settings' => ['source_scene' => 'exterior']]))->assertUnprocessable();
        $this->correct();
        $this->postJson($url, $job)->assertAccepted()->assertJsonPath('data.id', $id);
        $other = $this->postJson($url, $this->request())->assertAccepted()->json('data.id');
        $this->assertNotEquals($id, $other);
        $this->postJson($url.'/scene', ['scene' => 'interior', 'signals' => ['clutter' => true]])->assertOk();
        $edit = fn ($settings) => $this->request(['tool' => 'declutter', 'settings' => $settings]);
        $polygon = [[0.15, 0.24], [0.48, 0.24], [0.45, 0.71]];
        foreach ([[], ['regions' => [[[-1, 0], [0, 1], [1, 1]]]], ['regions' => [[[0, 0], [0.1, 0.1], [0.2, 0.2]]]],
            ['regions' => [array_fill(0, 257, [0.1, 0.4])]], ['regions' => array_fill(0, 21, $polygon)] ] as $invalid) {
            $this->postJson($url, $edit($invalid))->assertUnprocessable();
        }
        $this->assertDatabaseCount('lightbox_ai_edits', 2);
        $input = $edit(['regions' => [$polygon]]);
        $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.settings.regions.0.0.0', 0.15)
            ->assertJsonPath('data.recipe_version', EditRecipes::DECLUTTER);
        $this->postJson($url, $input)->assertAccepted();
        $this->assertDatabaseCount('lightbox_ai_edits', 3);
    }

    public function test_declutter_replays_the_reserved_recipe_after_an_upgrade_and_rejects_changed_intents(): void
    {
        $url = $this->url();
        $this->postJson($url.'/scene', ['scene' => 'interior', 'signals' => ['clutter' => true]])->assertOk();
        $input = $this->request(['tool' => 'declutter', 'settings' => ['regions' => [[[0.2, 0.2], [0.6, 0.2], [0.6, 0.8]]]]]);
        config(['lightbox-ai.tools.declutter.recipe_version' => 'lightbox-v2']);
        $reserved = $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.recipe_version', 'lightbox-v2')->json('data.id');

        config(['lightbox-ai.tools.declutter.recipe_version' => EditRecipes::DECLUTTER]);
        $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.id', $reserved)->assertJsonPath('data.recipe_version', 'lightbox-v2');
        $this->postJson($url, ['variation' => true] + $input)->assertConflict();
        $this->postJson($url, ['settings' => ['regions' => [[[0.1, 0.2], [0.6, 0.2], [0.6, 0.8]]]]] + $input)->assertConflict();
        $this->postJson($this->url($this->file(['stored_filename' => 'other.jpg', 'path' => 'test/other.jpg'])), $input)->assertConflict();
        Queue::assertPushed(ProcessLightboxAiEdit::class, 1);
        $this->postJson($url, ['idempotency_key' => (string) Str::uuid()] + $input)->assertAccepted()->assertJsonPath('data.recipe_version', EditRecipes::DECLUTTER);
        $this->assertDatabaseCount('lightbox_ai_edits', 2);
        $this->assertDatabaseCount('lightbox_ai_edit_requests', 2);
    }

    public function test_selection_source_is_private_version_checked_and_never_reserves_an_edit(): void
    {
        $catalog = $this->getJson($this->url())->assertOk()->json('data.source');
        $url = $this->url().'/selection-source?source_signature=';
        $this->getJson($url.str_repeat('0', 64))->assertConflict();
        $this->getJson($url.$catalog['signature'])->assertAccepted()->assertJsonPath('data.status', 'preparing');
        Queue::assertPushed(\App\Jobs\PrepareLightboxSelection::class);
        $path = \App\Services\LightboxAi\EditSources::selectionPath($this->shoot->id, $catalog['signature']);
        Storage::disk(LightboxAiEdit::DISK)->put($path, 'exact oriented preview');
        $this->get($url.$catalog['signature'])->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertStreamedContent('exact oriented preview');
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($url.$catalog['signature'])->assertForbidden();
        $this->assertDatabaseCount('lightbox_ai_edit_requests', 0);
        Queue::assertNotPushed(ProcessLightboxAiEdit::class);
    }

    public function test_history_thumbnails_are_private_bounded_and_support_existing_edits(): void
    {
        $this->correct();
        $url = $this->url();
        $id = $this->postJson($url, $this->request())->assertAccepted()->json('data.id');
        $target = $url.'/'.$id.'/thumbnail';
        $this->getJson($target)->assertConflict();
        $disk = Storage::disk(LightboxAiEdit::DISK);
        $image = imagecreatetruecolor(800, 400);
        ob_start();
        imagejpeg($image);
        $disk->put('history-proof.jpg', ob_get_clean());
        $edit = LightboxAiEdit::findOrFail($id);
        $edit->update(['status' => 'ready', 'quota_state' => 'consumed', 'preview_path' => 'history-proof.jpg',
            'preview_mime' => 'image/jpeg', 'expires_at' => now()->addDay()]);
        $response = $this->get($target)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([256, 128], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
        $thumbnail = 'lightbox-edit-'.$id.'-thumbnail.jpg';
        $disk->put($thumbnail, $response->getContent());
        $this->get($target)->assertOk()->assertStreamedContent($disk->get($thumbnail));
        $this->assertDatabaseCount('lightbox_ai_edit_requests', 1);
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($target)->assertNotFound();
        Sanctum::actingAs($this->client);
        $edit->update(['expires_at' => now()->subMinute()]);
        $this->getJson($target)->assertGone();
    }

    public function test_batch_uses_each_approved_source_and_replays_the_same_private_jobs(): void
    {
        Queue::except(ProcessLightboxAiEdit::class);
        $other = $this->file(['filename' => 'Kitchen.jpg']);
        $entries = [];
        foreach ([$this->file, $other] as $file) {
            $entries[] = ['file_id' => $file->id, 'source_version' => 1, 'source_signature' =>
                $this->getJson($this->url($file))->assertOk()->assertJsonPath('data.scene.status', 'pending')->json('data.source.signature'),
                'idempotency_key' => (string) Str::uuid(), 'settings' => ['ratio' => '9:16']];
        }
        $url = '/api/shoots/'.$this->shoot->id.'/ai-edits/batch';
        $payload = ['tool' => 'extend-vertically', 'photos' => $entries];
        $first = $this->postJson($url, $payload)->assertAccepted()->assertJsonCount(2, 'data')->json('data');
        $this->assertSame(array_column($entries, 'file_id'), array_column($first, 'file_id'));
        $this->assertNotEquals($first[0]['job_id'], $first[1]['job_id']);
        $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('data', $first);
        $this->assertDatabaseCount('lightbox_ai_edits', 2);
        $this->assertDatabaseCount('lightbox_ai_edit_requests', 2);
        $this->assertSame(2, DB::table('jobs')->where('queue', 'studio')->count());
        $this->assertSame(['9:16','9:16'], LightboxAiEdit::all()->pluck('options.ratio')->all());
    }

    public function test_invalid_or_over_allowance_batch_rolls_back_earlier_jobs_and_queue_rows(): void
    {
        Queue::except(ProcessLightboxAiEdit::class);
        $entries = [];
        foreach ([$this->file, $this->file(['filename' => 'Hall.jpg'])] as $file) {
            $this->correct($file);
            $entries[] = ['file_id' => $file->id, 'source_version' => 1, 'source_signature' =>
                $this->getJson($this->url($file))->assertOk()->json('data.source.signature'),
                'idempotency_key' => (string) Str::uuid()];
        }
        $post = fn ($items) => $this->postJson('/api/shoots/'.$this->shoot->id.'/ai-edits/batch', ['tool' => 'golden-hour', 'photos' => $items]);
        $stale = $entries;
        $stale[1]['source_version']++;
        $post($stale)->assertConflict();
        $outside = $entries;
        $outside[1]['file_id'] = $this->file(['shoot_id' => Shoot::factory()->create()->id])->id;
        $post($outside)->assertNotFound();
        $post([$entries[0], $entries[0]])->assertUnprocessable();
        config(['lightbox-ai.tools.golden-hour.limits.free' => 1]);
        $post($entries)->assertStatus(429)->assertJsonPath('code', 'generation_limit_reached')
            ->assertJsonPath('tool', 'golden-hour')->assertJsonPath('billing.plan', 'free');
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        $this->assertDatabaseCount('lightbox_ai_edit_requests', 0);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'studio')->count());
    }

    public function test_duplicate_requests_variations_and_reopens_share_only_the_intended_reservations(): void
    {
        $this->correct();
        $url = $this->url();
        $input = $this->request();
        $id = $this->postJson($url, $input)->assertAccepted()->json('data.id');
        $retry = $this->request();
        $this->postJson($url, $retry)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->postJson($url, $input)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->postJson($url, ['tool' => 'extend-vertically'] + $retry)->assertConflict();
        $variant = $this->request(['variation' => true]);
        $second = $this->postJson($url, $variant)->assertAccepted()->json('data.id');
        $this->assertNotSame($id, $second);
        $this->postJson($url, $variant)->assertAccepted()->assertJsonPath('data.id', $second);
        $third = $this->postJson($url, $this->request(['variation' => true]))->assertAccepted()->json('data.id');
        $this->postJson($url, $this->request(['variation' => true]))->assertStatus(429)
            ->assertJsonPath('code', 'generation_limit_reached')->assertJsonPath('billing.plan', 'free');
        $this->postJson($url, $this->request())->assertAccepted()->assertJsonPath('data.id', $third);
        $this->postJson($url, $this->request(['tool' => 'extend-vertically']))->assertAccepted();
        Queue::assertPushed(ProcessLightboxAiEdit::class, 4);
        $job = LightboxAiEdit::findOrFail($id);
        $job->update(['status' => 'ready', 'quota_state' => 'consumed', 'preview_path' => 'proof.jpg',
            'result_path' => 'clean.jpg', 'expires_at' => now()->addDays(30), 'provider_state' => ['source_preview_path' => 'source.jpg']]);
        foreach (['proof.jpg', 'clean.jpg', 'source.jpg'] as $name) Storage::disk(LightboxAiEdit::DISK)->put($name, $name);
        $catalog = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame($job->source_signature, $catalog['source']['signature']);
        $this->assertSame($catalog['source']['signature'], collect($catalog['jobs'])->firstWhere('id', $id)['source_signature']);
        $this->getJson($url.'/'.$id)->assertJsonPath('data.source_signature', $catalog['source']['signature'])
            ->assertJsonPath('data.has_original', true)->assertJsonMissingPath('data.provider_state');
        $this->get($url.'/'.$id.'/preview')->assertOk()->assertStreamedContent('proof.jpg');
        $this->get($url.'/'.$id.'/download')->assertOk()->assertStreamedContent('clean.jpg');
        $this->get($url.'/'.$id.'/original')->assertOk()->assertStreamedContent('source.jpg');
        Sanctum::actingAs($this->manager);
        $this->getJson($url.'/'.$id)->assertNotFound();
        $this->getJson($url.'/'.$id.'/original')->assertNotFound();
        $this->postJson($url.'/'.$id.'/publish', ['expected_version' => 1])->assertNotFound();
        $this->correct();
        $this->postJson($url, $this->request())->assertAccepted();
        $this->assertDatabaseHas('lightbox_ai_edits', ['actor_id' => $this->manager->id, 'quota_owner_id' => $this->manager->id]);
        Sanctum::actingAs($this->client);
        $this->shoot->update(['payment_status' => 'unpaid']);
        $this->getJson($url.'/'.$id.'/download')->assertForbidden();
        $this->postJson($url.'/'.$id.'/publish', ['expected_version' => 1])->assertForbidden();
    }

    public function test_bracket_canonicalization_protects_every_exposure_and_detects_mid_stack_replacement(): void
    {
        $this->shoot->update(['bracket_mode' => 3]);
        $frames = collect([1, 2, 3])->map(fn ($i) => $this->file(['workflow_stage' => 'todo', 'media_type' => 'raw',
            'bracket_group' => 2, 'sequence' => $i, 'filename' => 'DSC_00'.$i.'.CR3']));
        $url = $this->url($frames[2]);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($this->manager);
        $this->correct($frames[1]);
        $signature = $this->getJson($url)->assertOk()->assertJsonPath('data.destination', 'versions')->json('data.source.signature');
        $id = $this->postJson($url, $this->request(['source_signature' => $signature, 'stack_file_ids' => $frames->pluck('id')->all()]))
            ->assertAccepted()->assertJsonPath('data.shoot_file_id', $frames[0]->id)->json('data.id');
        $this->postJson($this->url($frames[1]), $this->request())->assertAccepted()->assertJsonPath('data.id', $id);
        $frames[1]->update(['content_version' => 2]);
        $this->postJson($url, $this->request(['source_signature' => $signature]))->assertConflict();
        $frames[1]->update(['is_hidden' => true]);
        $this->getJson($url.'/'.$id)->assertForbidden();
        $this->postJson($url, $this->request())->assertForbidden();
        Queue::assertPushed(ProcessLightboxAiEdit::class, 1);
    }

    public function test_gallery_eligibility_stale_scene_reconciliation_and_disclosure_survive_reopening(): void
    {
        foreach ([['media_type' => 'floorplan'], ['is_hidden' => true], ['scan_status' => 'infected'],
            ['file_type' => 'video/mp4', 'filename' => 'tour.mp4'], ['is_extra' => true]] as $change) {
            $this->getJson($this->url($this->file($change)))->assertForbidden();
        }
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($this->url())->assertForbidden();
        Sanctum::actingAs($this->client);
        $this->file->update(['treatment' => 'virtual_staging']);
        $this->correct();
        $url = $this->url();
        $this->postJson($url.'/scene', ['scene' => 'interior', 'source_signature' => str_repeat('0', 64)])->assertConflict();
        $id = $this->postJson($url, $this->request())->assertAccepted()->assertJsonPath('data.lineage', ['virtual-staging', 'golden-hour'])->json('data.id');
        $edit = LightboxAiEdit::findOrFail($id);
        $edit->update(['status' => 'reconciling']);
        $this->postJson($url, $this->request(['variation' => true]))->assertConflict();
        $edit->update(['status' => 'published', 'quota_state' => 'consumed', 'published_at' => now(), 'expires_at' => now()->subMonth()]);
        $this->artisan('lightbox-ai:maintain')->assertSuccessful();
        $this->getJson($url)->assertOk()->assertJsonPath('data.jobs.0.id', $id)->assertJsonPath('data.jobs.0.status', 'published');
        Queue::assertPushed(ProcessLightboxAiEdit::class, 1);
    }

    public function test_expiry_refunds_unconfirmed_jobs_and_keeps_the_charge_for_completed_previews(): void
    {
        $this->correct();
        $url = $this->url();
        $id = $this->postJson($url, $this->request())->assertAccepted()->json('data.id');
        $parent = LightboxAiEdit::findOrFail($id);
        $path = 'lightbox-edit-'.$id.'-clean.jpg';
        Storage::disk(LightboxAiEdit::DISK)->put($path, 'clean');
        $parent->update(['status' => 'ready', 'quota_state' => 'consumed', 'expires_at' => now()->addMinute(), 'result_path' => $path]);
        $this->correct(null, ['parent_id' => $id]);
        $child = $this->postJson($url, $this->request(['parent_id' => $id, 'tool' => 'extend-vertically']))->assertAccepted()
            ->assertJsonPath('data.lineage', ['golden-hour', 'extend-vertically'])->json('data.id');
        $this->postJson($url, $this->request(['parent_id' => $id]))->assertUnprocessable();
        $this->travel(2)->minutes();
        $this->getJson($url.'/'.$id.'/download')->assertStatus(410);
        $this->postJson($url, $this->request(['parent_id' => $id]))->assertStatus(410);
        $this->artisan('lightbox-ai:maintain')->assertSuccessful();
        Storage::disk(LightboxAiEdit::DISK)->assertExists($path);
        $this->travel(25)->hours();
        $this->artisan('lightbox-ai:maintain')->assertSuccessful();
        $this->assertDatabaseHas('lightbox_ai_edits', ['id' => $child, 'status' => 'failed', 'quota_state' => 'released']);
        $this->assertDatabaseHas('lightbox_ai_edits', ['id' => $id, 'status' => 'expired', 'quota_state' => 'consumed']);
        Storage::disk(LightboxAiEdit::DISK)->assertMissing($path);
        $data = collect($this->getJson($url)->assertOk()->json('data.tools'))->keyBy('id');
        $this->assertSame(2, $data['golden-hour']['remaining']);
        $this->assertSame(3, $data['extend-vertically']['remaining']);
    }

    public function test_only_live_settled_months_receive_paid_pool_and_reset_on_anniversary(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-02-28 10:00:00 UTC'));
        $subscription = ListingStudioSubscription::create(['client_id' => $this->client->id, 'stripe_account_id' => 'acct_fixture',
            'livemode' => false, 'stripe_customer_id' => 'cus_test', 'stripe_subscription_id' => 'sub_annual',
            'stripe_price_id' => 'annual', 'plan_code' => 'studio', 'plan_name' => 'Studio', 'status' => 'active',
            'sync_status' => 'synced', 'last_paid_at' => now()->subMonth(), 'latest_invoice_status' => 'paid',
            'current_period_start' => '2026-01-31 09:00:00', 'current_period_end' => '2027-01-31 09:00:00']);
        $allowance = app(EditAllowance::class);
        $this->assertSame('free-lifetime', $allowance->period($this->client)['bucket']);
        $subscription->update(['livemode' => true]);
        $period = $allowance->period($this->client);
        $this->assertSame('2026-03-31T09:00:00.000000Z', $period['resets_at']);
        $this->assertSame(10, $allowance->balances($this->client, $period)['golden-hour']['limit']);
        $this->correct();
        $this->postJson($this->url(), $this->request())->assertAccepted();
        $this->assertSame(9, $allowance->balances($this->client, $period)['golden-hour']['remaining']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-03-31 09:00:00 UTC'));
        $this->assertSame(10, $allowance->balances($this->client, $allowance->period($this->client))['golden-hour']['remaining']);
        $subscription->update(['latest_invoice_status' => 'open']);
        $this->assertSame('free', $allowance->period($this->client)['plan']);
    }

    public function test_only_free_clients_get_billing_on_an_otherwise_available_exhausted_tool(): void
    {
        config(['lightbox-ai.tools.golden-hour.limits.free' => 0, 'lightbox-ai.tools.sky-replacement.limits.free' => 0,
            'lightbox-ai.tools.sky-replacement.enabled' => false]);
        $this->correct();
        $catalog = $this->getJson($this->url())->assertOk()->assertJsonPath('data.billing.plan', 'free');
        $tools = collect($catalog->json('data.tools'))->keyBy('id');
        $this->assertTrue($tools['golden-hour']['quota_exhausted']);
        $this->assertFalse($tools['golden-hour']['enabled']);
        $this->assertFalse($tools['sky-replacement']['quota_exhausted']);
        $this->assertFalse($tools['extend-vertically']['quota_exhausted']);

        ListingStudioSubscription::create(['client_id' => $this->client->id, 'stripe_account_id' => 'acct_fixture',
            'livemode' => true, 'stripe_customer_id' => 'cus_starter', 'stripe_subscription_id' => 'sub_starter',
            'stripe_price_id' => 'starter', 'plan_code' => 'starter', 'plan_name' => 'Starter', 'status' => 'active',
            'sync_status' => 'synced', 'last_paid_at' => now(), 'latest_invoice_status' => 'paid',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addDays(29)]);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.billing', null);
        $this->postJson($this->url(), $this->request())->assertStatus(429)->assertJsonPath('billing', null);
        Sanctum::actingAs($this->manager);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.billing', null);
    }

    public function test_simultaneous_sqlite_requests_deduplicate_and_cannot_overspend_the_last_use(): void
    {
        $this->correct();
        $dir = sys_get_temp_dir().'/lightbox-race-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = $dir.'/isolated.sqlite';
        $db = new \PDO('sqlite:'.$path);
        $db->exec('PRAGMA journal_mode=WAL');
        $workers = [];
        try {
            foreach (DB::select("SELECT sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $definition) {
                $db->exec($definition->sql);
            }
            foreach (['users', 'shoots', 'shoot_files', 'lightbox_ai_scenes'] as $table) {
                foreach (DB::table($table)->get() as $row) {
                    $values = (array) $row;
                    $columns = implode(',', array_map(fn ($key) => '"'.$key.'"', array_keys($values)));
                    $statement = $db->prepare('INSERT INTO '.$table.' ('.$columns.') VALUES ('.implode(',', array_fill(0, count($values), '?')).')');
                    $statement->execute(array_values($values));
                }
            }
            foreach (['deduplicate', 'quota'] as $mode) {
                $barrier = $dir.'/'.$mode;
                $workers = [];
                foreach (['a', 'b'] as $key) {
                    $process = new Process([PHP_BINARY, base_path('tests/Fixtures/lightbox-edit-reservation-worker.php'),
                        $path, $barrier, $key, $mode, (string) $this->client->id, (string) $this->shoot->id, (string) $this->file->id], base_path());
                    $process->start();
                    $workers[] = $process;
                }
                $deadline = microtime(true) + 30;
                while (! is_file($barrier.'.a') || ! is_file($barrier.'.b')) {
                    foreach ($workers as $worker) {
                        if (! $worker->isRunning()) $this->fail($worker->getOutput().$worker->getErrorOutput());
                    }
                    if (microtime(true) >= $deadline) $this->fail('Reservation workers did not start.');
                    usleep(10000);
                }
                $db->exec('BEGIN IMMEDIATE');
                touch($barrier);
                // Hold longer than all three LockedWrite backoffs combined (at most 280 ms).
                // SQLite must wait for the writer before taking its reservation read snapshot.
                usleep(400000);
                $db->exec('COMMIT');
                $responses = [];
                foreach ($workers as $worker) {
                    $worker->wait();
                    $output = $worker->getOutput();
                    $diagnostics = $output.$worker->getErrorOutput();
                    $this->assertTrue($worker->isSuccessful(), $diagnostics);
                    try {
                        $responses[] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
                    } catch (\JsonException $e) {
                        $this->fail("Invalid reservation worker response ({$e->getMessage()}):\n".$diagnostics);
                    }
                }
                $statuses = array_column($responses, 'status');
                sort($statuses);
                $this->assertSame($mode === 'quota' ? [202, 429] : [202, 202], $statuses);
                $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM lightbox_ai_edits')->fetchColumn());
                if ($mode === 'deduplicate') $this->assertSame($responses[0]['id'], $responses[1]['id']);
                $db->exec('DELETE FROM lightbox_ai_edits');
                $db->exec('DELETE FROM lightbox_ai_edit_requests');
            }
        } finally {
            foreach ($workers as $worker) if ($worker->isRunning()) $worker->stop();
            $statement = $db = null;
            foreach (glob($dir.'/*') ?: [] as $fixture) unlink($fixture);
            rmdir($dir);
        }
    }
}
