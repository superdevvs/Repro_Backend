<?php

namespace App\Services\MarketingStudio;

use App\Exceptions\PublicApiException;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\SocialStudio\SocialMedia;
use App\Services\Studio\WorkspaceReadAccess;
use App\Services\StudioVideo\ClipPlanner;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Recheck ownership before a paid save. The editor resolves the private IDs again at playback. */
final class ProjectMedia
{
    public function __construct(private readonly SocialMedia $media) {}

    /** Return a preview ID only from the validated, private sources in the actual design. */
    public function authorize(User $client, string $format, string $document): ?string
    {
        if ($format === 'social') {
            return null;
        }
        $data = json_decode($document, true, 64, JSON_THROW_ON_ERROR);
        if ($format === 'print') {
            $ids = [];
            foreach (['hero', 'second', 'logo'] as $slot) {
                $source = $data['art'][$slot] ?? '';
                if (! is_string($source)) {
                    throw new PublicApiException('Use an uploaded photo or a Studio sample.', 'invalid_document');
                }
                if (str_starts_with($source, 'asset:')) {
                    $ids[] = substr($source, 6);
                } elseif (preg_match('~^\s*(?:[a-z][a-z0-9+.-]*:|//)~i', $source)) {
                    throw new PublicApiException('Use an uploaded photo or a Studio sample.', 'invalid_document');
                }
            }
            $this->media->designSources($client, $ids);

            return $ids[0] ?? null;
        }
        if ($format === 'reel') {
            return $this->reel($client, $data);
        }

        Validator::make($data, [
            'edition' => 'sometimes|in:book,presentation', 'listing.id' => 'sometimes|string|max:64',
            'assets' => 'sometimes|array|list|max:2000', 'assets.*.id' => 'required|string|max:64',
            'sections' => 'sometimes|array|list|max:40', 'sections.*.photos' => 'sometimes|array|list|max:3',
            'sections.*.clipId' => 'sometimes|nullable|string|max:64',
            'sections.*.photos.*.assetId' => 'required|string|max:64',
        ])->validate();
        $ids = array_unique(array_column($data['assets'] ?? [], 'id'));
        foreach ($data['sections'] ?? [] as $page) {
            abort_if(array_diff(array_column($page['photos'] ?? [], 'assetId'), $ids), 404);
            abort_if(! empty($page['clipId']) && ! in_array($page['clipId'], $ids, true), 404);
        }
        $uploads = array_filter($ids, fn ($id) => Str::isUuid($id));
        foreach (array_chunk($uploads, 100) as $chunk) {
            $this->media->sources($client, null, $chunk);
        }
        $this->media->sources($client, $data['listing']['id'] ?? null, array_diff($ids, $uploads));

        return $data['sections'][0]['photos'][0]['assetId'] ?? null;
    }

    public function previewTypes(User $client, array $ids): array
    {
        return $this->media->previewTypes($client, $ids);
    }

    private function reel(User $client, array $data): ?string
    {
        Validator::make($data, [
            'listing' => 'sometimes|nullable|string|max:64',
            'recipe.shots' => 'sometimes|array|list|max:'.(data_get($data, 'recipe.id') === 9001 ? 19 : 12),
            'recipe.floorplan' => 'sometimes|nullable|array:shootId,fileId,reviewed,points',
            'recipe.floorplan.shootId' => 'required_with:recipe.floorplan|integer|min:1',
            'recipe.floorplan.fileId' => 'required_with:recipe.floorplan|integer|min:1',
            'recipe.floorplan.reviewed' => 'required_with:recipe.floorplan|boolean',
            'recipe.floorplan.points' => 'required_with:recipe.floorplan|array|list|min:1|max:12',
            'recipe.floorplan.points.*' => 'array:x,y',
            'recipe.floorplan.points.*.x' => 'required|numeric|between:0,1',
            'recipe.floorplan.points.*.y' => 'required|numeric|between:0,1',
            'recipe.shots.*.source' => 'sometimes|array:id,kind,workspace,name,duration',
            'recipe.shots.*.source.kind' => 'required_with:recipe.shots.*.source|in:social,generated',
            'recipe.shots.*.source.id' => 'required_with:recipe.shots.*.source|string|max:128',
            'recipe.shots.*.source.workspace' => 'required_if:recipe.shots.*.source.kind,generated|uuid',
        ])->validate();
        $shots = $data['recipe']['shots'] ?? [];
        $sources = collect(array_column($shots, 'source'));
        $map = $data['recipe']['floorplan'] ?? null;
        if ($map !== null && (($map['reviewed'] ?? null) !== true || count($map['points'] ?? []) !== count($shots)
            || $sources->count() !== count($shots) || $sources->where('kind', 'generated')->count() !== count($shots)
            || $sources->pluck('workspace')->unique()->count() !== 1 || $sources->pluck('id')->unique()->count() !== 1)) {
            throw new PublicApiException('Review the floorplan and mark one point per scene of the same Reel.', 'invalid_document');
        }
        if (! empty($data['listing'])) {
            $this->media->findListing($client, $data['listing']);
        }
        $this->media->designSources($client, $sources->where('kind', 'social')->pluck('id')->all());
        foreach ($sources->where('kind', 'generated')->groupBy('workspace') as $workspace => $clips) {
            $record = StudioWorkspace::whereNull('listing_studio_trial_id')->whereNull('listing_studio_order_item_id')
                ->where('created_by', $client->id)->where('team_id', $client->team_id ?? $client->metadata['team_id'] ?? $client->id)
                ->where('preset_id', 'video-editor')->where('status', 'completed')->findOrFail($workspace);
            app(WorkspaceReadAccess::class)->authorize($record, $client);
            if ($map !== null) {
                $timeline = $record->config['timeline'];
                $story = $timeline['continuousReel'] ?? [];
                $first = collect($record->media)->firstWhere('id', $timeline['variants'][0]['clips'][0]['mediaId']);
                if (! in_array($story['templateId'] ?? null, [1111, 1114], true)
                    || ($story['floorplanMediaId'] ?? null) !== 'file:'.$map['fileId']
                    || ($first['shootId'] ?? null) !== $map['shootId']) {
                    throw new PublicApiException('This diagram does not match the approved tour.', 'invalid_document');
                }
            }
            $keys = array_keys(app(ClipPlanner::class)->clipFingerprints($record));
            abort_if(array_diff($clips->pluck('id')->all(), $keys), 404);
        }

        return $sources->firstWhere('kind', 'social')['id'] ?? null;
    }
}
