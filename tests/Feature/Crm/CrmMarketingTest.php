<?php

namespace Tests\Feature\Crm;

use App\Models\Crm\CrmCampaign;
use App\Models\Crm\CrmContact;
use App\Models\Crm\CrmDripCampaign;
use App\Models\Crm\CrmDripEnrollment;
use App\Models\Crm\CrmEmailSend;
use App\Models\Crm\CrmEmailTemplate;
use App\Models\User;
use App\Services\Crm\Email\CrmDripService;
use App\Services\Crm\Email\CrmSignatureService;
use App\Services\Crm\Email\CrmSuppression;
use App\Services\Crm\Email\CrmTemplateService;
use Illuminate\Support\Carbon;

class CrmMarketingTest extends CrmTestCase
{
    private function signed(User $user): User
    {
        $sig = app(CrmSignatureService::class)->submit($user, ['name' => $user->name, 'title' => 'Sales', 'sender_email' => 'rep'.$user->id.'@reprophotos.com']);
        app(CrmSignatureService::class)->approve($sig, User::query()->where('role', 'superadmin')->first() ?? $this->superAdmin());

        return $user;
    }

    private function template(string $name, string $kind = 'drip', string $body = '<p>Hello {{first_name}}</p>'): CrmEmailTemplate
    {
        $admin = User::query()->where('role', 'admin')->first() ?? $this->admin();
        $t = app(CrmTemplateService::class)->create($name, $kind, ['subject' => $name, 'body_html' => $body], $admin);
        app(CrmTemplateService::class)->approve(app(CrmTemplateService::class)->submit($t, $admin), $admin);

        return $t->fresh();
    }

    public function test_imported_lists_are_scoped_across_tabs_and_never_expand_an_email_audience(): void
    {
        $this->fakeAcceptedCrmMail();
        $owner = $this->signed($this->rep());
        $other = $this->rep();
        $template = $this->template('Invitations', 'campaign');
        $hidden = $this->contactFor($other, ['email' => 'other@x.com']);
        $one = $this->contactWithMarketingOptIn($owner, ['email' => 'one@x.com']);
        $two = $this->contactWithMarketingOptIn($owner, ['email' => 'two@x.com']);
        $client = $this->contactWithMarketingOptIn($owner, ['email' => 'client@x.com', 'stage' => 'client_pool']);
        $this->actAs($owner);
        $csv = "Name,Email,Segment\nPat,pat@x.com,residential\nOne,one@x.com,commercial\nHidden,other@x.com,commercial";
        $input = ['csv' => $csv, 'list_name' => 'Open house', 'include_matches' => true];
        $id = $this->postJson('/api/crm/imports/commit', $input)->assertOk()->assertJsonPath('created', 1)
            ->assertJsonPath('added', 2)->json('list_id');
        $this->postJson('/api/crm/imports/commit', $input)->assertOk()->assertJsonPath('added', 0);
        $this->postJson("/api/crm/lists/$id", ['action' => 'add', 'ids' => [$hidden->id]])->assertNotFound();
        $this->postJson("/api/crm/lists/$id", ['action' => 'add', 'ids' => [$client->id]])->assertOk();
        $this->getJson('/api/crm/lists')->assertOk()->assertJsonPath('data.0.count', 3);
        $this->getJson("/api/crm/contacts?list_id=$id&group=prospects")->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/crm/contacts?list_id=$id&group=clients")->assertOk()->assertJsonPath('meta.total', 1);
        $draft = ['name' => 'Invite', 'template_id' => $template->id, 'audience' => ['list_id' => $id, 'list_group' => 'prospects']];
        $cid = $this->postJson('/api/crm/campaigns', $draft)->assertCreated()->assertJsonPath('campaign.audience_summary.reachable', 1)
            ->assertJsonMissingPath('campaign.audience.list_snapshot')->json('campaign.id');
        $test = ['key' => (string) \Illuminate\Support\Str::uuid(), 'to' => 'other@x.com'];
        $this->postJson("/api/crm/campaigns/$cid/test-copy", $test)->assertOk()->assertJsonPath('status', 'sent');
        $this->postJson("/api/crm/campaigns/$cid/test-copy", $test)->assertOk();
        $this->assertSame($owner->email, CrmEmailSend::where('source_type', 'campaign_test')->sole()->to_email);
        $this->postJson("/api/crm/lists/$id", ['action' => 'add', 'ids' => [$two->id]])->assertOk();
        $this->patchJson("/api/crm/campaigns/$cid", ['audience' => []])->assertOk()->assertJsonPath('campaign.audience_summary.reachable', 1);
        $one->forceFill(['stage' => 'client_pool'])->save();
        $this->getJson("/api/crm/campaigns/$cid")->assertOk()->assertJsonPath('campaign.audience_summary.reachable', 0);
        $this->actAs($other);
        $this->getJson("/api/crm/contacts?list_id=$id")->assertNotFound();
        $this->postJson('/api/crm/campaigns', $draft)->assertNotFound();
        $this->actAs($owner);
        $this->postJson("/api/crm/lists/$id", ['action' => 'delete'])->assertOk();
        $this->getJson("/api/crm/campaigns/$cid")->assertOk()->assertJsonPath('campaign.audience_summary.total', 0);
        $this->postJson("/api/crm/campaigns/$cid/submit")->assertUnprocessable();
        $this->assertDatabaseHas('crm_contacts', ['id' => $one->id]);
        $empty = $this->postJson('/api/crm/lists', ['name' => 'Empty'])->assertCreated()->json('id');
        $draft['audience']['list_id'] = $empty;
        $this->postJson('/api/crm/campaigns', $draft)->assertUnprocessable();
    }

