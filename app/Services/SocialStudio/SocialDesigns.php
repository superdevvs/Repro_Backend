<?php

namespace App\Services\SocialStudio;

use App\Exceptions\PublicApiException;
use App\Models\User;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Support\LockedWrite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SocialDesigns
{
    public const DESIGN_RULES = [
        'title' => 'required|string|max:160', 'format' => 'required|in:image,carousel,story,reel,custom',
        'listingId' => 'nullable|string|max:64', 'assetIds' => 'sometimes|array|list|max:100',
        'assetIds.*' => 'required|string|max:64', 'document' => 'present|array',
    ];

    public function __construct(private readonly SocialMedia $media) {}

    public static function iso(mixed $date): ?string
    {
        return $date ? CarbonImmutable::parse($date, 'UTC')->utc()->toIso8601String() : null;
    }

    public static function instant(string $value): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d{1,6})?)?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
            throw new PublicApiException('Include a timezone offset or UTC in the scheduled time.', 'invalid_time');
        }

        return CarbonImmutable::parse($value)->utc();
    }

    public static function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > 1048576 || preg_match('~"(?:data:|blob:|javascript:|file:)~i', $json)) {
            throw new PublicApiException('Keep design data under 1 MB and use private media references instead of embedded or external files.', 'invalid_document');
        }

        return $json;
    }

    public function get(User $user, string $id, ?int $version = null): array
    {
        $row = $this->query($user, $version)->where('d.id', $id)->first();
        abort_unless($row, 404);

        $design = $this->present($row);
        if (MarketingStudioAccess::rep($user)) {
            $this->media->sources($user, $design['listingId'], $design['assetIds']);
        }

        return $design;
    }

    private function query(User $user, ?int $version = null)
    {
        return DB::table('social_designs as d')->where('d.client_id', $user->id)
            ->join('social_design_versions as v', 'v.design_id', '=', 'd.id')
            ->when($version, fn ($q) => $q->where('v.version', $version), fn ($q) => $q->whereColumn('d.version', 'v.version'))
            ->select(['d.id', 'v.version', 'v.payload', 'v.created_at']);
    }

    private function present(object $row): array
    {
        return ['id' => $row->id, 'version' => (int) $row->version, 'updatedAt' => self::iso($row->created_at)]
            + json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
    }

    public function recent(User $user, int $page): array
    {
        // A revision needs its own approval. Multiple destinations must still yield one design.
        $post = DB::table('social_posts as p')->select('p.id')
            ->whereColumn('p.client_id', 'd.client_id')->whereColumn('p.design_id', 'd.id')
            ->whereColumn('p.version', 'v.version')->limit(1);

        $designs = $this->query($user)->selectSub($post, 'post_id')
            ->orderByDesc('d.updated_at')->orderByDesc('d.id')->forPage($page, 30)
            ->get()->map(function ($row) {
                $design = $this->present($row);
                $design['isDraft'] = $row->post_id === null && empty($design['document']['automated']);

                return $design;
            })->all();

        return MarketingStudioAccess::rep($user) ? $this->media->availableDesigns($user, $designs) : $designs;
    }

    public function save(User $user, array $data, ?string $id = null, ?object $rule = null): ?array
    {
        $version = $id ? (int) $data['version'] + 1 : 1;
        $id ??= (string) Str::uuid();
        $data = array_intersect_key($data, array_flip(['title', 'format', 'document', 'listingId', 'assetIds']));
        $data += ['listingId' => null, 'assetIds' => []];
        // Scene media must use a private source ID that can be checked again at dispatch.
        $document = $data['document'];
        if (isset($document['format']) && $document['format'] !== $data['format']) {
            throw new PublicApiException('Match the design format to its document.', 'invalid_document');
        }
        $scenes = $document['scenes'] ?? [];
        if (! is_array($scenes) || ! array_is_list($scenes) || count($scenes) > 100) {
            throw new PublicApiException('Use up to 100 scenes in a design.', 'invalid_document');
        }
        foreach ($scenes as $scene) {
            $media = $scene['media'] ?? null;
            if (! is_array($scene) || ($media !== null && (! is_array($media) || ! empty($media['url']) || ! empty($media['poster'])
                || ! in_array($media['id'] ?? null, $data['assetIds'], true)))) {
                throw new PublicApiException('Include every scene’s original media in the design.', 'invalid_document');
            }
        }
        $payload = self::encode($data);
        $this->media->sources($user, $data['listingId'], $data['assetIds']);
        $saved = LockedWrite::run(fn () => DB::transaction(function () use ($id, $user, $version, $payload, $data, $rule) {
            $stamp = now('UTC');
            if ($version === 1) {
                $automationKey = null;
                if ($rule) {
                    $automationKey = hash('sha256', $user->id.'|'.$data['listingId']);
                    if (! DB::table('social_draft_rules')->where(['client_id' => $user->id, 'enabled' => true,
                        'starts_at' => $rule->starts_at, 'settings' => $rule->settings])->where('expires_at', '>', $stamp)->exists()
                        || DB::table('social_designs')->where('automation_key', $automationKey)->exists()) {
                        return false;
                    }
                }
                DB::table('social_designs')->insert(['id' => $id, 'client_id' => $user->id, 'version' => 1,
                    'created_at' => $stamp, 'updated_at' => $stamp, 'automation_key' => $automationKey]);
            } else {
                $owned = DB::table('social_designs')->where(['id' => $id, 'client_id' => $user->id]);
                abort_unless((clone $owned)->exists(), 404);
                if (! $owned->where('version', $version - 1)->update(['version' => $version, 'updated_at' => $stamp])) {
                    throw new PublicApiException('Another tab saved a newer version. Reload the design before saving.', 'stale_design', 409);
                }
            }
            DB::table('social_design_versions')->insert(['design_id' => $id, 'version' => $version, 'payload' => $payload, 'created_at' => $stamp]);

            return true;
        }), 'social.save');

        return $saved ? $this->get($user, $id, $version) : null;
    }

    public function automation(User $user): array
    {
        $rule = DB::table('social_draft_rules')->where('client_id', $user->id)->first();
        if (! $rule) {
            return ['enabled' => false, 'format' => 'image', 'document' => ['eyebrow' => '', 'caption' => ''],
                'timezone' => 'America/New_York', 'listingIds' => [], 'expiresAt' => null, 'lastCheckedAt' => null];
        }

        return ['enabled' => (bool) $rule->enabled && CarbonImmutable::parse($rule->expires_at, 'UTC')->isFuture(),
            'lastCheckedAt' => self::iso($rule->last_checked_at), 'expiresAt' => self::iso($rule->expires_at)]
            + json_decode($rule->settings, true, 512, JSON_THROW_ON_ERROR);
    }

    public function configure(User $user, array $data): array
    {
        if (! $data['enabled']) {
            LockedWrite::run(fn () => DB::table('social_draft_rules')->where('client_id', $user->id)->update(['enabled' => false]), 'social.pause');

            return $this->automation($user);
        }
        $expires = self::instant($data['expiresAt']);
        if (! $expires->isFuture() || $expires->gt(now()->addDays(365))) {
            throw new PublicApiException('Choose an expiry within the next 365 days.', 'invalid_expiry');
        }
        $data += ['listingIds' => []];
        foreach ($data['listingIds'] as $listing) {
            $this->media->sources($user, $listing, []);
        }
        $settings = self::encode(array_intersect_key($data, array_flip(['format', 'timezone', 'document', 'listingIds'])));
        LockedWrite::run(fn () => DB::table('social_draft_rules')->upsert([['client_id' => $user->id, 'enabled' => true,
            'settings' => $settings, 'starts_at' => now('UTC'), 'expires_at' => $expires, 'last_checked_at' => null]], ['client_id']), 'social.rule');

        return $this->automation($user);
    }

    /** A verified delivery can suggest an editable draft. It is never permission to publish. */
    public function generate(object $rule): void
    {
        $user = User::find($rule->client_id);
        if (! MarketingStudioAccess::eligible($user)) {
            LockedWrite::run(fn () => DB::table('social_draft_rules')->where('client_id', $rule->client_id)->update(['enabled' => false]), 'social.disable');

            return;
        }
        $settings = json_decode($rule->settings, true, 512, JSON_THROW_ON_ERROR);
        $stamp = now('UTC');
        $after = max($rule->starts_at, $stamp->copy()->subDay()->toDateTimeString());
        $deliveries = $this->media->eligible($user)->whereRaw('coalesce(admin_verified_at,completed_at) >= ?', [$after])
            ->whereRaw('coalesce(admin_verified_at,completed_at) <= ?', [$stamp])->latest('admin_verified_at')->limit(30)->get();
        foreach ($deliveries as $shoot) {
            $listing = $this->media->listing($user, $shoot);
            if (! $listing || ($settings['listingIds'] && ! in_array($listing['id'], $settings['listingIds'], true))) {
                continue;
            }
            if (DB::table('social_designs')->where('automation_key', hash('sha256', $user->id.'|'.$listing['id']))->exists()) {
                continue;
            }
            $ids = array_column(array_filter($listing['assets'], fn ($asset) => str_starts_with($asset['mime'], 'image/')), 'id');
            if (! $ids || ! trim($listing['address'])) {
                continue;
            }
            $values = ['{address}' => $listing['address'], '{city}' => $listing['city']];
            $document = ['automated' => true, 'headline' => $listing['address'],
                'subtitle' => implode(', ', array_filter([$listing['city'], $listing['state']])),
                'eyebrow' => strtr((string) ($settings['document']['eyebrow'] ?? ''), $values),
                'caption' => strtr((string) ($settings['document']['caption'] ?? ''), $values)];
            $this->save($user, ['title' => Str::limit($listing['address'], 160, ''), 'listingId' => $listing['id'],
                'format' => $settings['format'], 'document' => $document, 'assetIds' => array_slice($ids, 0,
                    in_array($settings['format'], ['image', 'story'], true) ? 1 : 5)], rule: $rule);
        }
        LockedWrite::run(fn () => DB::table('social_draft_rules')->where('client_id', $rule->client_id)
            ->where('starts_at', $rule->starts_at)->update(['last_checked_at' => $stamp]), 'social.tick');
    }
}
