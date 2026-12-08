<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Work;
use App\Models\Device;
use App\Trait\ApiResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkResource;
use Illuminate\Support\Facades\Auth;

final class WorkController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return ApiResponse::sendResponse('data retrieved successfully', []);
        }

        $deviceId = $request->get('device_id');
        if ($deviceId) {
            $device = $user->devices()->where('id', $deviceId)->first();
        } else {
            $device = $user->devices()->first();
        }

        if (!$device) {
            return ApiResponse::sendResponse('data retrieved successfully', []);
        }

        $works = Work::where('device_id', $device->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return ApiResponse::sendResponse('data retrieved successfully', WorkResource::collection($works->load('device')));
    }

    public function allWorks()
    {
        return ApiResponse::sendResponse('data retrieved successfully', WorkResource::collection(Work::with('device')->get()));
    }
}
