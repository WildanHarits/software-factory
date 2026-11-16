<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Tickets\TicketAttachments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Supporting files on a ticket.
 */
class TicketAttachmentController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project, Ticket $ticket, TicketAttachments $attachments): RedirectResponse
    {
        Gate::authorize('work', $project);

        $request->validate([
            ...TicketAttachments::rules(),
            'attachments' => ['required', 'array', 'min:1', 'max:'.TicketAttachments::MAX_PER_TICKET],
        ]);

        $files = $attachments->store($ticket, $request->file('attachments', []), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(':count file attached.|:count files attached.', count($files), ['count' => count($files)])]);

        return back();
    }

    /**
     * Download a file. Always sent as a download, so an uploaded HTML or SVG file never runs in the app's pages.
     */
    public function show(Team $current_team, Project $project, Ticket $ticket, TicketAttachment $attachment): StreamedResponse
    {
        Gate::authorize('view', $project);

        $disk = Storage::disk(TicketAttachment::DISK);

        abort_unless($disk->exists($attachment->path), 404);

        return $disk->download($attachment->path, $attachment->name, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Team $current_team, Project $project, Ticket $ticket, TicketAttachment $attachment): RedirectResponse
    {
        Gate::authorize('work', $project);

        $attachment->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name removed.', ['name' => $attachment->name])]);

        return back();
    }
}
