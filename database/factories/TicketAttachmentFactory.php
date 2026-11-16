<?php

namespace Database\Factories;

use App\Models\Ticket;
use App\Models\TicketAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TicketAttachment>
 */
class TicketAttachmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'uploaded_by' => null,
            'name' => 'brief.txt',
            'path' => 'ticket-attachments/'.Str::uuid().'.txt',
            'mime_type' => 'text/plain',
            'size' => 12,
        ];
    }
}
