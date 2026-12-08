import { Head, router, usePage } from '@inertiajs/react';
import {
    CheckCircle2,
    CircleAlert,
    Download,
    Loader2,
    Mail,
    Search,
    Trash2,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTablePagination } from '@/components/admin/data-table';
import { PageHeader } from '@/components/admin/page-header';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import adminRoutes from '@/routes/admin';
import type { BreadcrumbItem } from '@/types';
import type { Paginated } from '@/types/admin';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Admin', href: adminRoutes.dashboard().url },
    { title: 'Newsletter', href: adminRoutes.newsletter.index().url },
];

interface Subscriber {
    id: number;
    email: string;
    subscribed_at: string;
}

interface Filters extends Record<string, string | number | undefined> {
    search?: string;
    from?: string;
    to?: string;
    from_offset?: string | number;
    to_offset?: string | number;
    per_page?: string;
}

/**
 * Minutes east of UTC at that local date and time (India +330, New York -300 or -240 in summer), so a date range
 * means whole days as this page shows them. Sent as a number, not a zone name: browsers report names such as
 * "Asia/Calcutta" that servers using the system zone data (Ubuntu) do not know.
 */
function offsetAt(date: string, time: string): number {
    return -new Date(`${date}T${time}`).getTimezoneOffset();
}

