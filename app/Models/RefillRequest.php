<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A refill a patient asked their pharmacy for, and the pharmacy's answer.
 */
class RefillRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    /** How many requests a patient can have waiting for an answer. */
    public const MOST_PENDING = 5;

    protected $guarded = [];

    protected $casts = ['answered_at' => 'datetime'];

    /**
     * The request as the patient app gets it.
     *
     * @return array<string, mixed>
     */
    public function forPatient(): array
    {
        return [
            'id' => (int) $this->id,
            'order_id' => $this->order_id === null ? null : (int) $this->order_id,
            'note' => $this->note,
            'status' => $this->status,
            // What the pharmacy wrote with its answer.
            'answer' => $this->answer,
            'requested_at' => $this->created_at?->toIso8601String(),
            'answered_at' => $this->answered_at?->toIso8601String(),
            // The delivery order the pharmacy made from the request, once there is one.
            'new_order_id' => $this->new_order_id === null ? null : (int) $this->new_order_id,
        ];
    }
}
