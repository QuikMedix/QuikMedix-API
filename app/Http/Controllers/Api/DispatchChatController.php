<?php

namespace App\Http\Controllers\Api;

use App\Actions\DispatchChat;
use App\Http\Controllers\Concerns\RespondsWithApiErrors;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver app's chat with dispatch.
 */
class DispatchChatController extends Controller
{
    use RespondsWithApiErrors;

    /** The conversation. Opening it marks what dispatch wrote as read. */
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $thread = DispatchChat::thread($request->user());
        DispatchChat::markRead($request->user());

        return response()->json($thread);
    }

    /** For the badge: how many messages wait, without reading them. */
    public function unread(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }

        return response()->json(['unread' => DispatchChat::unread($request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('driver')) {
            return $this->forbidden();
        }
        $data = $request->validate(['message' => ['required', 'string', 'max:'.DispatchChat::MAX_LENGTH]]);
        [$status, $answer] = DispatchChat::send($request->user(), trim($data['message']));

        return response()->json($answer, $status);
    }
}
