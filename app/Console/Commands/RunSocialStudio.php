<?php

namespace App\Console\Commands;

use App\Jobs\ProcessSocialPost;
use App\Services\SocialStudio\SocialDesigns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RunSocialStudio extends Command
{
    protected $signature = 'social-studio:tick';

    protected $description = 'Queue due Social Studio reminders and approved posts, then create review-only drafts';

    public function handle(SocialDesigns $designs): int
    {
        $now = now('UTC');
        $ids = DB::table('social_posts')->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('status', 'scheduled')->where('scheduled_at', '<=', $now))
            ->orWhere(fn ($q) => $q->where('status', 'processing')->where('next_check_at', '<=', $now))
            ->orWhere(fn ($q) => $q->where('status', 'dispatching')->where('updated_at', '<', $now->copy()->subMinutes(10))))
            ->orderBy('scheduled_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            ProcessSocialPost::dispatch($id)->onConnection('database');
        }

        $rules = DB::table('social_draft_rules')->where('enabled', true)->where('expires_at', '>', $now)
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', $now->copy()->subMinutes(5)))
            ->orderBy('last_checked_at')->limit(25)->get();
        $errors = 0;
        foreach ($rules as $rule) {
            try {
                $designs->generate($rule);
            } catch (\Throwable $exception) {
                // Keep working for other clients. No design content or credentials in logs.
                logger()->error('Social Studio draft rule failed', ['exception' => $exception::class, 'client' => $rule->client_id]);
                $errors++;
            }
        }
        $this->line("Queued {$ids->count()} posts. Checked {$rules->count()} draft rules. {$errors} rule failures.");

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