    public function test_client_account_group_is_admin_only_and_fails_closed(): void
    {
        $template = $this->template('Client news', 'campaign');
        $rep = $this->actAs($this->rep());
        $draft = ['name' => 'News', 'template_id' => $template->id, 'audience' => ['account_group' => 'client']];
        $this->getJson('/api/crm/meta')->assertOk()->assertJsonPath('can.select_client_accounts', false);
        $this->getJson('/api/crm/campaigns/client-audience')->assertForbidden();
        $this->postJson('/api/crm/campaigns', $draft)->assertForbidden();
        $this->contactWithMarketingOptIn($rep, ['email' => 'prospect@x.com']);
        $this->actAs($this->superAdmin());
        $this->getJson('/api/crm/meta')->assertOk()->assertJsonPath('can.select_client_accounts', true);
        $this->getJson('/api/crm/campaigns/client-audience')->assertOk()->assertJsonPath('total', 0);
        $this->postJson('/api/crm/campaigns', $draft)->assertUnprocessable()->assertJsonValidationErrors('audience');
        foreach ([['account_group' => 'salesRep'], ['account_group' => 'client', 'list_id' => 1],
            ['account_group' => 'client', 'account_snapshot' => [1]], ['roles' => ['client']], ['contact_ids' => []]] as $bad) {
            $this->postJson('/api/crm/campaigns', ['audience' => $bad] + $draft)->assertUnprocessable();
        }
        $this->assertDatabaseCount('crm_campaigns', 0);
        User::factory()->create(['email' => 'client@x.com']);
        $this->contactFor($rep, ['email' => 'client@x.com']);
        $id = $this->postJson('/api/crm/campaigns', $draft)->assertCreated()
            ->assertJsonPath('campaign.audience_summary.reachable', 0)
            ->assertJsonPath('campaign.audience_summary.no_consent', 1)->json('campaign.id');
        $this->postJson("/api/crm/campaigns/$id/submit")->assertUnprocessable();
    }

