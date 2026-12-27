<?php

namespace App\Http\Controllers\API;

use App\Exceptions\PublicApiException;
use App\Http\Controllers\Controller;
use App\Services\MarketingStudio\StudioInsights;
use App\Services\MarketingStudio\StudioProjects;
use App\Services\SocialStudio\SocialMedia;
use App\Services\StudioVideo\ContinuousReel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class MarketingStudioController extends Controller
{
    private const FORMAT = 'string|in:reel,presentation,book,print,social';

    // Keep public brand websites and ordinary copy. Block transient source URLs and credentials.
    private const PRIVATE_MEDIA = '~(?:\b(?:javascript|blob|file):|\bdata:[^\s"\']*,|[?&](?:x-amz-signature|x-goog-signature|signature|access_token|sig|token)=|\bBearer\s+[a-z0-9_.-]{12,}|"(?:access_token|refresh_token|authorization|api_key)"\s*:)~i';

    private const REVIEW = [
        'project_id' => 'required|uuid',
        'version' => 'required|integer|min:0|max:2147483646',
        'edit_ids' => 'present|array|list|max:100',
        'edit_ids.*' => 'required|uuid|distinct:ignore_case',
    ];

    public function __construct(private readonly StudioProjects $projects) {}

    public function listingForPhoto(Request $request, SocialMedia $media, string $listingShootId, string $listingFileId): JsonResponse
    {
        $user = $request->user();
        $selected = $media->eligible($user)->findOrFail($listingShootId);
        $listing = $media->listing($user, $selected);
        abort_unless($listing && collect($listing['assets'])->contains(fn ($asset) => (string) $asset['fileId'] === $listingFileId
            && str_starts_with($asset['mime'], 'image/')), 404);

        return $this->result(['id' => $listing['id']]);
    }

    private function result(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    /** Preserve empty text layers, significant whitespace, and the difference between {} and []. */
    private function payload(Request $request, array $rules, int $maxBytes = 32768): array
    {
        $raw = $request->getContent();
        if (! $request->isJson() || strlen($raw) > $maxBytes || ! is_object($body = json_decode($raw, false, 64))) {
            throw new PublicApiException('Check the document size and format.', 'invalid_document');
        }
        $data = Validator::make(json_decode($raw, true, 64), $rules)->validate();
        $data['version'] = (int) ($data['version'] ?? 0);
        if (isset($data['document'])) {
            $document = json_encode($body->document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (! is_object($body->document) || strlen($document) > 2097152 || preg_match(self::PRIVATE_MEDIA, $document)) {
                throw new PublicApiException('Keep designs under 2 MB and save media separately.', 'invalid_document');
            }
            $data['document'] = $document;
        }

        return $data;
    }

    public function plan(Request $request): JsonResponse
    {
        $data = $this->payload($request, [
            'project_id' => 'required|uuid',
            'request_id' => 'sometimes|uuid',
            'version' => 'sometimes|integer|min:0|max:2147483646',
            'format' => 'required|'.self::FORMAT,
            'brief' => 'required|string|max:2000',
            'context' => 'sometimes|array:assets,format,address,details,price,title,description,ink,copy,edition,singlePage,pageCount,outline,direction,listing,current,hook,closing,score,seconds,continuousReel,loopTemplateId',
        ]);
        $data['request_id'] ??= (string) Str::uuid();
        $data['context'] ??= [];
        // Validate known controls separately. The complete context also carries format-specific
        // editorial direction, approved facts and selected text, never model or billing options.
        $textKeys = ['format', 'address', 'details', 'price', 'title', 'description', 'ink', 'direction', 'listing', 'hook', 'closing', 'score'];
        Validator::make($data['context'], array_fill_keys($textKeys, 'sometimes|nullable|string|max:4000') + [
            'assets' => 'sometimes|array|list|max:100',
            'assets.*' => 'string|max:160',
            'copy' => 'sometimes|array|list|max:100', 'copy.*' => 'string|max:200',
            'outline' => 'sometimes|array|list|max:40', 'outline.*' => 'string|max:4000',
            'current' => 'sometimes|array|list|max:12', 'current.*' => 'string|max:200',
            'seconds' => 'sometimes|integer|min:5|max:60',
            'edition' => 'sometimes|in:presentation,book',
            'singlePage' => 'sometimes|boolean',
            'pageCount' => 'sometimes|integer|min:1|max:20',
            'continuousReel' => 'sometimes|boolean',
            'loopTemplateId' => [
                'sometimes', 'integer', Rule::in(ContinuousReel::LOOP_TEMPLATES),
                Rule::prohibitedIf($data['format'] !== 'reel' || ($data['context']['continuousReel'] ?? false) !== true
                    || ($data['context']['seconds'] ?? null) !== 30 || empty($data['context']['assets'])),
            ],
        ])->validate();
        $context = json_encode($data['context'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $input = $context.' '.$data['brief'];
        if (strlen($context) > 16384 || preg_match('~https?://~i', $input) || preg_match(self::PRIVATE_MEDIA, $input)) {
            throw new PublicApiException('Use short descriptions and asset names without media links.', 'invalid_context');
        }

        return $this->result($this->projects->plan($request->user(), $data));
    }

    public function quote(Request $request): JsonResponse
    {
        return $this->result($this->projects->quote($request->user(), $this->payload($request, self::REVIEW)));
    }

    public function save(Request $request): JsonResponse
    {
        $data = $this->payload($request, self::REVIEW + [
            'quote_id' => 'required|uuid',
            'idempotency_key' => 'required|uuid',
            'mode' => 'required|in:save,draft',
            'format' => 'required|'.self::FORMAT,
            'title' => 'required|string|max:180',
            'document' => 'required|array',
        ], 2129920);

        return $this->result($this->projects->save($request->user(), $data));
    }

    public function insights(Request $request, StudioInsights $insights): JsonResponse
    {
        $data = $request->validate(['days' => 'sometimes|integer|in:7,30,90']);

        return $this->result($insights->summary((int) ($data['days'] ?? 30)));
    }

    public function projects(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => 'sometimes|integer|min:1|max:10000', 'format' => 'sometimes|'.self::FORMAT]);

        return $this->result($this->projects->recent($request->user(), $data['format'] ?? null, (int) ($data['page'] ?? 1)));
    }

    public function show(Request $request, string $project): JsonResponse
    {
        $version = $request->validate(['version' => 'sometimes|integer|min:1|max:2147483647'])['version'] ?? null;

        return $this->result($this->projects->show($request->user(), $project, $version));
    }
}
