<?php

namespace App\Services\MediaEnhance;

use App\Exceptions\EnhancementInputException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class HiggsfieldVideo
{
    public function __construct(private HiggsfieldMcp $mcp) {}

    /** Verify the incoming grant without uploading media, spending credits, or replacing the current connection. */
    public function verifyConnection(string $workspace, string $accessToken): array
    {
        $mcp = $this->mcp->usingToken($accessToken);
        $identity = $this->workspace($workspace, $mcp);
        if (($identity['plan_type'] ?? '') !== 'ultra') throw new RuntimeException('The selected workspace requires Ultra.');
        foreach (['generate_video', 'media_upload', 'media_confirm', 'jobs_wait'] as $tool) {
            if (! $mcp->supports($tool)) throw new RuntimeException('The required Higgsfield video tools are unavailable.');
        }
        $modelId = ['model_id' => 'topaz_video'];
        $schema = $mcp->supports('models_get') ? $mcp->call('models_get', $modelId)
            : $mcp->call('models_explore', ['action' => 'get'] + $modelId);
        $model = isset($schema['id']) ? $schema : collect($schema['items'] ?? [])->firstWhere('id', 'topaz_video');
        $resolution = collect($model['parameters'] ?? [])->firstWhere('name', 'resolution');
        $roles = collect($model['medias'] ?? [])->pluck('roles')->flatten();
        if (($model['id'] ?? null) !== 'topaz_video' || ($model['output_type'] ?? null) !== 'video'
            || ! $roles->contains('video_references') || ! in_array('1080p', $resolution['options'] ?? [], true)) {
            throw new RuntimeException('The Ultra workspace does not expose compatible Topaz video enhancement.');
        }
        return ['plan' => 'ultra', 'workspace_id' => $workspace];
    }

    public function submit(string $path, string $sourceName, array $probe, string $workspace, callable $beforeSubmission, ?bool $pro = null): array
    {
        $limit = TopazVideo::maxDurationSeconds($pro, 'higgsfield');
        if ($probe['duration'] > $limit) throw new EnhancementInputException("Higgsfield enhancement supports clips up to {$limit} seconds.");
        $edges = [$probe['width'], $probe['height']];
        sort($edges);
        $resolution = match ($edges) {
            [1080, 1920] => '1080p',
            [2160, 3840] => '2160p',
            default => throw new EnhancementInputException('Choose a 1080p or 4K widescreen or vertical video to preserve its original dimensions.'),
        };
        if ($resolution === '2160p' && ! config('services.topaz.higgsfield_4k')) {
            throw new EnhancementInputException('This workspace is accepting 1080p video enhancements.');
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $extension = strtolower(pathinfo($sourceName, PATHINFO_EXTENSION));
        if (! str_starts_with((string) $type, 'video/') || ! preg_match('/^[a-z0-9]{2,5}$/D', $extension)) {
            throw new EnhancementInputException('Higgsfield requires a video with a recognized container and filename extension.');
        }
        if (filesize($path) > 1073741824) throw new EnhancementInputException('The video exceeds the 1 GB input limit.');

        $active = $this->workspace($workspace, $this->mcp);
        if (($active['plan_type'] ?? '') !== 'ultra' || ($active['credits'] ?? 0) <= 0) {
            throw new EnhancementInputException('The connected Ultra workspace is unavailable or has no credits.');
        }
        if (! $this->mcp->supports('generate_video') || ! $this->mcp->supports('jobs_wait')) {
            throw new RuntimeException('Higgsfield video enhancement is unavailable on this connection.');
        }
        $upload = $this->mcp->call('media_upload', ['filename' => 'video.'.$extension, 'content_type' => $type,
            'workspace_id' => $workspace])['uploads'][0] ?? [];
        $id = $upload['media_id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id) || ($upload['method'] ?? '') !== 'PUT'
            || (($upload['workspace_id'] ?? $workspace) !== $workspace) || ! $this->isTrustedUrl($upload['upload_url'] ?? '', 'upload')) {
            throw new RuntimeException('Invalid Higgsfield upload destination.');
        }
        $stream = fopen($path, 'rb');
        try {
            $response = Http::withoutRedirecting()->connectTimeout(8)->timeout(150)->withBody($stream, $type)->put($upload['upload_url']);
            if (! $response->successful()) throw new RuntimeException('Higgsfield source upload failed.');
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new RuntimeException('Higgsfield source upload was interrupted.');
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
        $confirmed = $this->mcp->call('media_confirm', ['media_id' => $id, 'type' => 'video', 'workspace_id' => $workspace]);
        if (($confirmed['results'][0]['media_id'] ?? null) !== $id) throw new RuntimeException('The source video was not confirmed.');

        // Re-check the active workspace immediately before the only billable call.
        $this->workspace($workspace, $this->mcp);
        $params = ['model' => 'topaz_video', 'resolution' => $resolution,
            'aspect_ratio' => $probe['width'] > $probe['height'] ? '16:9' : '9:16',
            'duration' => (int) ceil($probe['duration']), 'count' => 1,
            'medias' => [['role' => 'video', 'value' => $id]], 'enhancement' => ['model' => 'prob-4']];
        $beforeSubmission();
        $data = $this->mcp->call('generate_video', ['params' => $params]);
        $job = $data['results'][0] ?? [];
        if (! Str::isUuid($job['id'] ?? '') || count($data['results'] ?? []) !== 1 || ($job['model'] ?? '') !== 'topaz_video'
            || ($job['type'] ?? '') !== 'video') throw new RuntimeException('The Higgsfield submission needs reconciliation.');
        return ['id' => $job['id'], 'workspace' => $workspace, 'original' => true];
    }

    public function result(string $id, string $workspace): array
    {
        $this->workspace($workspace, $this->mcp);
        $data = $this->mcp->call('jobs_wait', ['jobs' => [['index' => 0, 'job_id' => $id]], 'timeout_seconds' => 0]);
        $job = $data['jobs'][0] ?? [];
        if (($job['job_id'] ?? '') !== $id || (($job['model'] ?? 'topaz_video') !== 'topaz_video')
            || (($job['type'] ?? 'video') !== 'video')) throw new RuntimeException('Unexpected Higgsfield job receipt.');
        return $job;
    }

    public function isTrustedUrl(string $url, string $operation): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return false;
        $hosts = config('services.topaz.higgsfield_'.$operation.'_hosts', []);
        return in_array(strtolower($parts['host'] ?? ''), $hosts, true);
    }

    private function workspace(string $id, HiggsfieldMcp $mcp): array
    {
        $workspaces = collect($mcp->call('list_workspaces', [])['workspaces'] ?? []);
        $active = $workspaces->where('is_selected', true);
        if ($active->isEmpty()) $active = $workspaces->where('type', 'private')->where('user_role', 'owner');
        if (! Str::isUuid($id) || $active->count() !== 1 || ($active->first()['id'] ?? '') !== $id) {
            throw new RuntimeException('The connected Higgsfield workspace differs from the authorized workspace.');
        }
        return $active->first();
    }
}