    public function test_client_account_campaign_freezes_matching_accounts_and_rechecks_before_delivery(): void
    {
        $this->fakeAcceptedCrmMail();
        $owner = $this->signed($this->admin());
        $rep = $this->rep();
        $template = $this->template('Client news', 'campaign');
        $accounts = [];
        foreach (['one' => [], 'two' => [], 'three' => [], 'four' => [], 'five' => [],
            'locked' => ['locked_at' => now()], 'bad' => ['email_status' => 'bounced'],
            'sample' => ['name' => 'Test Client'], 'other' => ['role' => 'photographer']] as $key => $extra) {
            $accounts[$key] = User::factory()->create(['email' => $key.'@x.com'] + $extra);
            $this->contactWithMarketingOptIn($rep, ['email' => $key.'@x.com']);
        }
        $this->contactWithMarketingOptIn($rep, ['email' => 'ONE@x.com']);
        $this->contactWithMarketingOptIn($rep, ['email' => 'outside@x.com']);
        User::factory()->create(['email' => 'absent@x.com']);
        $absent = $this->contactFor($rep, ['email' => 'absent@x.com']);
        User::factory()->photographer()->create(['account_status' => 'locked']);
        $this->actAs($owner);
        $this->getJson('/api/crm/campaigns/client-audience')->assertOk()->assertJsonPath('total', 6)
            ->assertJsonPath('reachable', 5)->assertJsonMissingPath('account_snapshot');
        $draft = ['name' => 'News', 'template_id' => $template->id, 'audience' => ['account_group' => 'client']];
        $id = $this->postJson('/api/crm/campaigns', $draft)->assertCreated()
            ->assertJsonPath('campaign.audience', ['account_group' => 'client'])
            ->assertJsonPath('campaign.audience_summary.total', 6)
            ->assertJsonPath('campaign.audience_summary.reachable', 5)->json('campaign.id');
        $this->patchJson("/api/crm/campaigns/$id", ['audience' => []])->assertOk()->assertJsonPath('campaign.audience.account_group', 'client');
        $this->postJson("/api/crm/campaigns/$id/schedule")->assertUnprocessable();
        $this->postJson("/api/crm/campaigns/$id/submit")->assertOk();
        $this->postJson("/api/crm/campaigns/$id/approve")->assertOk();
        $this->postJson("/api/crm/campaigns/$id/schedule")->assertOk();

        $accounts['two']->forceFill(['locked_at' => now()])->save();
        $accounts['three']->forceFill(['email' => 'changed@x.com'])->save();
        $accounts['four']->forceFill(['role' => 'photographer'])->save();
        app(CrmSuppression::class)->suppress('five@x.com', 'unsubscribe', 'link');
        app(\App\Services\Crm\Email\CrmMarketingConsent::class)->record($absent, true, 'written', $rep);
        User::factory()->create(['email' => 'outside@x.com']);
        $this->getJson("/api/crm/campaigns/$id")->assertOk()->assertJsonPath('campaign.audience_summary.reachable', 1);
        $this->artisan('crm:send-due')->assertSuccessful();
        $this->assertSame('one@x.com', CrmEmailSend::where('source_type', 'campaign')->sole()->to_email);
        $this->getJson("/api/crm/campaigns/$id")->assertOk()->assertJsonPath('campaign.delivery_summary.skipped', 4);
    }

    private function liveDrip(): CrmDripCampaign
    {
        $admin = User::query()->where('role', 'admin')->first() ?? $this->admin();
        $drip = CrmDripCampaign::query()->where('length_key', '12_weeks')->firstOrFail();
        app(CrmDripService::class)->saveSteps($drip, [
            ['send_day' => 0, 'template_id' => $this->template('Welcome')->id],
            ['send_day' => 7, 'template_id' => $this->template('Twilight')->id],
            ['send_day' => 14, 'label' => 'Placeholder step 3'],
            ['send_day' => 28, 'template_id' => $this->template('Gallery')->id],
        ], $admin);
        app(CrmDripService::class)->publish($drip, $admin);

        return $drip->fresh();
    }

    public function test_three_drips_ship_with_placeholder_steps_and_only_admins_build(): void
    {
        $this->assertSame(3, CrmDripCampaign::query()->count());
        $drip = CrmDripCampaign::query()->firstOrFail();
        $this->actAs($this->rep());
        $this->assertSame([], $this->getJson('/api/crm/drips')->assertOk()->json('data'));
        $this->putJson("/api/crm/drips/{$drip->id}", ['steps' => [['send_day' => 0]]])->assertForbidden();

        $this->actAs($this->admin());
        $this->assertCount(3, $this->getJson('/api/crm/drips')->json('data'));
        $this->getJson("/api/crm/drips/{$drip->id}")->assertOk()->assertJsonPath('drip.draft_steps.0.status', 'placeholder');
        $this->postJson("/api/crm/drips/{$drip->id}/publish")->assertUnprocessable();
    }