/** Today in the admin's time zone as yyyy-mm-dd, the latest date the pickers offer. */
function todayIso(): string {
    const d = new Date();

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** The filters that select rows (not paging), with empty ones left out: what the export is asked for. */
function exportQuery(filters: Filters): Record<string, string> {
    const query: Record<string, string> = {};

    for (const key of [
        'search',
        'from',
        'to',
        'from_offset',
        'to_offset',
    ] as const) {
        const value = filters[key];

        if (value) {
            query[key] = String(value);
        }
    }

    return query;
}

type ExportState =
    | { status: 'idle' }
    | { status: 'busy' }
    | { status: 'done'; text: string }
    | { status: 'error'; text: string };

const dateFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

/** Admin → Newsletter (#4): sign-ups from the storefront footer, with a CSV export of the whole list. */
export default function NewsletterIndex({
    subscribers,
    total,
    filters,
}: {
    subscribers: Paginated<Subscriber>;
    total: number;
    filters: Filters;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [search, setSearch] = useState(filters.search ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    // The dates as last chosen, read by reload(): a search reload that was already waiting must not bring back
    // dates cleared in the meantime (its render's from/to would be stale).
    const dates = useRef({ from: filters.from ?? '', to: filters.to ?? '' });
    const [today] = useState(todayIso);
    const [exporting, setExporting] = useState<ExportState>({ status: 'idle' });
    const [loading, setLoading] = useState(false);
    const [toDelete, setToDelete] = useState<Subscriber | null>(null);
    const [deleting, setDeleting] = useState(false);
    const first = useRef(true);
    // The delete button that opened the dialog, so keyboard focus can go back to it when the dialog closes.
    const opener = useRef<HTMLButtonElement | null>(null);

    /** Deletes the address chosen in the dialog; the result comes back as the page's flash message. */
    function confirmDelete() {
        if (!toDelete) {
            return;
        }

        router.delete(adminRoutes.newsletter.destroy(toDelete.id).url, {
            preserveScroll: true,
            onStart: () => setDeleting(true),
            onFinish: () => {
                setDeleting(false);
                setToDelete(null);
            },
        });
    }

    // The list follows the search box after a short pause in typing (one request per word, not per key).
    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const timer = window.setTimeout(() => reload({}), 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    /** Reloads the list with the current search plus `next`, from the first page. */
    function reload(next: Partial<Filters>) {
        const query: Filters = {
            ...filters,
            search: search.trim() || undefined,
            from: dates.current.from || undefined,
            to: dates.current.to || undefined,
            ...next,
            page: 1,
        };
        query.from_offset = query.from
            ? offsetAt(String(query.from), '00:00:00')
            : undefined;
        query.to_offset = query.to
            ? offsetAt(String(query.to), '23:59:59')
            : undefined;
        router.get(adminRoutes.newsletter.index().url, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }

    function clearDates() {
        dates.current = { from: '', to: '' };
        setFrom('');
        setTo('');
        reload({ from: undefined, to: undefined });
    }

    const filtered = Boolean(filters.search || filters.from || filters.to);
    // What the export contains: the rows the filters select, or everything.
    const exportCount = filtered ? subscribers.meta.total : total;

    /** Downloads the CSV of what the filters select (all of it, not just this page) and says how it went. */
    async function exportCsv() {
        setExporting({ status: 'busy' });

        try {
            const response = await fetch(
                adminRoutes.newsletter.export({ query: exportQuery(filters) })
                    .url,
                {
                    credentials: 'same-origin',
                    headers: { Accept: 'text/csv' },
                },
            );

            if (!response.ok) {
                throw new Error(
                    response.status === 429
                        ? 'Too many exports in a row. Please wait a minute and try again.'
                        : response.status === 422
                          ? await response.text()
                          : `The export failed (error ${response.status}). Please try again.`,
                );
            }

            const blob = await response.blob();
            const name =
                /filename="?([^";]+)"?/.exec(
                    response.headers.get('content-disposition') ?? '',
                )?.[1] ?? 'newsletter-subscribers.csv';
            const url = URL.createObjectURL(blob);
            const link = Object.assign(document.createElement('a'), {
                href: url,
                download: name,
            });
            document.body.append(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
            setExporting({
                status: 'done',
                text: `Exported ${exportCount.toLocaleString()} subscriber${exportCount === 1 ? '' : 's'}${filtered ? ' (filtered)' : ''} to ${name}.`,
            });
        } catch (error) {
            const text =
                error instanceof TypeError
                    ? "The export couldn't reach the server. Check your connection and try again."
                    : (error as Error).message;
            setExporting({ status: 'error', text });
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Newsletter — Admin" />
            <div className="flex flex-col gap-6 p-4 sm:p-6">
                <PageHeader
                    title="Newsletter subscribers"
                    description={
                        filtered
                            ? `${subscribers.meta.total.toLocaleString()} of ${total.toLocaleString()} subscribers match the filters. Nothing is sent to them automatically.`
                            : `${total.toLocaleString()} subscriber${total === 1 ? '' : 's'} from the storefront sign-up form. Nothing is sent to them automatically.`
                    }
                    action={
                        <Button
                            onClick={exportCsv}
                            disabled={
                                exporting.status === 'busy' || exportCount === 0
                            }
                            aria-describedby="export-status"
                        >
                            {exporting.status === 'busy' ? (
                                <Loader2
                                    className="h-4 w-4 animate-spin"
                                    aria-hidden="true"
                                />
                            ) : (
                                <Download
                                    className="h-4 w-4"
                                    aria-hidden="true"
                                />
                            )}
                            {exporting.status === 'busy'
                                ? 'Exporting…'
                                : filtered
                                  ? `Export ${exportCount.toLocaleString()} as CSV`
                                  : 'Export all as CSV'}
                        </Button>
                    }
                />

                <div id="export-status" aria-live="polite">
                    {exporting.status === 'done' && (
                        <p
                            role="status"
                            className="flex items-start gap-2 rounded-lg border border-emerald-500/25 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-700 dark:text-emerald-300"
                        >
                            <CheckCircle2
                                className="mt-0.5 h-4 w-4 shrink-0"
                                aria-hidden="true"
                            />
                            {exporting.text}
                        </p>
                    )}
                    {exporting.status === 'error' && (
                        <p
                            role="alert"
                            className="flex items-start gap-2 rounded-lg border border-red-500/25 bg-red-500/10 px-4 py-3 text-sm text-red-700 dark:text-red-300"
                        >
                            <CircleAlert
                                className="mt-0.5 h-4 w-4 shrink-0"
                                aria-hidden="true"
                            />
                            {exporting.text}
                        </p>
                    )}
                </div>

                <div className="flex flex-col gap-3 lg:flex-row lg:items-end">
                    <div className="relative w-full lg:max-w-sm">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <Input
                            type="search"
                            aria-label="Search subscribers by email"
                            placeholder="Search by email…"
                            className="h-9 pl-9"
                            value={search}
                            maxLength={254}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                        {loading && (
                            <Loader2
                                className="absolute top-1/2 right-3 h-4 w-4 -translate-y-1/2 animate-spin text-muted-foreground"
                                aria-label="Loading"
                            />
                        )}
                    </div>

                    {/* Signed up between two dates (both included), in the admin's time zone. The export follows it. */}
                    <fieldset className="flex flex-wrap items-end gap-2">
                        <legend className="sr-only">Signed up between</legend>
                        <div className="grid min-w-36 flex-1 gap-1 sm:flex-none">
                            <Label
                                htmlFor="newsletter-from"
                                className="text-xs text-muted-foreground"
                            >
                                From
                            </Label>
                            <Input
                                id="newsletter-from"
                                type="date"
                                className="h-9"
                                value={from}
                                max={to || today}
                                aria-invalid={errors.from ? true : undefined}
                                onChange={(e) => {
                                    dates.current.from = e.target.value;
                                    setFrom(e.target.value);
                                    reload({
                                        from: e.target.value || undefined,
                                    });
                                }}
                            />
                        </div>
                        <div className="grid min-w-36 flex-1 gap-1 sm:flex-none">
                            <Label
                                htmlFor="newsletter-to"
                                className="text-xs text-muted-foreground"
                            >
                                To
                            </Label>
                            <Input
                                id="newsletter-to"
                                type="date"
                                className="h-9"
                                value={to}
                                min={from || undefined}
                                max={today}
                                aria-invalid={errors.to ? true : undefined}
                                onChange={(e) => {
                                    dates.current.to = e.target.value;
                                    setTo(e.target.value);
                                    reload({ to: e.target.value || undefined });
                                }}
                            />
                        </div>
                        {(from || to) && (
                            <Button
                                variant="ghost"
                                size="sm"
                                className="h-9"
                                onClick={clearDates}
                            >
                                Clear dates
                            </Button>
                        )}
                    </fieldset>
                </div>

                {(errors.from ||
                    errors.to ||
                    errors.from_offset ||
                    errors.to_offset) && (
                    <p
                        role="alert"
                        className="text-sm text-red-700 dark:text-red-300"
                    >
                        {errors.from ??
                            errors.to ??
                            errors.from_offset ??
                            errors.to_offset}
                    </p>
                )}

                <div
                    className="overflow-x-auto rounded-lg border bg-card"
                    aria-busy={loading}
                >
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Email</TableHead>
                                <TableHead className="hidden w-56 whitespace-nowrap sm:table-cell">
                                    Subscribed
                                </TableHead>
                                <TableHead className="w-14">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {subscribers.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={3}
                                        className="py-12 text-center"
                                    >
                                        <Mail
                                            className="mx-auto mb-2 h-6 w-6 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                        <p className="font-medium">
                                            {filtered
                                                ? 'No subscriber matches these filters.'
                                                : 'No subscribers yet.'}
                                        </p>
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {filtered
                                                ? 'Try part of the address, such as the domain, or a wider date range.'
                                                : 'Addresses entered in the storefront footer appear here.'}
                                        </p>
                                    </TableCell>
                                </TableRow>
                            )}
                            {subscribers.data.map((s) => (
                                <TableRow key={s.id}>
                                    <TableCell className="font-medium break-all">
                                        {s.email}
                                        {/* Phones: the date goes under the address so the address keeps the width. */}
                                        <time
                                            dateTime={s.subscribed_at}
                                            className="mt-0.5 block text-xs font-normal text-muted-foreground sm:hidden"
                                        >
                                            Subscribed{' '}
                                            {dateFormat.format(
                                                new Date(s.subscribed_at),
                                            )}
                                        </time>
                                    </TableCell>
                                    <TableCell className="hidden whitespace-nowrap text-muted-foreground sm:table-cell">
                                        <time dateTime={s.subscribed_at}>
                                            {dateFormat.format(
                                                new Date(s.subscribed_at),
                                            )}
                                        </time>
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="h-9 w-9 text-muted-foreground hover:bg-red-500/10 hover:text-red-700 dark:hover:text-red-300"
                                            aria-label={`Delete ${s.email}`}
                                            title="Delete"
                                            data-delete-subscriber={s.id}
                                            onClick={(e) => {
                                                opener.current =
                                                    e.currentTarget;
                                                setToDelete(s);
                                            }}
                                        >
                                            <Trash2
                                                className="h-4 w-4"
                                                aria-hidden="true"
                                            />
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                {subscribers.meta.last_page > 1 && (
                    <DataTablePagination
                        meta={subscribers.meta}
                        filters={filters}
                        routeUrl={adminRoutes.newsletter.index().url}
                    />
                )}
            </div>

            <Dialog
                open={toDelete !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setToDelete(null);
                    }
                }}
            >
                <DialogContent
                    onCloseAutoFocus={(e) => {
                        // After a delete the button is gone; otherwise focus returns to it.
                        if (opener.current?.isConnected) {
                            e.preventDefault();
                            opener.current.focus();
                        }
                    }}
                >
                    <DialogTitle>Delete this subscriber?</DialogTitle>
                    <DialogDescription asChild>
                        <div className="space-y-2">
                            <p className="font-medium break-all text-foreground">
                                {toDelete?.email}
                            </p>
                            <p>
                                The address is removed from the list and from
                                future exports. This cannot be undone. The
                                person can still sign up again from the
                                storefront.
                            </p>
                        </div>
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="secondary" disabled={deleting}>
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            onClick={confirmDelete}
                            disabled={deleting}
                            data-confirm-delete
                        >
                            {deleting && (
                                <Loader2
                                    className="h-4 w-4 animate-spin"
                                    aria-hidden="true"
                                />
                            )}
                            {deleting ? 'Deleting…' : 'Delete'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
