<?php

namespace App\Http\Controllers\Api;

use App\Actions\DriverSession;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver app's Hub check-in: checking in, the driver's license, the route's bin.
 */
class DriverSessionController extends Controller
{
    use RespondsWithApiErrors;

    public function show(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }

        return response()->json(DriverSession::state($request->user()->id));
    }

    public function checkIn(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate(['latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180']]);
        $location = isset($data['latitude'], $data['longitude']) ? $data['latitude'].','.$data['longitude'] : null;
        [$status, $answer] = DriverSession::checkIn($request->user()->id, $location);

        // "ok" says in one word whether the step was taken; the app has no other way to tell.
        return response()->json($answer + ['ok' => $status < 300], $status);
    }

    public function license(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        // The text of the barcode as the camera read it. It is checked and not kept.
        $data = $request->validate(['barcode' => ['required', 'string', 'max:4000']]);
        [$status, $answer] = DriverSession::verifyLicense($request->user()->id, $data['barcode']);

        // "ok" says in one word whether the step was taken; the app has no other way to tell.
        return response()->json($answer + ['ok' => $status < 300], $status);
    }

    public function bin(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);
        [$status, $answer] = DriverSession::scanBin($request->user()->id, $data['code']);

        // "ok" says in one word whether the step was taken; the app has no other way to tell.
        return response()->json($answer + ['ok' => $status < 300], $status);
    }
}
