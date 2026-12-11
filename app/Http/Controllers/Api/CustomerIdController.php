<?php

namespace App\Http\Controllers\Api;

use App\Actions\CustomerIdCheck;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver's check of the customer's ID at the door: the scan of its barcode and the picture of its front.
 */
class CustomerIdController extends Controller
{
    use RespondsWithApiErrors;

    public function scan(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate(['order_id' => ['required', 'string', 'max:40'], 'barcode' => ['required', 'string', 'max:4000']]);
        [$status, $answer] = CustomerIdCheck::scan($request->user(), $data['order_id'], $data['barcode']);

        return response()->json($answer, $status);
    }

    public function photo(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate(['order_id' => ['required', 'string', 'max:40'], 'image' => ['required', 'file', 'mimes:jpeg,jpg,png', 'max:10048']]);
        [$status, $answer] = CustomerIdCheck::photo($request->user(), $data['order_id'], $request->file('image'));

        return response()->json($answer, $status);
    }
}
