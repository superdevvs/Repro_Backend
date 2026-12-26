<?php

namespace App\Http\Controllers\API;

use App\Exceptions\PublicApiException;
use App\Models\StudioVideoInterest as Interest;
use App\Models\User;
use App\Services\MarketingStudio\VideoInterestOffer;
use App\Services\StudioVideo\VideoGenerationAccess;
use App\Support\LockedWrite;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class StudioVideoInterestController
{
    public function show(Request $request): JsonResponse
    {
        return $this->result($this->status($this->account($request)));
    }

    public function store(Request $request, VideoInterestOffer $offer): JsonResponse
    {
        $user = $this->account($request);
        $input = Validator::make(['signup' => $request->post()], [
            'signup' => 'required|array:source,consent',
            'signup.source' => ['required', 'string', Rule::in(Interest::SOURCES)],
            'signup.consent' => 'required|boolean:strict|accepted',
        ])->validate()['signup'];
        $now = now('UTC');
        if ($now->gte(VideoGenerationAccess::OPENS_AT)) {
            $status = $this->status($user);
            if ($status['interested']) {
                return $this->result($status + ['created' => false]);
            }
            throw new PublicApiException('Video launch signups have closed.', 'video_interest_closed', 409);
        }

        $row = LockedWrite::run(fn () => Interest::firstOrCreate([
            'campaign' => Interest::CAMPAIGN, 'user_id' => $user->id,
        ], [
            'source' => $input['source'], 'email_fingerprint' => Interest::fingerprint($user), 'consented_at' => $now,
        ]), 'studio.video-interest.signup');
        if ($row->wasRecentlyCreated || $row->email_status === 'pending') {
            $offer->queue($row->id);
        }

        return $this->result($this->status($user) + ['created' => $row->wasRecentlyCreated], $row->wasRecentlyCreated ? 201 : 200);
    }

    public function insights(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => 'sometimes|integer|in:7,30,90'])['days'] ?? 30);
        $end = now('UTC');
        $rows = $this->records()->whereBetween('i.consented_at', [$end->copy()->subDays($days), $end])
            ->select('i.source', 'i.email_status', 'm.status')->selectRaw('count(*) as total')
            ->groupBy('i.source', 'i.email_status', 'm.status')->get();
        $bySource = array_fill_keys(Interest::SOURCES, 0);
        $byStatus = array_fill_keys(Interest::STATUSES, 0);
        foreach ($rows as $row) {
            $bySource[$row->source] += (int) $row->total;
            $byStatus[Interest::status($row->email_status, $row->status)] += (int) $row->total;
        }

        return $this->result(['days' => $days, 'total' => array_sum($bySource), 'bySource' => $bySource, 'byStatus' => $byStatus]);
    }

    private function records(): Builder
    {
        return DB::table('studio_video_interests as i')->leftJoin('messages as m', 'm.id', '=', 'i.message_id')
            ->where('i.campaign', Interest::CAMPAIGN);
    }

    private function status(User $user): array
    {
        $row = $this->records()->where('i.user_id', $user->id)->first(['i.email_status', 'm.status']);

        return $row ? ['interested' => true, 'emailStatus' => Interest::status($row->email_status, $row->status)]
            : ['interested' => false];
    }

    private function account(Request $request): User
    {
        // Older video tools also serve editors outside the Marketing Studio navigation.
        if ($request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id')) {
            throw new PublicApiException('Use your own account to request the offer.', 'account_ineligible', 403);
        }

        return $request->user();
    }

    private function result(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