    public function test_drip_sends_due_steps_skips_placeholders_and_keeps_one_active_drip(): void
    {
        $this->fakeAcceptedCrmMail();
        $rep = $this->signed($this->rep());
        $drip = $this->liveDrip();
        $contact = $this->contactWithMarketingOptIn($rep, ['email' => 'dana@x.com']);
        $this->actAs($rep);

        $this->postJson("/api/crm/contacts/{$contact->id}/drip", ['campaign_id' => $drip->id])->assertCreated();
        $this->artisan('crm:send-due')->assertSuccessful();
        $this->assertSame(1, CrmEmailSend::query()->where('source_type', 'drip')->count());

        Carbon::setTestNow(now()->addDays(7)->setTime(9, 0));
        $this->artisan('crm:send-due')->assertSuccessful();
        $this->assertSame(2, CrmEmailSend::query()->where('source_type', 'drip')->count());

        Carbon::setTestNow(now()->addDays(7));
        $this->artisan('crm:send-due')->assertSuccessful(); // day 14 is a placeholder
        $this->assertSame(2, CrmEmailSend::query()->where('source_type', 'drip')->count());
        $this->assertSame(14, CrmDripEnrollment::query()->firstOrFail()->last_sent_day);

        // Enrolling in another drip ends the first.
        $other = CrmDripCampaign::query()->where('length_key', '6_months')->firstOrFail();
        app(CrmDripService::class)->saveSteps($other, [['send_day' => 0, 'template_id' => $this->template('Nurture 1')->id]], $this->admin());
        app(CrmDripService::class)->publish($other, User::query()->where('role', 'admin')->first());
        $this->actAs($rep);
        $this->postJson("/api/crm/contacts/{$contact->id}/drip", ['campaign_id' => $other->id])->assertCreated();
        $this->assertSame(1, CrmDripEnrollment::query()->where('status', 'active')->count());
        $this->assertSame('replaced', CrmDripEnrollment::query()->where('campaign_id', $drip->id)->value('stop_reason'));
        Carbon::setTestNow();
    }

    public function test_editing_a_live_drip_changes_only_future_steps(): void
    {
        $this->fakeAcceptedCrmMail();
        $rep = $this->signed($this->rep());
        $drip = $this->liveDrip();
        $contact = $this->contactWithMarketingOptIn($rep, ['email' => 'dana@x.com']);
        app(CrmDripService::class)->enrol($contact, $drip, $rep);
        $this->artisan('crm:send-due');

        $admin = User::query()->where('role', 'admin')->first();
        app(CrmDripService::class)->saveSteps($drip, [
            ['send_day' => 0, 'template_id' => $this->template('Welcome v2')->id],
            ['send_day' => 10, 'template_id' => $this->template('New day 10')->id],
        ], $admin);
        app(CrmDripService::class)->publish($drip, $admin);

        $enrollment = CrmDripEnrollment::query()->firstOrFail();
        $this->assertSame(0, $enrollment->last_sent_day);
        $this->assertSame(10, (int) round($enrollment->started_at->copy()->startOfDay()->diffInDays($enrollment->next_send_at->copy()->startOfDay())));
    }

