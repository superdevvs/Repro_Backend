<?php

namespace App\Services\StudioVideo;

use App\Models\StudioWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Checks custom AI Motion prompts before anything is paid for, with OpenAI's moderation endpoint
 * (no charge). Results are cached per prompt. If the check can't run, custom prompts are refused
 * rather than sent unchecked; effect presets are RePro's own text and need no check.
 */
class MotionPromptModeration
{
    private const MODEL = 'omni-moderation-latest';

    public function assertAllowed(StudioWorkspace $workspace): void
    {
        $prompts = [];
        if (isset($workspace->config['timeline']['continuousReel'])) {
            // Check both stages before the first paid submission.
            $take = array_values(ContinuousReel::plan($workspace))[0];
            $prompts[$take['prompt']] = 'the Reel';
            if (isset($take['returnPrompt'])) {
                $prompts[$take['returnPrompt']] = 'the loop ending';
            }
        } else {
            foreach ($workspace->config['timeline']['variants'] ?? [] as $v => $variant) {
                foreach (array_values($variant['clips'] ?? []) as $c => $clip) {
                    $prompt = trim((string) ($clip['effect']['prompt'] ?? ''));
                    if ($prompt !== '') {
                        $prompts[$prompt] ??= 'clip '.($c + 1).(count($workspace->config['timeline']['variants']) > 1 ? ' in Video '.($v + 1) : '');
                    }
                }
            }
        }
        foreach ($prompts as $prompt => $where) {
            $verdict = $this->verdict($prompt);
            if ($verdict === 'flagged') {
                throw ValidationException::withMessages(['workspace' => "The AI Motion text for {$where} can't be used. Describe the movement in the home (for example \"curtains move in a soft breeze\") and try again."]);
            }
            if ($verdict !== 'allowed') {
                throw ValidationException::withMessages(['workspace' => "AI Motion text can't be checked right now, so {$where} can't be created yet. Try again shortly, or choose an effect instead."]);
            }
        }
    }

    /** 'allowed', 'flagged' or 'unavailable'. */
    public function verdict(string $prompt): string
    {
        $key = 'studio-video-motion-check:'.hash('sha256', self::MODEL.'|'.$prompt);
        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }
        $apiKey = config('services.openai.api_key');
        if (! filled($apiKey)) {
            return 'unavailable';
        }
        try {
            $response = Http::withToken($apiKey)->acceptJson()->timeout(15)
                ->post('https://api.openai.com/v1/moderations', ['model' => self::MODEL, 'input' => $prompt]);
        } catch (\Throwable $exception) {
            report($exception);

            return 'unavailable';
        }
        $flagged = $response->successful() ? $response->json('results.0.flagged') : null;
        if (! is_bool($flagged)) {
            return 'unavailable';
        }
        $verdict = $flagged ? 'flagged' : 'allowed';
        Cache::put($key, $verdict, now()->addDays(30));

        return $verdict;
    }
}
