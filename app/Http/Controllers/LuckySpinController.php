<?php

namespace App\Http\Controllers;

use App\Models\LuckySpinDraw;
use App\Services\LuckySpinService;
use App\Services\Settings\LuckySpinSettings;
use App\Support\Api\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LuckySpinController extends Controller
{
    public function index(Request $request, LuckySpinService $service): View|JsonResponse
    {
        $settings = LuckySpinSettings::read();
        abort_unless(LuckySpinSettings::active($settings), 404);
        $user = $request->user();
        $data = [
            'progress' => $service->progress($user, $settings),
            'threshold' => $settings['threshold'],
            'endsAt' => $settings['ends_at'],
            'virtual' => (bool) $user->is_virtual,
            'prizes' => array_map(LuckySpinSettings::display(...), $settings['prizes']),
            'history' => LuckySpinDraw::where('user_id', $user->id)->where('is_virtual', $user->is_virtual)
                ->latest('id')->limit(100)->get()->map($this->result(...)),
        ];

        return $request->is('api/*') ? ApiResponse::success($data) : view('lucky-spin.index', $data);
    }

    public function draw(Request $request, LuckySpinService $service): JsonResponse
    {
        $input = $request->validate(['request_id' => ['required', 'uuid']]);
        try {
            $draw = $service->draw($request->user(), $input['request_id']);
        } catch (DomainException $exception) {
            return ApiResponse::error($exception->getMessage(), status: 409);
        }

        return ApiResponse::success($this->result($draw) + [
            'progress' => $service->progress($request->user(), LuckySpinSettings::read()),
        ]);
    }

    private function result(LuckySpinDraw $draw): array
    {
        return [
            'id' => $draw->id, 'slot' => $draw->slot, 'prize' => LuckySpinSettings::display($draw->prize),
            'type' => $draw->prize['type'], 'value' => $draw->prize['value'],
            'time' => $draw->created_at->timezone(LuckySpinSettings::TIMEZONE)->format('d/m H:i:s'),
        ];
    }
}
