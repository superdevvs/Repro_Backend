<?php

namespace App\Http\Controllers\API;

use App\Exceptions\PublicApiException;
use App\Http\Controllers\Controller;
use App\Services\SocialStudio\SocialDesigns;
use App\Services\SocialStudio\SocialMedia;
use App\Services\SocialStudio\SocialPosts;
use App\Services\SocialStudio\SocialTemplateLikes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class SocialStudioController extends Controller
{
    public function __construct(
        private readonly SocialMedia $media,
        private readonly SocialDesigns $designs,
        private readonly SocialPosts $posts,
    ) {}

    private function result(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }

    /** The JSON editor needs exact text, including significant whitespace and empty strings. */
    private function payload(Request $request, array $rules): array
    {
        $raw = $request->getContent();
        if (! $request->isJson() || strlen($raw) > 1100000) {
            throw new PublicApiException('Send a JSON document up to 1 MB.', 'invalid_document');
        }
        $data = json_decode($raw, true, 64);
        if (! is_array($data)) {
            throw new PublicApiException('Invalid JSON document.', 'invalid_document');
        }

        return Validator::make($data, $rules)->validate();
    }

    private function page(Request $request): int
    {
        return (int) ($request->validate(['page' => 'sometimes|integer|min:1|max:10000'])['page'] ?? 1);
    }

    public function likes(Request $request, SocialTemplateLikes $likes): JsonResponse
    {
        return $this->result((object) $likes->counts($request->user()->id));
    }

    public function setLike(Request $request, SocialTemplateLikes $likes, string $templateId): JsonResponse
    {
        $input = $this->payload($request, ['liked' => 'required|boolean:strict']);

        return $this->result($likes->set($request->user()->id, $templateId, $input['liked']));
    }

    public function listings(Request $request): JsonResponse
    {
        $query = $request->validate(['q' => 'nullable|string|max:120']);

        return $this->result($this->media->listings($request->user(), $query['q'] ?? '', $this->page($request)));
    }

    public function listing(Request $request, string $id): JsonResponse
    {
        return $this->result($this->media->findListing($request->user(), $id));
    }

    public function asset(Request $request, string $id): BinaryFileResponse
    {
        return $this->media->download($request->user(), $id);
    }

    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate(['file' => 'required|file|max:153600']);

        return $this->result($this->media->upload($request->user(), $data['file']), 201);
    }

    public function designs(Request $request): JsonResponse
    {
        return $this->result($this->designs->recent($request->user(), $this->page($request)));
    }

    public function design(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['version' => 'sometimes|integer|min:1']);

        return $this->result($this->designs->get($request->user(), $id, $data['version'] ?? null));
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        $data = $this->payload($request, SocialDesigns::DESIGN_RULES + [
            'version' => $id ? 'required|integer|min:1' : 'prohibited']);

        return $this->result($this->designs->save($request->user(), $data, $id), $id ? 200 : 201);
    }

    public function channels(): JsonResponse
    {
        return $this->result($this->posts->channels());
    }

    public function posts(Request $request): JsonResponse
    {
        return $this->result($this->posts->list($request->user(), $this->page($request)));
    }

    public function details(Request $request, string $id): JsonResponse
    {
        return $this->result($this->posts->details($request->user(), $id));
    }

    public function approval(Request $request, string $key): JsonResponse
    {
        return $this->result($this->posts->approval($request->user(), $key));
    }

    public function schedule(Request $request): JsonResponse
    {
        $input = $this->payload($request, [
            'designId' => 'required|uuid', 'version' => 'required|integer|min:1', 'approved' => 'required|accepted',
            'rightsConfirmed' => 'required|accepted', 'scheduledAt' => 'required|string|date|max:40', 'timezone' => 'required|timezone',
            'destinations' => 'required|array|list|min:1|max:16',
            'destinations.*' => 'array:channel,mode,connectionId,caption,altText,assetIds,options',
            'destinations.*.channel' => ['required', 'distinct', Rule::in(array_keys(SocialPosts::CHANNELS))],
            'destinations.*.mode' => 'required|in:manual,direct', 'destinations.*.connectionId' => 'nullable|uuid',
            'destinations.*.caption' => 'nullable|string|max:10000', 'destinations.*.altText' => 'nullable|string|max:2000',
            'destinations.*.assetIds' => 'required|array|list|min:1|max:20', 'destinations.*.assetIds.*' => 'required|string|max:64',
            'destinations.*.options' => 'sometimes|array:title,boardId,subreddit,privacy,audience',
            'destinations.*.options.title' => 'sometimes|string|max:100',
            'destinations.*.options.boardId' => ['sometimes', 'string', 'regex:/^[0-9]{1,50}$/D'],
            'destinations.*.options.subreddit' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9_]{1,21}$/D'],
            'destinations.*.options.privacy' => 'sometimes|in:public,private,unlisted',
            'destinations.*.options.audience' => 'sometimes|in:kids,adults',
        ]);

        return $this->result($this->posts->schedule($request->user(), $input, (string) $request->header('Idempotency-Key')), 201);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->result($this->posts->resolve($request->user(), $id, false));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['completed' => 'required|accepted', 'receiptUrl' => 'nullable|string|url:https|max:2048']);

        return $this->result($this->posts->resolve($request->user(), $id, true, $data['receiptUrl'] ?? null));
    }

    public function automation(Request $request): JsonResponse
    {
        return $this->result($this->designs->automation($request->user()));
    }

    public function configure(Request $request): JsonResponse
    {
        $input = $this->payload($request, ['enabled' => 'required|boolean:strict', 'format' => 'required_if:enabled,true|in:image,carousel,story,reel',
            'timezone' => 'required_if:enabled,true|timezone', 'expiresAt' => 'required_if:enabled,true|nullable|date|string|max:40',
            'listingIds' => 'sometimes|array|list|max:30', 'listingIds.*' => 'string|max:64|distinct',
            'document' => 'required_if:enabled,true|array:eyebrow,caption',
            'document.eyebrow' => 'sometimes|string|max:130', 'document.caption' => 'sometimes|string|max:10000']);

        return $this->result($this->designs->configure($request->user(), $input));
    }
}
