<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\ServiceSqftRange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ServiceController extends Controller
{
    public function store(Request $request)
    {
        $targetService = new Service($request->only(['name', 'category_id']));
        $requiresPhotographer = ! $targetService->isDigitalEnhancement() && $request->boolean('photographer_required');
        $minDuration = $requiresPhotographer ? (int) config('availability.min_shoot_duration_minutes', 5) : 0;
        $maxDuration = (int) config('availability.max_shoot_duration_minutes', 300);
        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'pricing_type' => 'nullable|in:fixed,variable',
            'allow_multiple' => 'nullable|boolean',
            'delivery_time' => 'required|integer|min:1',
            'shoot_duration_minutes' => "sometimes|integer|min:{$minDuration}|max:{$maxDuration}",
            'category_id' => 'required|exists:categories,id',
            'icon' => 'nullable|string',
            'photographer_required' => 'nullable|boolean',
            'financial_only' => 'sometimes|boolean',
            'photographer_pay' => 'nullable|numeric|min:0',
            'photographer_pay_type' => 'nullable|in:fixed,percent',
            'photographer_pay_percent' => 'nullable|numeric|min:0|max:100',
            'exclude_from_sales_commission' => 'nullable|boolean',
            'photo_count' => 'nullable|integer|min:0',
            'quantity' => 'nullable|integer|min:0',
            'sqft_ranges' => 'nullable|array',
            'sqft_ranges.*.sqft_from' => 'required_with:sqft_ranges|integer|min:0',
            'sqft_ranges.*.sqft_to' => 'required_with:sqft_ranges|integer|min:0',
            'sqft_ranges.*.duration' => "nullable|integer|min:{$minDuration}|max:{$maxDuration}",
            'sqft_ranges.*.price' => 'required_with:sqft_ranges|numeric|min:0',
            'sqft_ranges.*.photographer_pay' => 'nullable|numeric|min:0',
            'sqft_ranges.*.photographer_pay_type' => 'nullable|in:fixed,percent',
            'sqft_ranges.*.photographer_pay_percent' => 'nullable|numeric|min:0|max:100',
            'sqft_ranges.*.photo_count' => 'nullable|integer|min:0',
        ];

        if ($this->serviceGroupsFeatureAvailable()) {
            $rules['service_group_ids'] = 'nullable|array';
            $rules['service_group_ids.*'] = 'integer|exists:service_groups,id';
        }

        $validated = array_merge($request->validate($rules + \App\Support\ServiceInclusions::rules()), $this->areaPricing($request));
        if (array_key_exists('included_components', $validated)) {
            $validated['included_components'] = \App\Support\ServiceInclusions::normalize($validated['included_components']);
        }
        $validated['shoot_duration_minutes'] = $requiresPhotographer
            ? ($validated['shoot_duration_minutes'] ?? (int) config('availability.default_shoot_duration_minutes', 60))
            : 0;

        // Ensure category_id is not null
        if (empty($validated['category_id'])) {
            return response()->json([
                'message' => 'Category is required.',
                'errors' => ['category_id' => ['Please select a category.']]
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Extract sqft_ranges before creating service
            $sqftRanges = $validated['sqft_ranges'] ?? [];
            $serviceGroupIds = collect($validated['service_group_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            unset($validated['sqft_ranges']);
            unset($validated['service_group_ids']);

            $service = Service::create($validated);
            if ($this->serviceGroupsFeatureAvailable()) {
                $service->serviceGroups()->sync($serviceGroupIds);
            }

            // Create sqft ranges if provided
            if (!empty($sqftRanges)) {
                foreach ($sqftRanges as $range) {
                    $service->sqftRanges()->create($range);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Service created successfully.',
                'service' => $this->loadServiceRelations($service)
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to create service.',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e)
            ], 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $relations = ['category', 'sqftRanges'];
            if ($this->serviceGroupsFeatureAvailable()) {
                $relations[] = 'serviceGroups';
            }

            $services = Service::query()->bookable()
                ->with($relations)
                ->visibleToClient($this->resolveVisibleClient($request))
                ->orderBy('category_id')
                ->orderBy('name')
                ->get();
        } catch (\Throwable $exception) {
            \App\Services\ApiErrorResponder::log($exception, 'warning');

            $services = Service::query()->bookable()
                ->with(['category', 'sqftRanges'])
                ->visibleToClient($this->resolveVisibleClient($request))
                ->orderBy('category_id')
                ->orderBy('name')
                ->get();
        }

        return response()->json([
            'success' => true,
            'data' => $services,
        ]);
    }

    public function update(Request $request, $id)
    {
        $service = Service::find($id);

        if (!$service) {
            return response()->json([
                'success' => false,
                'message' => 'Service not found'
            ], 404);
        }

        $targetService = clone $service;
        $targetService->fill($request->only(['name', 'category_id']));
        $requiresPhotographer = ! $targetService->isDigitalEnhancement() && ($request->has('photographer_required')
            ? $request->boolean('photographer_required')
            : $service->requiresPhotographer());
        $minDuration = $requiresPhotographer ? (int) config('availability.min_shoot_duration_minutes', 5) : 0;
        $maxDuration = (int) config('availability.max_shoot_duration_minutes', 300);
        $rules = [
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'price' => 'sometimes|numeric',
            'pricing_type' => 'nullable|in:fixed,variable',
            'allow_multiple' => 'nullable|boolean',
            'delivery_time' => 'sometimes|integer',
            'shoot_duration_minutes' => "sometimes|integer|min:{$minDuration}|max:{$maxDuration}",
            'category_id' => 'sometimes|exists:categories,id',
            'icon' => 'nullable|string',
            'photographer_required' => 'nullable|boolean',
            'financial_only' => 'sometimes|boolean',
            'photographer_pay' => 'nullable|numeric|min:0',
            'photographer_pay_type' => 'nullable|in:fixed,percent',
            'photographer_pay_percent' => 'nullable|numeric|min:0|max:100',
            'exclude_from_sales_commission' => 'nullable|boolean',
            'photo_count' => 'nullable|integer|min:0',
            'quantity' => 'nullable|integer|min:0',
            'sqft_ranges' => 'nullable|array',
            'sqft_ranges.*.id' => 'nullable|integer',
            'sqft_ranges.*.sqft_from' => 'required_with:sqft_ranges|integer|min:0',
            'sqft_ranges.*.sqft_to' => 'required_with:sqft_ranges|integer|min:0',
            'sqft_ranges.*.duration' => "nullable|integer|min:{$minDuration}|max:{$maxDuration}",
            'sqft_ranges.*.price' => 'required_with:sqft_ranges|numeric|min:0',
            'sqft_ranges.*.photographer_pay' => 'nullable|numeric|min:0',
            'sqft_ranges.*.photographer_pay_type' => 'nullable|in:fixed,percent',
            'sqft_ranges.*.photographer_pay_percent' => 'nullable|numeric|min:0|max:100',
            'sqft_ranges.*.photo_count' => 'nullable|integer|min:0',
        ];

        if ($this->serviceGroupsFeatureAvailable()) {
            $rules['service_group_ids'] = 'nullable|array';
            $rules['service_group_ids.*'] = 'integer|exists:service_groups,id';
        }

        $validated = array_merge($request->validate($rules + \App\Support\ServiceInclusions::rules()), $this->areaPricing($request, $service));
        if (array_key_exists('included_components', $validated)) {
            $validated['included_components'] = \App\Support\ServiceInclusions::normalize($validated['included_components']);
        }

        if (! $requiresPhotographer && (array_key_exists('shoot_duration_minutes', $validated) || array_key_exists('photographer_required', $validated))) {
            $validated['shoot_duration_minutes'] = 0;
        } elseif ($requiresPhotographer && array_key_exists('photographer_required', $validated)
            && ! array_key_exists('shoot_duration_minutes', $validated) && ! $service->requiresPhotographer()) {
            $validated['shoot_duration_minutes'] = (int) config('availability.default_shoot_duration_minutes', 60);
        }

        DB::beginTransaction();
        try {
            // Extract sqft_ranges before updating service
            $sqftRanges = $validated['sqft_ranges'] ?? null;
            $serviceGroupIds = array_key_exists('service_group_ids', $validated)
                ? collect($validated['service_group_ids'] ?? [])
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all()
                : null;
            unset($validated['sqft_ranges']);
            unset($validated['service_group_ids']);

            $service->update($validated);
            if ($this->serviceGroupsFeatureAvailable() && $serviceGroupIds !== null) {
                $service->serviceGroups()->sync($serviceGroupIds);
            }

            // Update sqft ranges if provided
            if ($sqftRanges !== null) {
                // Get existing range IDs
                $existingIds = $service->sqftRanges()->pluck('id')->toArray();
                $submittedIds = [];

                foreach ($sqftRanges as $range) {
                    if (!empty($range['id'])) {
                        // Update existing range
                        $submittedIds[] = $range['id'];
                        ServiceSqftRange::where('id', $range['id'])
                            ->where('service_id', $service->id)
                            ->update([
                                'sqft_from' => $range['sqft_from'],
                                'sqft_to' => $range['sqft_to'],
                                'duration' => $range['duration'] ?? null,
                                'price' => $range['price'],
                                'photographer_pay' => $range['photographer_pay'] ?? null,
                                'photographer_pay_type' => $range['photographer_pay_type'] ?? 'fixed',
                                'photographer_pay_percent' => $range['photographer_pay_percent'] ?? null,
                                'photo_count' => $range['photo_count'] ?? null,
                            ]);
                    } else {
                        // Create new range
                        $newRange = $service->sqftRanges()->create($range);
                        $submittedIds[] = $newRange->id;
                    }
                }

                // Delete ranges that were not submitted
                $toDelete = array_diff($existingIds, $submittedIds);
                if (!empty($toDelete)) {
                    ServiceSqftRange::whereIn('id', $toDelete)->delete();
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Service updated successfully',
                'data' => $this->loadServiceRelations($service)
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to update service.',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e)
            ], 500);
        }
    }

    public function show($id)
    {
        $relations = ['category', 'sqftRanges'];
        if ($this->serviceGroupsFeatureAvailable()) {
            $relations[] = 'serviceGroups';
        }

        $service = Service::with($relations)->find($id);

        if (!$service) {
            return response()->json(['message' => 'Service not found'], 404);
        }

        return response()->json(['service' => $service], 200);
    }

    public function destroy($id)
    {
        $service = Service::find($id);

        if (!$service) {
            return response()->json(['message' => 'Service not found'], 404);
        }

        $service->delete();

        return response()->json(['message' => 'Service deleted successfully'], 200);
    }

    protected function resolveVisibleClient(Request $request): ?User
    {
        $authenticatedUser = auth('sanctum')->user();

        if ($authenticatedUser && $authenticatedUser->role === 'client') {
            return $this->serviceGroupsFeatureAvailable()
                ? $authenticatedUser->loadMissing('serviceGroups')
                : $authenticatedUser;
        }

        if (app(\App\Services\Shoots\ShootAuthorizationSupport::class)->canBookOutsideClientServiceGroups($authenticatedUser)) {
            return null;
        }

        if (!$request->filled('client_id') || !$authenticatedUser) {
            return null;
        }

        if (!in_array($authenticatedUser->role, ['admin', 'superadmin', 'editing_manager'], true)) {
            return null;
        }

        $query = User::query()->where('role', 'client');

        if ($this->serviceGroupsFeatureAvailable()) {
            $query->with('serviceGroups');
        }

        return $query->find($request->integer('client_id'));
    }

    private function areaPricing(Request $request, ?Service $service = null): array
    {
        if (! $request->hasAny(['area_rate', 'area_unit', 'pricing_type']) && ! $service?->usesAreaPricing()) {
            return [];
        }

        $unit = $request->input('area_unit', $service?->area_unit);
        $rate = $request->input('area_rate', $service?->area_rate);
        $tiered = $request->input('pricing_type', $service?->pricing_type) === 'variable';
        $fields = Validator::make(['area_unit' => $unit, 'area_rate' => $rate], [
            'area_unit' => [$tiered ? 'prohibited' : 'required_with:area_rate', 'nullable', 'in:sqft,sqm'],
            'area_rate' => [$tiered ? 'prohibited' : 'required_with:area_unit', 'nullable', 'numeric', 'decimal:0,4', 'min:0.0001', 'max:99999999.9999'],
        ])->validate();

        if ($unit !== null) {
            $fields['price'] = 0;
        }
        return $fields;
    }

    protected function loadServiceRelations(Service $service): Service
    {
        $relations = ['sqftRanges', 'category'];

        if ($this->serviceGroupsFeatureAvailable()) {
            $relations[] = 'serviceGroups';
        }

        return $service->load($relations);
    }

    protected function serviceGroupsFeatureAvailable(): bool
    {
        try {
            if (!class_exists(ServiceGroup::class)) {
                return false;
            }

            return ServiceGroup::isFeatureAvailable();
        } catch (\Throwable $exception) {
            \App\Services\ApiErrorResponder::log($exception, 'warning');

            return false;
        }
    }

    /**
     * Calculate price for a service based on square footage.
     */
    public function calculatePrice(Request $request, $id)
    {
        $service = Service::with('sqftRanges')->find($id);

        if (!$service) {
            return response()->json(['message' => 'Service not found'], 404);
        }

        $sqft = $request->input('sqft');

        return response()->json([
            'service_id' => $service->id,
            'sqft' => $sqft,
            'price' => $service->getPriceForSqft($sqft),
            'photographer_pay' => $service->getPhotographerPayForSqft($sqft),
            'duration' => $service->getDurationForSqft($sqft),
            'shoot_duration_minutes' => $service->getShootDurationMinutes($sqft === null ? null : (int) $sqft),
            'pricing_type' => $service->pricing_type,
            'area_unit' => $service->area_unit,
            'area_rate' => $service->area_rate,
        ]);
    }
}
