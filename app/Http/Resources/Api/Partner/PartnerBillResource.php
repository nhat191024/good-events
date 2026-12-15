<?php

namespace App\Http\Resources\Api\Partner;

use App\Http\Resources\Api\PartnerBillAccessoryResource;
use App\Models\PartnerBill;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PartnerBill */
class PartnerBillResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status;
        $statusValue = $status instanceof \BackedEnum ? $status->value : (string) $status;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'category' => $this->category->name,
            'client_name' => $this->client->name ?? 'Ghost User',
            'date' => optional($this->date)->toDateString(),
            'start_time' => optional($this->start_time)->format('H:i'),
            'end_time' => optional($this->end_time)->format('H:i'),
            'address' => $this->address,
            'final_total' => $this->final_total ?? $this->details[0]->total ?? 0,
            'updated_at' => optional($this->updated_at)->diffForHumans(),

            'event' => $this->event->name ?? $this->custom_event ?? 'N/A',
            'note' => $this->note,
            'requires_invoice' => $this->requires_invoice,
            'accessories' => PartnerBillAccessoryResource::collection($this->whenLoaded('accessories')),
            'booking_photos' => $this->getMedia('booking_photos')
                ->map(fn ($media): string => $media->getUrl())
                ->values()
                ->all(),
            'status' => $statusValue,
            'is_accept' => (bool) $this->is_accept,
            'thread_id' => $this->thread_id,
            'review_exists' => $this->whenHas('review_exists', fn ($exists) => (bool) $exists),
            'is_overdue' => $this->completion_reminder_started_at ? true : false,
        ];
    }
}
