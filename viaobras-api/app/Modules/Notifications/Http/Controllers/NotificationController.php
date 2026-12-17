<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Modules\Shared\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sino: cada pessoa vê e marca só os próprios avisos (na organização ativa). */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $mine = fn () => Notification::query()->where('user_id', $request->user()->getKey());
        $rows = $mine()->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get();

        return response()->json([
            'unread_count' => $mine()->whereNull('read_at')->count(),
            'data' => $rows->map(fn (Notification $n) => [
                'uuid' => $n->uuid, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body, 'link' => $n->link,
                'read' => $n->read_at !== null, 'created_at' => $n->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function read(Request $request, string $uuid): JsonResponse
    {
        $notification = Notification::query()->where('user_id', $request->user()->getKey())->where('uuid', $uuid)->first()
            ?? throw ApiException::notFound('Aviso não encontrado.');
        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['message' => 'ok']);
    }

    public function readAll(Request $request): JsonResponse
    {
        Notification::query()->where('user_id', $request->user()->getKey())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'ok']);
    }
}