    public function test_drip_stops_on_booked_lost_unsubscribe_and_reply_and_rep_is_told(): void
    {
        $this->fakeAcceptedCrmMail();
        $rep = $this->signed($this->rep());
        $drip = $this->liveDrip();
        $a = $this->contactWithMarketingOptIn($rep, ['email' => 'a@x.com']);
        $b = $this->contactWithMarketingOptIn($rep, ['email' => 'b@x.com']);
        $c = $this->contactWithMarketingOptIn($rep, ['email' => 'c@x.com']);
        $d = $this->contactWithMarketingOptIn($rep, ['email' => 'd@x.com']);
        foreach ([$a, $b, $c, $d] as $contact) {
            app(CrmDripService::class)->enrol($contact, $drip, $rep);
        }

        app(\App\Services\Crm\CrmStageService::class)->move($a, CrmContact::STAGE_BOOKED, null, 'system');
        app(\App\Services\Crm\CrmStageService::class)->markLost($b, 'price', null, $rep);
        app(CrmSuppression::class)->suppress('c@x.com', 'unsubscribe', 'link');
        $this->actAs($rep);
        $this->postJson("/api/crm/contacts/{$d->id}/replied")->assertOk();

        $reasons = CrmDripEnrollment::query()->orderBy('id')->pluck('stop_reason')->all();
        $this->assertSame(['booked', 'lost', 'unsubscribe', 'reply'], $reasons);
        $this->assertSame(3, \App\Models\Crm\CrmNotice::query()->where('user_id', $rep->id)->where('type', 'drip_stopped')->count());
    }

    public function test_campaign_creation_rejects_other_template_kinds_and_unapproved_or_retired_templates(): void
    {
        $admin = $this->admin();
        $templates = app(CrmTemplateService::class);
        $draft = $templates->create('Draft', 'campaign', ['subject' => 'Draft', 'body_html' => '<p>Draft</p>'], $admin);
        $retired = $this->template('Retired', 'campaign');
        $templates->retire($retired, $admin);
        $invalid = [$draft, $retired];
        foreach (['drip', 'one_off', 'recruiting'] as $kind) {
            $invalid[] = $this->template($kind, $kind);
        }

        $this->actAs($this->rep());
        foreach ($invalid as $template) {
            $this->postJson('/api/crm/campaigns', ['name' => 'Invite', 'template_id' => $template->id])
                ->assertUnprocessable()->assertJsonValidationErrors('template_id');
        }
        $this->assertDatabaseCount('crm_campaigns', 0);
    }

    public function test_campaign_uses_only_its_own_approved_version_even_when_a_newer_draft_exists(): void
    {
        $admin = $this->admin();
        $template = $this->template('Approved', 'campaign', '<p>Approved body</p>');
        $approvedId = $template->approved_version_id;
        $draft = app(CrmTemplateService::class)->saveVersion($template, ['subject' => 'Draft', 'body_html' => '<p>Draft body</p>'], $admin);
        $other = $this->template('Other', 'campaign');
        $this->actAs($this->rep());
        $input = ['name' => 'Invite', 'template_id' => $template->id];
        $this->postJson('/api/crm/campaigns', $input)->assertCreated();

        foreach ([$draft->id, $other->approved_version_id] as $invalidId) {
            $template->forceFill(['approved_version_id' => $invalidId])->save();
            $this->postJson('/api/crm/campaigns', $input)->assertUnprocessable()->assertJsonValidationErrors('template_id');
        }
        $campaign = CrmCampaign::query()->sole();
        $this->assertSame($approvedId, $campaign->template_version_id);
        $this->assertSame('Approved', $campaign->subject);
        $this->assertSame('<p>Approved body</p>', $campaign->body_html);
    }

