<?php

namespace App\Tickets;

use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\Validation\ValidationException;

/**
 * Supporting files on tickets: validation, storage, and the copy the agent gets in its workspace.
 */
class TicketAttachments
{
    /** Per file. The web server and PHP accept 20 MB per request, so a few files fit in one upload. */
    public const MAX_KILOBYTES = 10 * 1024;

    public const MAX_PER_TICKET = 20;

    /** Where the files appear in the agent's checkout. Excluded from git, so never committed. */
    public const WORKSPACE_FOLDER = '.software-factory/attachments';

    /**
     * Files the agent can read well (images, PDFs, text and code), plus office documents for people.
     */
    public const EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg',
        'pdf',
        'txt', 'md', 'csv', 'json', 'yaml', 'yml', 'xml', 'html', 'css', 'js', 'ts', 'sql', 'log',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    ];

    /**
     * Validation rules for an `attachments[]` upload field.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $field = 'attachments'): array
    {
        return [
            $field => ['nullable', 'array', 'max:'.self::MAX_PER_TICKET],
            "{$field}.*" => ['required', FileRule::types(self::EXTENSIONS)->max(self::MAX_KILOBYTES)],
        ];
    }

    /**
     * Save uploaded files on a ticket.
     *
     * @param  array<int, UploadedFile>  $files
     * @return array<int, TicketAttachment>
     *
     * @throws ValidationException
     */
    public function store(Ticket $ticket, array $files, ?User $user): array
    {
        if ($files === []) {
            return [];
        }

        if ($ticket->attachments()->count() + count($files) > self::MAX_PER_TICKET) {
            throw ValidationException::withMessages([
                'attachments' => __('A feature can have at most :max files.', ['max' => self::MAX_PER_TICKET]),
            ]);
        }

        return array_map(function (UploadedFile $file) use ($ticket, $user) {
            $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
            $path = $file->storeAs("ticket-attachments/{$ticket->id}", Str::uuid().'.'.$extension, TicketAttachment::DISK);

            return $ticket->attachments()->create([
                'uploaded_by' => $user?->id,
                'name' => $this->safeName($file->getClientOriginalName(), $extension),
                'path' => $path,
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        }, array_values($files));
    }

    /**
     * Copy the ticket's files into a checkout and keep that folder out of git.
     * Returns the file names as the agent sees them, relative to the checkout.
     *
     * @return array<int, string>
     */
    public function copyToWorkspace(Ticket $ticket, string $worktree, string $gitExcludeFile): array
    {
        $attachments = $ticket->attachments()->get();

        if ($attachments->isEmpty()) {
            return [];
        }

        $folder = $worktree.'/'.self::WORKSPACE_FOLDER;
        File::ensureDirectoryExists($folder, 0700);
        $this->excludeFromGit($gitExcludeFile);

        $disk = Storage::disk(TicketAttachment::DISK);
        $used = [];
        $paths = [];

        foreach ($attachments as $attachment) {
            if (! $disk->exists($attachment->path)) {
                continue;
            }

            $name = $this->uniqueName($attachment->name, $used);
            File::copy($disk->path($attachment->path), "{$folder}/{$name}");
            $paths[] = self::WORKSPACE_FOLDER."/{$name}";
        }

        return $paths;
    }

    /**
     * Instructions for the agent, added to its system prompt when a ticket has files.
     *
     * @param  array<int, string>  $paths
     */
    public static function promptFor(array $paths): ?string
    {
        if ($paths === []) {
            return null;
        }

        return 'The person who wrote this feature attached supporting files (mockups, briefs, sample data). '
            .'They are in the working directory at: '.implode(', ', $paths).'. '
            .'Read the ones that are relevant before you work, and follow them where they apply. '
            .'Do not move, edit, delete or commit them, and do not copy them into the repository unless the feature asks for that.';
    }

    private function excludeFromGit(string $excludeFile): void
    {
        $pattern = '/'.explode('/', self::WORKSPACE_FOLDER)[0].'/';
        $current = File::exists($excludeFile) ? File::get($excludeFile) : '';

        if (! in_array($pattern, array_map('trim', explode("\n", $current)), true)) {
            File::ensureDirectoryExists(dirname($excludeFile));
            File::append($excludeFile, (str_ends_with($current, "\n") || $current === '' ? '' : "\n")."{$pattern}\n");
        }
    }

    /**
     * A file name without folders or odd characters, keeping the extension.
     */
    private function safeName(string $original, string $extension): string
    {
        $base = pathinfo(basename(str_replace('\\', '/', $original)), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '-', $base), ' .-') ?: 'file';

        return Str::limit($base, 120, '').'.'.$extension;
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueName(string $name, array &$used): string
    {
        $candidate = $name;
        $counter = 2;

        while (isset($used[strtolower($candidate)])) {
            $candidate = pathinfo($name, PATHINFO_FILENAME)."-{$counter}.".pathinfo($name, PATHINFO_EXTENSION);
            $counter++;
        }

        $used[strtolower($candidate)] = true;

        return $candidate;
    }
}
