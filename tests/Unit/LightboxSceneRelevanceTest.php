<?php

namespace Tests\Unit;

use App\Models\{LightboxAiEdit, ShootFile};
use App\Services\LightboxAi\EditScenes;
use Tests\TestCase;

class LightboxSceneRelevanceTest extends TestCase
{
    public function test_scene_suggestions_require_visible_evidence_and_skip_prior_treatments(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 1));
        $service = new EditScenes;
        foreach (array_keys(config('lightbox-ai.tools')) as $tool) config(["lightbox-ai.tools.{$tool}.enabled" => true]);
        $outside = ['scene' => 'exterior', 'signals' => ['lawn' => true, 'daylight' => true, 'sky' => true]];
        $this->assertSame(['green-grass', 'twilight'], $service->present('ready', $outside, null)['suggestions']);
        $child = new LightboxAiEdit(['lineage' => ['green-grass', 'golden-hour']]);
        $this->assertSame(['sky-replacement', 'extend-vertically'], $service->present('ready', $outside, $child)['tools']);
        $published = new ShootFile(['ai_editing_metadata' => ['lineage' => ['green-grass', 'twilight']]]);
        $this->assertSame(['sky-replacement', 'extend-vertically'], $service->present('ready', $outside, null, $published)['tools']);
        foreach (['interior', 'unknown', 'exterior'] as $scene) {
            $this->assertSame(['extend-vertically'], $service->present('ready', ['scene' => $scene, 'signals' => ['portraitSuitable' => false]], null)['tools']);
        }
        $inside = ['scene' => 'interior', 'signals' => ['emptyRoom' => true, 'sky' => true, 'daylight' => true]];
        $this->assertSame(['virtual-staging', 'golden-hour', 'extend-vertically'], $service->present('ready', $inside, null)['tools']);
        $this->assertSame(['golden-hour', 'extend-vertically'], $service->present('ready', $inside, new LightboxAiEdit(['lineage' => ['virtual-staging']]))['tools']);
        foreach (['pending', 'unavailable', 'manual'] as $status) {
            $this->assertSame(['extend-vertically'], $service->present($status, [], null)['tools']);
        }
        $this->assertSame([], $service->present('unavailable', [], new LightboxAiEdit(['lineage' => ['extend-vertically']]))['tools']);
    }
}