    public function test_campaign_approval_flow_and_edit_after_approval_returns_to_review(): void
    {
        $this->fakeAcceptedCrmMail();
        $rep = $this->signed($this->rep());
        $template = $this->template('Winter refresh', 'campaign');
        $mine = $this->contactWithMarketingOptIn($rep, ['email' => 'mine@x.com', 'segment' => 'residential']);
        $this->contactWithMarketingOptIn($this->rep(), ['email' => 'theirs@x.com', 'segment' => 'residential']);
        $this->actAs($rep);

        $id = $this->postJson('/api/crm/campaigns', ['name' => 'Winter', 'template_id' => $template->id, 'audience' => ['segment' => 'residential']])->assertCreated()->json('campaign.id');
        $this->getJson("/api/crm/campaigns/{$id}")->assertJsonPath('campaign.audience_summary.total', 1);
        $this->postJson("/api/crm/campaigns/{$id}/approve")->assertForbidden();
        $this->patchJson("/api/crm/campaigns/{$id}", ['body_html' => '<p>The fastest turnaround in DC, guaranteed.</p>'])->assertOk();
        $this->postJson("/api/crm/campaigns/{$id}/submit")->assertOk()->assertJsonPath('campaign.status', 'submitted')->assertJsonPath('campaign.content_check.passed', false);

        $admin = $this->actAs($this->admin());
        $this->postJson("/api/crm/campaigns/{$id}/send-back", ['comment' => 'Remove the claims'])->assertOk()->assertJsonPath('campaign.status', 'sent_back');

        $this->actAs($rep);
        $this->patchJson("/api/crm/campaigns/{$id}", ['body_html' => '<p>Next-day delivery on twilight shoots.</p>'])->assertOk();
        $this->postJson("/api/crm/campaigns/{$id}/submit")->assertOk();
        $this->actAs($admin);
        $this->postJson("/api/crm/campaigns/{$id}/approve")->assertOk()->assertJsonPath('campaign.status', 'approved');

        $this->actAs($rep);
        $this->patchJson("/api/crm/campaigns/{$id}", ['subject' => 'Changed'])->assertOk()->assertJsonPath('campaign.status', 'submitted');
        $this->actAs($admin);
        $this->postJson("/api/crm/campaigns/{$id}/approve")->assertOk();
        $this->actAs($rep);
        $this->postJson("/api/crm/campaigns/{$id}/schedule")->assertOk()->assertJsonPath('campaign.status', 'scheduled');

        $this->artisan('crm:send-due')->assertSuccessful();
        $campaign = CrmCampaign::query()->findOrFail($id);
        $this->assertSame('sent', $campaign->status);
        $this->assertSame(1, $campaign->recipient_count);
        $this->assertSame(['mine@x.com'], CrmEmailSend::query()->where('source_type', 'campaign')->pluck('to_email')->all());
        $this->assertSame($mine->id, CrmEmailSend::query()->where('source_type', 'campaign')->value('contact_id'));
    }

    public function test_uncertain_delivery_holds_both_campaign_and_drip_without_claiming_a_send(): void
    {
        $this->fakeAcceptedCrmMail();
        $transport = $this->mock(\App\Services\Crm\Email\Transport\CrmMailTransport::class);
        $transport->shouldReceive('name')->andReturn('resend');
        $transport->shouldReceive('send')->twice()->andReturn(['status' => 'uncertain', 'error' => 'No confirmation', 'provider_message_id' => null]);
        $rep = $this->signed($this->rep());
        $contact = $this->contactWithMarketingOptIn($rep, ['email' => 'person@example.com']);
        $drip = $this->liveDrip();
        $enrollment = app(CrmDripService::class)->enrol($contact, $drip, $rep);
        $template = $this->template('Sample campaign', 'campaign');
        $campaign = CrmCampaign::create(['name' => 'Sample', 'owner_id' => $rep->id, 'template_id' => $template->id,
            'template_version_id' => $template->approved_version_id, 'subject' => 'Sample', 'body_html' => '<p>Hello</p>',
            'audience' => ['contact_ids' => [$contact->id]], 'status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);
        $this->artisan('crm:send-due')->assertSuccessful();
        $this->artisan('crm:send-due')->assertSuccessful();
        $this->assertSame('delivery_review', $enrollment->fresh()->stop_reason);
        $this->assertSame(0, (int) $enrollment->fresh()->steps_sent);
        $this->assertSame('needs_review', $campaign->fresh()->status);
        $this->assertSame(0, (int) $campaign->fresh()->recipient_count);
        $this->assertNull($contact->fresh()->last_contacted_at);
    }

    public function test_reps_see_only_their_own_campaigns(): void
    {
        $rep = $this->rep();
        $other = $this->rep();
        $template = $this->template('T', 'campaign');
        $campaign = CrmCampaign::create(['name' => 'Theirs', 'owner_id' => $other->id, 'template_id' => $template->id, 'template_version_id' => $template->approved_version_id, 'subject' => 's', 'body_html' => '<p>x</p>', 'audience' => [], 'status' => 'draft']);
        $this->actAs($rep);

        $this->assertSame([], $this->getJson('/api/crm/campaigns')->json('data'));
        $this->getJson("/api/crm/campaigns/{$campaign->id}")->assertNotFound();
    }
}
