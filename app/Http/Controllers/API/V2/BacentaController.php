<?php

namespace App\Http\Controllers\API\V2;

use App\Http\Controllers\API\BaseController as BaseController;
use App\Models\Bacenta;
use App\Models\Member;
use App\Models\Service;
use App\Models\Zone;
use Illuminate\Http\Request;

class BacentaController extends BaseController
{
    //
    public function index() {
        $user = auth()->user();

        $query = Bacenta::with(['leader', 'region.stream', 'zone'])
            ->withCount('members');

        if ($user->hasRole(['Super Admin', 'General Admin', 'Bishop'])) {
            // See all
        } elseif ($user->hasRole('Region Lead')) {
            $region = $user->region;
            if ($region) {
                $query->where('region_id', $region->id);    
            } else {
                return $this->sendError('No region assigned', [], 403);
            }
        } elseif ($user->hasRole('Bacenta Leader')) {
            $query->where('leader_id', $user->id);
        } else {
            return $this->sendError('Unauthorized', [], 403);
        }

        $bacentas = $query->get();

        return $this->sendResponse($bacentas, 'Bacentas retrieved successfully.');
    }

    public function update(Request $request, $id)
    {
        $user = auth()->user();
        $bacenta = Bacenta::find($id);
        if (!$bacenta) {
            return $this->sendError('Bacenta not found', [], 404);
        }

        // Authorization: Super Admin / General Admin / Bishop can update any bacenta;
        // Region Lead can only update bacentas in their region;
        // Bacenta Leader can only update their own bacenta.
        if ($user->hasRole(['Super Admin', 'General Admin', 'Bishop'])) {
            // unrestricted
        } elseif ($user->hasRole('Region Lead')) {
            if (!$user->region || $bacenta->region_id !== $user->region->id) {
                return $this->sendError('Unauthorized', ['error' => 'You can only manage bacentas in your region.'], 403);
            }
        } elseif ($user->hasRole('Bacenta Leader')) {
            if ($bacenta->leader_id !== $user->id) {
                return $this->sendError('Unauthorized', ['error' => 'You do not have access to this bacenta.'], 403);
            }
        } else {
            return $this->sendError('Unauthorized', [], 403);
        }

        $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'leader_id' => 'sometimes|nullable|exists:users,id',
            'region_id' => 'sometimes|exists:regions,id',
            'zone_id' => 'sometimes|nullable|exists:zones,id',
        ]);

        $previous = [(int) $bacenta->region_id, (int) $bacenta->zone_id];
        $bacenta->fill($request->only(['name', 'leader_id', 'region_id', 'zone_id']));

        // A bacenta's region is the source of truth for every scoped read; its
        // zone must sit inside that region.
        if ($bacenta->zone_id) {
            $zoneRegionId = (int) Zone::find($bacenta->zone_id)?->region_id;
            if ($zoneRegionId !== (int) $bacenta->region_id) {
                if ($request->has('zone_id')) {
                    return $this->sendError('That zone is in a different region.', ['zone_id' => ['The zone must be in the bacenta\'s region.']], 422);
                }
                // Moved to another region: the old zone no longer applies.
                $bacenta->zone_id = null;
            }
        }

        $bacenta->save();

        if ($previous !== [(int) $bacenta->region_id, (int) $bacenta->zone_id]) {
            $bacenta->syncHierarchyCopies();
        }

        return $this->sendResponse($bacenta, 'Bacenta updated successfully.');

    }

    public function create(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'leader_id' => 'required|exists:users,id',
            'region_id' => 'required|exists:regions,id',
            'zone_id' => 'nullable|exists:zones,id',
        ]);

        if ($request->filled('zone_id')
            && (int) Zone::find($request->zone_id)->region_id !== (int) $request->region_id) {
            return $this->sendError('That zone is in a different region.', ['zone_id' => ['The zone must be in the bacenta\'s region.']], 422);
        }

        $bacenta = Bacenta::create($request->only(['name', 'leader_id', 'zone_id', 'region_id']));

        return $this->sendResponse($bacenta, 'Bacenta created successfully.');
    }

    public function show($id)
    {
        [$bacenta, $error] = $this->getAccessibleBacenta($id);
        if ($error) {
            return $error;
        }

        $recentServices = $bacenta->services()
            ->orderByDesc('date')
            ->limit(4)
            ->get(['id', 'bacenta_id', 'date', 'attendance', 'offering']);

        $bacenta->setRelation('recent_services', $recentServices);

        return $this->sendResponse($bacenta->load(['leader', 'zone', 'region.stream', 'location'])->loadCount('members'), 'Bacenta retrieved successfully.');
    }

    public function members(Request $request, $id)
    {
        [$bacenta, $error] = $this->getAccessibleBacenta($id);
        if ($error) {
            return $error;
        }

        $members = $bacenta->members()
            ->orderBy('name')
            ->get();

        return $this->sendResponse($members, 'Bacenta members retrieved successfully.');
    }

    public function suspend($id)
    {
        return $this->setActiveState($id, false, 'Bacenta suspended successfully.');
    }

    public function activate($id)
    {
        return $this->setActiveState($id, true, 'Bacenta activated successfully.');
    }

    private function setActiveState($id, bool $active, string $message)
    {
        $user = auth()->user();
        $bacenta = Bacenta::find($id);
        if (!$bacenta) {
            return $this->sendError('Bacenta not found', [], 404);
        }

        if ($user->hasRole('Region Lead') && (!$user->region || $bacenta->region_id !== $user->region->id)) {
            return $this->sendError('Unauthorized', ['error' => 'You can only manage bacentas in your region.'], 403);
        }

        $bacenta->update(['is_active' => $active]);

        return $this->sendResponse($bacenta, $message);
    }

    /**
     * Resolve a bacenta the current user may view, following the same
     * scoping rules as index().
     *
     * @return array{0: Bacenta|null, 1: \Illuminate\Http\JsonResponse|null}
     */
    private function getAccessibleBacenta($id): array
    {
        $user = auth()->user();
        $bacenta = Bacenta::find($id);

        if (!$bacenta) {
            return [null, $this->sendError('Bacenta not found', [], 404)];
        }

        if ($user->hasRole(['Super Admin', 'General Admin', 'Bishop'])) {
            return [$bacenta, null];
        }

        if ($user->hasRole('Region Lead')) {
            if ($user->region && $bacenta->region_id === $user->region->id) {
                return [$bacenta, null];
            }
            return [null, $this->sendError('Unauthorized', ['error' => 'You do not have access to this bacenta.'], 403)];
        }

        if ($user->hasRole('Bacenta Leader')) {
            if ($bacenta->leader_id === $user->id) {
                return [$bacenta, null];
            }
            return [null, $this->sendError('Unauthorized', ['error' => 'You do not have access to this bacenta.'], 403)];
        }

        return [null, $this->sendError('Unauthorized', [], 403)];
    }
}
