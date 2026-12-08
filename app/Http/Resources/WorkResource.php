<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class WorkResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'timer' =>  Carbon::parse($this->timer)->format('H:i'),
            'status' => $this->status?true:false,
            'created_at' => Carbon::parse($this->created_at)->format('H:i'),
            // 'device' => $this->whenLoaded('device', fn () => [
            //     'id' => $this->device->id,
            //     'name' => $this->device->name,
            //     'status' => $this->device->status,
            //     'device_number' => $this->device->device_number,
            // ]),
        ];
    }
}
