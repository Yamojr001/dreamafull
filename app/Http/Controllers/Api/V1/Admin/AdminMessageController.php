<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Policies\AdminAccess;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminMessageController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canManageMessages($user), 403);

        $query = Message::query()->orderBy('key')->orderBy('language');
        if ($request->filled('language')) {
            $query->where('language', (string) $request->input('language'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function upsert(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canManageMessages($user), 403);

        $data = $request->validate([
            'key' => ['required', 'string', 'max:96'],
            'tier_or_alert' => ['required', 'string', 'max:48'],
            'language' => ['required', 'in:en,ha'],
            'body' => ['required', 'string', 'max:2000'],
            'status' => ['sometimes', 'in:draft,in_review,approved,live'],
        ]);

        $status = (string) ($data['status'] ?? 'draft');
        if (in_array($status, ['approved', 'live'], true) && !$user->hasRole('clinician')) {
            return response()->json(['message' => 'Only a clinician can approve or publish clinical messages.'], 403);
        }

        $msg = Message::query()->updateOrCreate(
            ['key' => $data['key'], 'language' => $data['language']],
            [
                'tier_or_alert' => $data['tier_or_alert'],
                'body' => $data['body'],
                'status' => $status,
                'approved_by' => in_array($status, ['approved', 'live'], true) ? $user->id : null,
            ],
        );

        $this->audit->record($user, 'message.upserted', "{$msg->key}:{$msg->language}", ['status' => $msg->status]);

        return response()->json($msg);
    }
}
