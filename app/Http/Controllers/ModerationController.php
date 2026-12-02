<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponse;
use App\Services\ModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ModerationController extends Controller
{
    public function __construct(private ModerationService $moderation) {}

    /** POST /api/content/report */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(ModerationService::TYPES)],
            'id' => ['required', 'integer'],
            'reason' => ['required', Rule::in(ModerationService::REASONS)],
            'details' => ['nullable', 'string', 'max:500'],
        ]);
        $item = $this->moderation->find($request->user(), $data['type'], $data['id']);
        if (!$item) {
            return ApiResponse::notFound('We couldn’t find that message.');
        }
        $this->moderation->report($request->user(), $data['type'], $item, $data['reason'], $data['details'] ?? null);

        return ApiResponse::success('Thanks for reporting. We’ve hidden it, and our team will review it within 24 hours.');
    }

    /** POST /api/content/block */
    public function block(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(ModerationService::TYPES)],
            'id' => ['required', 'integer'],
        ]);
        $item = $this->moderation->find($request->user(), $data['type'], $data['id']);
        if (!$item) {
            return ApiResponse::notFound('We couldn’t find that message.');
        }
        $this->moderation->block($request->user(), $item);

        return ApiResponse::success('Blocked. You won’t see messages from this guest on your walls or events again.');
    }
}
