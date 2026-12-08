<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use App\Http\Resources\WorkResource;
use Illuminate\Http\Resources\Json\JsonResource;

class DeviceResource extends JsonResource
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
            'name' => $this->name,
            'status' => $this->status ? true : false,
            'connection' => $this->connection ? true : false,
            'device_number' => $this->device_number,
            'user' => $this->whenLoaded('user', fn () => $this->userData()),
             'works' => $this->whenLoaded('works', fn() => WorkResource::collection($this->works)),
            'daily_analysis' => $this->when(isset($this->daily_analysis), $this->daily_analysis),
        ];
    }

    private function userData(): array
    {
        return [
            'id' => $this->user->id,
            'name' => $this->user->name,
            'email' => $this->user->email,
            'phone' => $this->user->phone,
            'image' => $this->user->image ? asset('storage/'.$this->user->image) : asset('storage/user.png'),
        ];
    }
}
