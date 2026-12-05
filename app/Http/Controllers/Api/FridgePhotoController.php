<?php

namespace App\Http\Controllers\Api;

use App\Actions\FridgePhoto;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver's photo of a fridge order inside the portable fridge.
 */
class FridgePhotoController extends Controller
{
    use RespondsWithApiErrors;

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:40'],
            'image' => ['required', 'file', 'mimes:jpeg,jpg,png', 'max:10048'],
        ]);
        [$status, $answer] = FridgePhoto::store($request->user(), $data['order_id'], $request->file('image'));

        return response()->json($answer, $status);
    }
}
