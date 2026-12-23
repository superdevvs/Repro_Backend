<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\LightboxAi\EditTools;
use App\Services\ListingStudio\ListingStudioCatalogService;
use App\Services\Studio\HolidayWeather;
use App\Services\Studio\StudioProviderSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MarketingSeasonController extends Controller
{
    public function show(ListingStudioCatalogService $catalog, EditTools $tools, StudioProviderSettings $providers): JsonResponse
    {
        $window = HolidayWeather::windowEndsAt();
        $enabled = $window && ! HolidayWeather::paused();

        return response()->json([
            'startsOn' => config('listing-studio.holiday.starts_on'),
            'endsOn' => config('listing-studio.holiday.ends_on'),
            'inSeason' => (bool) $window,
            'paused' => HolidayWeather::paused(),
            'ordersEnabled' => $enabled && $catalog->available('ai_edit', 'holiday'),
            'previewsEnabled' => $enabled && config('lightbox-ai.enabled') && $tools->available('holiday', config('lightbox-ai.tools.holiday'), $providers->stored(), 'exterior'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate(['paused' => 'required|boolean']);
        abort_unless(HolidayWeather::windowEndsAt(), 409, 'The seasonal editing window is closed.');
        HolidayWeather::setPaused($request->boolean('paused'), (int) $request->user()->id);

        return response()->json(['paused' => HolidayWeather::paused()])->header('Cache-Control', 'private, no-store');
    }
}
