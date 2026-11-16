import { Form } from '@inertiajs/react';
import { FileText, Image, Paperclip, Trash2, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, show, store } from '@/routes/projects/tickets/attachments';
import type { TicketAttachment } from '@/types';

/** Must match TicketAttachments::EXTENSIONS on the server. */
export const ATTACHMENT_ACCEPT = [
    'png',
    'jpg',
    'jpeg',
    'gif',
    'webp',
    'svg',
    'pdf',
    'txt',
    'md',
    'csv',
    'json',
    'yaml',
    'yml',
    'xml',
    'html',
    'css',
    'js',
    'ts',
    'sql',
    'log',
    'doc',
    'docx',
    'xls',
    'xlsx',
    'ppt',
    'pptx',
]
    .map((extension) => `.${extension}`)
    .join(',');

const HELP =
    'Mockups, briefs, sample data… Up to 10 MB each (20 MB per upload). The agent reads them on every run; they are never committed.';

type TicketArgs = { current_team: string; project: string; ticket: number };

/** The first error for the file field or any single file ("attachments.0"). */
export function attachmentError(
    errors: Record<string, string | undefined>,
): string | undefined {
    return (
        errors.attachments ??
        Object.entries(errors).find(([key]) =>
            key.startsWith('attachments.'),
        )?.[1]
    );
}

export function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    if (bytes < 1024 * 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** File field for the New feature form. */
export function AttachmentPicker({
    errors,
}: {
    errors: Record<string, string | undefined>;
}) {
    const [count, setCount] = useState(0);

    return (
        <div className="grid gap-2">
            <Label htmlFor="attachments">Supporting files (optional)</Label>
            <Input
                id="attachments"
                name="attachments[]"
                type="file"
                multiple
                accept={ATTACHMENT_ACCEPT}
                onChange={(event) => setCount(event.target.files?.length ?? 0)}
                data-test="ticket-attachments-input"
            />
            <p className="text-xs text-muted-foreground">
                {count > 0
                    ? `${count} ${count === 1 ? 'file' : 'files'} selected. `
                    : ''}
                {HELP}
            </p>
            <InputError message={attachmentError(errors)} />
        </div>
    );
}

/** The files on a ticket, with download links, and adding or removing files. */
export function AttachmentsList({
    attachments,
    args,
    canWork,
}: {
    attachments: TicketAttachment[];
    args: TicketArgs;
    canWork: boolean;
}) {
    const input = useRef<HTMLInputElement>(null);

    return (
        <div className="space-y-3">
            {attachments.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No supporting files.
                </p>
            ) : (
                <ul className="divide-y rounded-lg border">
                    {attachments.map((attachment) => (
                        <li
                            key={attachment.id}
                            className="flex items-center justify-between gap-3 p-2.5 text-sm"
                            data-test="ticket-attachment"
                        >
                            <a
                                href={show.url({
                                    ...args,
                                    attachment: attachment.id,
                                })}
                                className="flex min-w-0 items-center gap-2 hover:underline"
                            >
                                {attachment.is_image ? (
                                    <Image className="size-4 shrink-0 text-muted-foreground" />
                                ) : (
                                    <FileText className="size-4 shrink-0 text-muted-foreground" />
                                )}
                                <span className="truncate">
                                    {attachment.name}
                                </span>
                            </a>
                            <span className="flex shrink-0 items-center gap-2 text-xs text-muted-foreground">
                                {formatBytes(attachment.size)}
                                {attachment.uploaded_by
                                    ? ` · ${attachment.uploaded_by}`
                                    : ''}
                                {canWork ? (
                                    <Form
                                        {...destroy.form({
                                            ...args,
                                            attachment: attachment.id,
                                        })}
                                        options={{ preserveScroll: true }}
                                        onBefore={() =>
                                            window.confirm(
                                                `Remove ${attachment.name}?`,
                                            )
                                        }
                                    >
                                        {({ processing }) => (
                                            <Button
                                                type="submit"
                                                variant="ghost"
                                                size="sm"
                                                className="h-7 px-2"
                                                disabled={processing}
                                                aria-label={`Remove ${attachment.name}`}
                                                title="Remove"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        )}
                                    </Form>
                                ) : null}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {canWork ? (
                <Form
                    {...store.form(args)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="space-y-1"
                >
                    {({ errors, processing, submit }) => (
                        <>
                            <input
                                ref={input}
                                type="file"
                                name="attachments[]"
                                multiple
                                accept={ATTACHMENT_ACCEPT}
                                className="hidden"
                                onChange={(event) => {
                                    if (event.target.files?.length) {
                                        submit();
                                    }
                                }}
                                data-test="ticket-attachments-add"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={processing}
                                onClick={() => input.current?.click()}
                            >
                                {processing ? (
                                    <Upload className="animate-pulse" />
                                ) : (
                                    <Paperclip />
                                )}
                                {processing ? 'Uploading…' : 'Add files'}
                            </Button>
                            <p className="text-xs text-muted-foreground">
                                {HELP}
                            </p>
                            <InputError message={attachmentError(errors)} />
                        </>
                    )}
                </Form>
            ) : null}
        </div>
    );
}
