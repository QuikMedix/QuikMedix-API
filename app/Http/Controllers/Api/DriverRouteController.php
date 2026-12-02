<?php

namespace App\Http\Controllers\Api;

use App\Actions\DriverManifest;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver's own route in the app: the manifest of stops, and arriving at one.
 */
class DriverRouteController extends Controller
{
    use RespondsWithApiErrors;

    public function manifest(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }

        return response()->json(DriverManifest::for((int) $request->user()->id));
    }

    public function arrived(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'type' => ['required', 'in:pharmacy,patient,office'], 'id' => ['required', 'integer'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
        $location = isset($data['latitude'], $data['longitude']) ? $data['latitude'].','.$data['longitude'] : null;
        [$status, $answer] = DriverManifest::arrive((int) $request->user()->id, $data['type'], (int) $data['id'], $location);

        return response()->json($answer, $status);
    }
}
