<?php

namespace App\Services\SocialStudio;

use App\Exceptions\PublicApiException;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;

final class SocialTemplateLikes
{
    /** Only public catalog keys, never a client's own design ID or an order alias. */
    private function known(string $id): bool
    {
        if ($id === 'private-tour' || $id === 'c81') {
            return true;
        }

        if (preg_match('/^([pcs])([0-9]{2})$/D', $id, $parts)) {
            $number = (int) $parts[2];

            return $number >= 1 && $number <= ($parts[1] === 'c' ? 72 : 80);
        }

        if (! preg_match('/^reel-([1-9][0-9]{0,3})$/D', $id, $parts)) {
            return false;
        }

        // Classic Reel 0 is private-tour. Classic orders use separate IDs in the worker.
        $number = (int) $parts[1];

        return $number <= 11 || ($number >= 1001 && $number <= 1088) || ($number >= 1099 && $number <= 1198);
    }

    /** @return array<string, array{count: int, liked: bool}> */
    public function counts(int $userId, ?string $templateId = null): array
    {
        $query = DB::table('social_template_likes')->select('template_id')
            ->selectRaw('COUNT(*) AS total, MAX(CASE WHEN user_id = ? THEN 1 ELSE 0 END) AS mine', [$userId])
            ->groupBy('template_id');
        if ($templateId !== null) {
            $query->where('template_id', $templateId);
        }

        $results = [];
        foreach ($query->get() as $row) {
            $results[$row->template_id] = ['count' => (int) $row->total, 'liked' => (bool) $row->mine];
        }

        return $results;
    }

    public function set(int $userId, string $templateId, bool $liked): array
    {
        if (! $this->known($templateId)) {
            throw new PublicApiException('Unknown Social Studio template.', 'unknown_template', 404);
        }

        $key = ['template_id' => $templateId, 'user_id' => $userId];
        LockedWrite::run(function () use ($key, $liked) {
            $table = DB::table('social_template_likes');
            if ($liked) {
                $table->insertOrIgnore($key);
            } else {
                $table->where($key)->delete();
            }
        }, 'social-template-like');

        return $this->counts($userId, $templateId)[$templateId] ?? ['count' => 0, 'liked' => false];
    }
}
