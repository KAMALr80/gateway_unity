import { Head, Link, router } from '@inertiajs/react';
import {
    CircleAlert,
    Clock,
    Loader2,
    MailWarning,
    RotateCw,
    Send,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import { DataTablePagination } from '@/components/admin/data-table';
import { PageHeader } from '@/components/admin/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    { title: 'Emails', href: adminRoutes.emails.index().url },
];

type Status = 'queued' | 'sent' | 'failed' | 'skipped';

interface Delivery {
    id: number;
    type: string;
    user: { id: number; name: string } | null;
    order_id: number | null;
    status: Status;
    mailer: string | null;
    error: string | null;
    created_at: string;
    sent_at: string | null;
    failed_at: string | null;
}

interface Props {
    config: {
        mailer: string;
        delivers: boolean;
        smtp: { host: boolean; username: boolean; password: boolean };
        from_address: string | null;
        from_name: string;
        frontend_url: string | null;
    };
    queue:
        | { connection: string; measurable: false }
        | {
              connection: string;
              measurable: true;
              waiting: number;
              oldest_minutes: number | null;
              stale: boolean;
              stale_after_minutes: number;
          };
    counts: Partial<Record<Status, number>>;
    failedJobs: {
        uuid: string;
        type: string;
        failed_at: string;
        error: string;
    }[];
    deliveries: Paginated<Delivery>;
    filters: { status?: Status };
}

const dateFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});
const when = (value: string | null) =>
    value ? dateFormat.format(new Date(value)) : '—';

const STATUS_STYLE: Record<Status, string> = {
    queued: 'border-amber-500/30 bg-amber-500/10 text-amber-800 dark:text-amber-300',
    sent: 'border-sky-500/30 bg-sky-500/10 text-sky-800 dark:text-sky-300',
    failed: 'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300',
    skipped:
        'border-zinc-500/30 bg-zinc-500/10 text-zinc-700 dark:text-zinc-300',
};

function statusLabel(d: Pick<Delivery, 'status' | 'mailer'>): string {
    if (d.status === 'sent') {
        return d.mailer === 'log' || d.mailer === 'array'
            ? 'Written to log'
            : 'Sent';
    }

    return { queued: 'Queued', failed: 'Failed', skipped: 'Skipped' }[d.status];
}

function Check({ ok, label }: { ok: boolean; label: string }) {
    return (
        <li className="flex items-center justify-between gap-3 py-1.5">
            <span>{label}</span>
            <span
                className={
                    ok
                        ? 'text-foreground'
                        : 'font-medium text-red-700 dark:text-red-300'
                }
            >
                {ok ? 'Set' : 'Missing'}
            </span>
        </li>
    );
}

