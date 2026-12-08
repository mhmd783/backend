<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\Device;
use App\Models\Work;
use App\Trait\ApiResponse;
use Illuminate\Http\Request;
use App\Services\MqttService;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeviceRequest;
use App\Http\Requests\UpdateDeviceRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Http\Resources\DeviceResource;
use App\Services\DeviceAnalyticsService;

final class DeviceController extends Controller
{
    public function toggle(Request $request, $deviceId)
    {
        $request->validate([
            'status' => 'required|boolean',
        ]);

        $device = Device::where('id', $deviceId)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $topic = "devices/{$device->device_number}/command";
        $status = (bool) $request->status;

        $mqttSuccess = false;
        try {
            app(MqttService::class)->publish($topic, [
                'status' => $status,
            ]);
            $mqttSuccess = true;
        } catch (\Throwable $e) {
            Log::error('Device command delivery via MQTT failed', [
                'device_id' => $device->id,
                'device_number' => $device->device_number,
                'topic' => $topic,
                'error' => $e->getMessage(),
            ]);

            if (!config('mqtt.allow_http_fallback', true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Device command could not be delivered. Please try again.',
                ], 503);
            }
        }

        // Persist the desired state in DB so HTTP polling can sync it
        $device->update([
            'status' => $status,
        ]);

        // Record this toggle event in the works log (for analytics & timeline)
        Work::create([
            'device_id' => $device->id,
            'timer'     => now()->format('H:i:s'),
            'status'    => $status,
        ]);

        return response()->json([
            'status'  => true,
            'message' => $mqttSuccess ? 'Command published successfully' : 'Command updated successfully (HTTP sync)',
        ]);
    }

    public function check(string $device_number)
    {
        $device = Device::where('device_number', $device_number)->first();
        if (!$device) {
            return ApiResponse::errorResponse('Device not found', 404);
        }

        // Mark device as connected/alive
        $device->update(['connection' => true]);

        return ApiResponse::sendResponse('Device retrieved successfully', [
            'status' => $device->status ? true : false,
        ]);
    }

    public function allDevices()
    {
        return ApiResponse::sendResponse('data retrieved successfully', DeviceResource::collection(Device::with(['user'])->get()));
    }

    public function index(Request $request)
    {
        $devices = Device::with(['user'])
            ->where('user_id', auth()->id())
            ->get();

        return ApiResponse::sendResponse(
            'data retrieved successfully',
            DeviceResource::collection($devices)
        );
    }

    public function show(Request $request, Device $device)
    {
        if ($device->user_id !== auth()->id()) {
            return ApiResponse::errorResponse('Unauthorized', 403);
        }

        $date = $request->filled('date')
            ? $request->date
            : now()->toDateString();

        $data = DeviceAnalyticsService::daily($device, $date);

        $device->setAttribute('daily_analysis', [
            'date'            => Carbon::parse($date)->format('d/m/Y'),
            'off_count'       => $data['offCount'],
            'on_count'        => $data['onCount'],
            'working_minutes' => round($data['totalMinutes'], 0),
            'working_hours'   => round($data['totalMinutes'] / 60, 0),
            'works'           => $data['works']
        ]);

        return ApiResponse::sendResponse(
            'data retrieved successfully',
            new DeviceResource($device->load([
                'works' => function ($q) use ($date) {
                    $q->whereDate('created_at', $date);
                }
            ]))
        );
    }

    public function store(DeviceRequest $request)
    {
        $data = $request->validated();
        $data['user_id'] = Auth::id();

        $device = Device::updateOrCreate(
            ['device_number' => $data['device_number']],
            $data
        );

        return ApiResponse::sendResponse('Device created successfully', new DeviceResource($device));
    }

    public function update(UpdateDeviceRequest $request, Device $device)
    {
        if ($device->user_id !== auth()->id()) {
            return ApiResponse::errorResponse('Unauthorized', 403);
        }

        $device->update($request->validated());

        return ApiResponse::sendResponse('Device updated successfully', new DeviceResource($device));
    }

    public function destroy(Device $device)
    {
        if ($device->user_id !== auth()->id()) {
            return ApiResponse::errorResponse('Unauthorized', 403);
        }

        $device->update([
            'user_id' => null,
            'name' => null,
        ]);

        return ApiResponse::sendResponse('Device removed successfully');
    }
}
