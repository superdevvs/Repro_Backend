<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\MediaEnhancement;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Services\Shoots\MediaEnhancementAccess;
use App\Services\Shoots\MediaEnhancementRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MediaEnhancementController extends Controller
{
    public function __construct(private MediaEnhancementAccess $access, private MediaEnhancementRequests $requests) {}

    public function show(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->authorizeFile($request, $shoot, $file);
        $job = $request->has('job_id') ? $this->requestedJob($request, $file) : $this->requests->current($request->user(), $file);

        return $this->state($request, $file, $job);
    }

    public function store(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->authorizeFile($request, $shoot, $file);
        $job = $this->requests->start($request->user(), $file, $this->access->kind($file));

        return $this->state($request, $file, $job, 202);
    }

    public function apply(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->authorizeFile($request, $shoot, $file);
        $jobId = $request->validate(['job_id' => 'required|integer|min:1'])['job_id'];
        $job = $this->requests->apply($request->user(), $file, (int) $jobId);

        return $this->state($request, $file, $job, 202);
    }

    public function preview(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->authorizeFile($request, $shoot, $file);
        $job = $this->requestedJob($request, $file);
        abort_unless(in_array($job->status, ['ready', 'applying', 'applied'], true), 404);

        return $this->asset($job, $job->preview_path);
    }

    public function download(Request $request, Shoot $shoot, ShootFile $file)
    {
        $this->authorizeFile($request, $shoot, $file);
        $job = $this->requestedJob($request, $file);
        abort_unless($job->status === 'applied' && $job->destination === 'private', 404);

        return $this->asset($job, $job->final_path, pathinfo($file->filename, PATHINFO_FILENAME).'-enhanced');
    }

    private function authorizeFile(Request $request, Shoot $shoot, ShootFile $file): void
    {
        abort_unless((int) $file->shoot_id === (int) $shoot->id, 404);
        abort_unless($this->access->canUse($request->user(), $shoot, $file), 403);
        $file->setRelation('shoot', $shoot);
    }

    private function requestedJob(Request $request, ShootFile $file): MediaEnhancement
    {
        $id = $request->validate(['job_id' => 'required|integer|min:1'])['job_id'];
        $job = $this->requests->jobs($request->user(), $file)->findOrFail($id);
        abort_if($job->source_version !== $file->content_version && $request->user()->role === 'client', 409, 'This file has changed.');

        return $job;
    }

    private function asset(MediaEnhancement $job, ?string $path, ?string $download = null)
    {
        $disk = Storage::disk('media_enhancements');
        abort_unless($path && $disk->exists($path), 404);
        $video = $job->kind === 'video';
        $name = $download ? $download.($video ? '.mp4' : '.jpg') : null;
        return $disk->response($path, $name, ['Content-Type' => $video ? 'video/mp4' : 'image/jpeg',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], $download ? 'attachment' : 'inline');
    }

    private function state(Request $request, ShootFile $file, ?MediaEnhancement $job, int $status = 200)
    {
        return response()->json(['data' => $this->requests->state($request->user(), $file, $job)], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