/** Admin → Emails: can email go out, is the queue moving, and what happened to recent customer emails. */
export default function EmailsIndex({
    config,
    queue,
    counts,
    failedJobs,
    deliveries,
    filters,
}: Props) {
    const [retrying, setRetrying] = useState<string | null>(null);
    const smtpComplete =
        config.smtp.host && config.smtp.username && config.smtp.password;

    function retry(uuid?: string) {
        setRetrying(uuid ?? 'all');
        router.post(adminRoutes.emails.retry().url, uuid ? { uuid } : {}, {
            preserveScroll: true,
            onFinish: () => setRetrying(null),
        });
    }

    function filterBy(status?: Status) {
        router.get(adminRoutes.emails.index().url, status ? { status } : {}, {
            preserveScroll: true,
            preserveState: true,
        });
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Emails — Admin" />
            <div className="flex flex-col gap-6 p-4 sm:p-6">
                <PageHeader
                    title="Emails"
                    description="Customer emails: application received, account approved, password reset and order received. “Sent” means the mail server accepted the email; it does not confirm that it reached the inbox."
                />

                <div className="grid gap-4 lg:grid-cols-2">
                    <section
                        className="rounded-xl border bg-card p-5"
                        aria-labelledby="mail-config"
                    >
                        <h2
                            id="mail-config"
                            className="mb-1 flex items-center gap-2 font-semibold"
                        >
                            <Send className="h-4 w-4" aria-hidden="true" />{' '}
                            Sending
                        </h2>
                        {!config.delivers ? (
                            <p className="mb-3 flex items-start gap-2 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-800 dark:text-amber-300">
                                <TriangleAlert
                                    className="mt-0.5 h-4 w-4 shrink-0"
                                    aria-hidden="true"
                                />
                                Emails are not delivered: the “{config.mailer}”
                                mailer only writes them to the application log.
                                Production needs MAIL_MAILER=smtp with the SMTP
                                settings.
                            </p>
                        ) : (
                            <p className="mb-3 text-sm text-muted-foreground">
                                Mailer “{config.mailer}”
                                {config.mailer === 'smtp' &&
                                    (smtpComplete
                                        ? ': SMTP settings are present. Delivery is not tested from here.'
                                        : ': some SMTP settings are missing.')}
                            </p>
                        )}
                        <ul className="divide-y text-sm">
                            {config.mailer === 'smtp' && (
                                <>
                                    <Check
                                        ok={config.smtp.host}
                                        label="SMTP host"
                                    />
                                    <Check
                                        ok={config.smtp.username}
                                        label="SMTP username"
                                    />
                                    <Check
                                        ok={config.smtp.password}
                                        label="SMTP password"
                                    />
                                </>
                            )}
                            <li className="flex items-center justify-between gap-3 py-1.5">
                                <span>Sender</span>
                                <span
                                    className={`min-w-0 truncate ${config.from_address ? '' : 'font-medium text-red-700 dark:text-red-300'}`}
                                >
                                    {config.from_address
                                        ? `${config.from_name} <${config.from_address}>`
                                        : 'Missing (MAIL_FROM_ADDRESS)'}
                                </span>
                            </li>
                            <li className="flex items-center justify-between gap-3 py-1.5">
                                <span>Storefront links</span>
                                <span
                                    className={`min-w-0 truncate ${config.frontend_url ? '' : 'font-medium text-red-700 dark:text-red-300'}`}
                                >
                                    {config.frontend_url ??
                                        'Missing (FRONTEND_URL)'}
                                </span>
                            </li>
                        </ul>
                    </section>

                    <section
                        className="rounded-xl border bg-card p-5"
                        aria-labelledby="mail-queue"
                    >
                        <h2
                            id="mail-queue"
                            className="mb-1 flex items-center gap-2 font-semibold"
                        >
                            <Clock className="h-4 w-4" aria-hidden="true" />{' '}
                            Queue
                        </h2>
                        {!queue.measurable ? (
                            <p className="text-sm text-muted-foreground">
                                Queue “{queue.connection}”: waiting emails
                                cannot be counted from here.
                            </p>
                        ) : (
                            <>
                                <p className="mb-3 text-sm text-muted-foreground">
                                    Emails wait in the “{queue.connection}”
                                    queue until a worker (php artisan
                                    queue:work) sends them. Whether a worker is
                                    running cannot be seen directly; a long wait
                                    is the sign.
                                </p>
                                {queue.stale ? (
                                    <p
                                        role="alert"
                                        className="mb-3 flex items-start gap-2 rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-700 dark:text-red-300"
                                    >
                                        <CircleAlert
                                            className="mt-0.5 h-4 w-4 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {queue.waiting} email
                                        {queue.waiting === 1
                                            ? ' has'
                                            : 's have'}{' '}
                                        been waiting {queue.oldest_minutes}{' '}
                                        minutes. The queue worker is probably
                                        not running.
                                    </p>
                                ) : null}
                                <ul className="divide-y text-sm">
                                    <li className="flex justify-between gap-3 py-1.5">
                                        <span>Waiting to be sent</span>
                                        <span>{queue.waiting}</span>
                                    </li>
                                    <li className="flex justify-between gap-3 py-1.5">
                                        <span>Oldest waiting</span>
                                        <span>
                                            {queue.oldest_minutes === null
                                                ? '—'
                                                : `${queue.oldest_minutes} min`}
                                        </span>
                                    </li>
                                </ul>
                            </>
                        )}
                        <ul
                            className="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4"
                            aria-label="Customer emails in the last 30 days"
                        >
                            {(
                                [
                                    'sent',
                                    'queued',
                                    'failed',
                                    'skipped',
                                ] as Status[]
                            ).map((s) => (
                                <li
                                    key={s}
                                    className={`rounded-lg border px-3 py-2 ${STATUS_STYLE[s]}`}
                                >
                                    <span className="block text-lg font-semibold tabular-nums">
                                        {counts[s] ?? 0}
                                    </span>
                                    <span className="text-xs">
                                        {statusLabel({
                                            status: s,
                                            mailer: config.mailer,
                                        })}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Last 30 days.
                        </p>
                    </section>
                </div>

                <section
                    className="rounded-xl border bg-card p-5"
                    aria-labelledby="failed-emails"
                >
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <h2
                            id="failed-emails"
                            className="flex items-center gap-2 font-semibold"
                        >
                            <MailWarning
                                className="h-4 w-4"
                                aria-hidden="true"
                            />{' '}
                            Failed emails ({failedJobs.length})
                        </h2>
                        {failedJobs.length > 1 && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => retry()}
                                disabled={retrying !== null}
                            >
                                {retrying === 'all' ? (
                                    <Loader2
                                        className="h-4 w-4 animate-spin"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <RotateCw
                                        className="h-4 w-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Retry all
                            </Button>
                        )}
                    </div>
                    {failedJobs.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No failed email is waiting for a retry.
                        </p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {failedJobs.map((job) => (
                                <li
                                    key={job.uuid}
                                    className="flex flex-col gap-2 py-3 sm:flex-row sm:items-start sm:justify-between"
                                >
                                    <div className="min-w-0">
                                        <p className="font-medium">
                                            {job.type}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            Failed {when(job.failed_at)}
                                        </p>
                                        <p className="mt-1 text-xs break-words text-red-700 dark:text-red-300">
                                            {job.error}
                                        </p>
                                    </div>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="shrink-0 self-start"
                                        onClick={() => retry(job.uuid)}
                                        disabled={retrying !== null}
                                    >
                                        {retrying === job.uuid ? (
                                            <Loader2
                                                className="h-4 w-4 animate-spin"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <RotateCw
                                                className="h-4 w-4"
                                                aria-hidden="true"
                                            />
                                        )}
                                        Retry
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section
                    aria-labelledby="recent-emails"
                    className="flex flex-col gap-3"
                >
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 id="recent-emails" className="font-semibold">
                            Recent customer emails
                        </h2>
                        <div
                            className="flex flex-wrap gap-1"
                            role="group"
                            aria-label="Filter by status"
                        >
                            {(
                                [
                                    undefined,
                                    'sent',
                                    'queued',
                                    'failed',
                                    'skipped',
                                ] as (Status | undefined)[]
                            ).map((s) => (
                                <Button
                                    key={s ?? 'all'}
                                    size="sm"
                                    variant={
                                        filters.status === s
                                            ? 'default'
                                            : 'outline'
                                    }
                                    aria-pressed={filters.status === s}
                                    onClick={() => filterBy(s)}
                                >
                                    {s
                                        ? statusLabel({
                                              status: s,
                                              mailer: config.mailer,
                                          })
                                        : 'All'}
                                </Button>
                            ))}
                        </div>
                    </div>
                    <div className="overflow-x-auto rounded-lg border bg-card">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Email</TableHead>
                                    <TableHead>Customer</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead className="whitespace-nowrap">
                                        Created
                                    </TableHead>
                                    <TableHead>Details</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {deliveries.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="py-10 text-center text-muted-foreground"
                                        >
                                            {filters.status
                                                ? 'No email with this status.'
                                                : 'No customer email has been sent yet.'}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {deliveries.data.map((d) => (
                                    <TableRow key={d.id}>
                                        <TableCell className="font-medium whitespace-nowrap">
                                            {d.type}
                                            {d.order_id && (
                                                <Link
                                                    href={
                                                        adminRoutes.orders.show(
                                                            d.order_id,
                                                        ).url
                                                    }
                                                    className="ml-1 text-xs text-muted-foreground underline underline-offset-2"
                                                >
                                                    order #{d.order_id}
                                                </Link>
                                            )}
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {d.user ? (
                                                <Link
                                                    href={
                                                        adminRoutes.users.show(
                                                            d.user.id,
                                                        ).url
                                                    }
                                                    className="underline-offset-2 hover:underline"
                                                >
                                                    {d.user.name}
                                                </Link>
                                            ) : (
                                                '—'
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant="outline"
                                                className={
                                                    STATUS_STYLE[d.status]
                                                }
                                            >
                                                {statusLabel(d)}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap text-muted-foreground">
                                            {when(d.created_at)}
                                        </TableCell>
                                        <TableCell className="min-w-64 text-xs text-muted-foreground">
                                            {d.status === 'failed' && (
                                                <span className="break-words text-red-700 dark:text-red-300">
                                                    {d.error}
                                                </span>
                                            )}
                                            {d.status === 'sent' &&
                                                `Accepted ${when(d.sent_at)}`}
                                            {d.status === 'queued' &&
                                                'Waiting for the queue worker'}
                                            {d.status === 'skipped' && d.error}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    {deliveries.meta.last_page > 1 && (
                        <DataTablePagination
                            meta={deliveries.meta}
                            filters={filters as Record<string, string>}
                            routeUrl={adminRoutes.emails.index().url}
                        />
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
