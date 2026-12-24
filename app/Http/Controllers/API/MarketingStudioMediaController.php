<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Shoot;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\Media\MediaStorage;
use App\Services\SocialStudio\SocialMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

final class MarketingStudioMediaController extends Controller
{
    public function __invoke(Request $request, SocialMedia $media, MediaStorage $storage): JsonResponse
    {
        $user = $request->user();
        $staff = MarketingStudioAccess::staff($user);
        $filters = $request->validate([
            'q' => 'nullable|string|max:120',
            'page' => 'sometimes|integer|min:1|max:10000',
            'sort' => 'sometimes|in:new,old,address',
            'month' => 'nullable|date_format:Y-m',
            'client' => $staff ? 'nullable|string|max:100' : 'prohibited',
            'photographer' => $staff ? 'nullable|string|max:100' : 'prohibited',
            'shoots' => 'sometimes|array|min:1|max:10',
            'shoots.*' => 'required|integer|min:1|distinct',
        ]);

        // Restored selections and searches must pass the same delivery, financial,
        // role, file visibility and release checks as Social Studio downloads.
        $query = $media->eligible($user);
        if ($staff) {
            $query->with(['client:id,name', 'photographer:id,name']);
            foreach (['client', 'photographer'] as $role) {
                if ($name = trim($filters[$role] ?? '')) {
                    $query->whereHas($role, fn ($person) => $person->where('name', 'like', '%'.$name.'%'));
                }
            }
        }
        if (isset($filters['shoots'])) {
            $query->whereKey($filters['shoots']);
        }
        if ($search = trim($filters['q'] ?? '')) {
            $query->where(function ($where) use ($search, $staff) {
                $pattern = '%'.$search.'%';
                $where->where('address', 'like', $pattern)->orWhere('city', 'like', $pattern)->orWhere('zip', 'like', $pattern);
                if ($staff) {
                    $where->orWhereHas('client', fn ($client) => $client->where('name', 'like', $pattern));
                }
                if (preg_match('/^#?([0-9]+)$/', $search, $matches)) {
                    $where->orWhere('id', $matches[1]);
                }
            });
        }
        if (isset($filters['month'])) {
            $start = Carbon::createFromFormat('!Y-m', $filters['month']);
            $query->whereRaw('coalesce(admin_verified_at, completed_at) >= ? and coalesce(admin_verified_at, completed_at) < ?', [$start, $start->copy()->addMonth()]);
        }
        $sort = $filters['sort'] ?? 'new';
        if ($sort === 'address') {
            $query->orderBy('address');
        } else {
            $query->orderByRaw('coalesce(admin_verified_at, completed_at) '.($sort === 'old' ? 'asc' : 'desc'));
        }
        $page = $query->orderByDesc('id')->simplePaginate(10, ['*'], 'page', (int) ($filters['page'] ?? 1));
        $listings = $page->getCollection()->map(function (Shoot $shoot) use ($user, $staff, $media, $storage) {
            $listing = $media->listing($user, $shoot);
            if (! $listing) {
                return null;
            }
            $files = $shoot->files->keyBy('id');
            $photos = [];
            foreach ($listing['assets'] as $asset) {
                $file = $files->get($asset['fileId']);
                if (! $file || ! str_starts_with($asset['mime'], 'image/') || $file->is_hidden || $file->isExtra()
                    || in_array(strtolower((string) $file->media_type), ['floorplan', 'iguide', 'reference', 'extra', 'additional'], true)) {
                    continue;
                }
                // Only small, existing renditions. Originals stay behind the checked asset endpoint.
                $photos[] = $asset + [
                    'thumbnail' => $storage->servingUrl($file->thumbnail_path),
                    'preview' => $storage->servingUrl($file->web_path),
                ];
            }
            if (! $photos) {
                return null;
            }
            $listing['assets'] = $photos;
            $listing['coverId'] = $photos[0]['id'];
            $listing['assetCount'] = count($photos);
            if ($staff) {
                $listing['client'] = $shoot->client?->name;
                $listing['photographer'] = $shoot->photographer?->name;
            }

            return $listing;
        })->filter()->values();

        return response()->json(['listings' => $listings, 'hasMore' => $page->hasMorePages()])
            ->header('Cache-Control', 'private, no-store');
    }
}
