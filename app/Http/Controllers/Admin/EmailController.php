<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Throwable;

/**
 * Admin → Emails: whether email can go out (configuration present, never its values), the queue, failed emails
 * (with retry) and what happened to recent customer emails. Nothing here claims delivery to an inbox: "sent" means
 * the mailer accepted it.
 */
class EmailController extends Controller
{
    /** A mail job waiting longer than this suggests that no queue worker is running. */
    public const STALE_MINUTES = 5;

    public const TYPE_LABELS = [
        'AccountApplicationReceived' => 'Application received',
        'AccountApproved' => 'Account approved',
        'OrderReceived' => 'Order received',
        'ResetPassword' => 'Password reset link',
        'WooLoginDetails' => 'Login details (WooCommerce account)',
    ];

    public function index(Request $request)
    {
        $data = $request->validate(['status' => ['nullable', 'in:queued,sent,failed,skipped']]);

        $deliveries = EmailDelivery::query()->with('user:id,name')
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest('id')->paginate(25)->withQueryString();
        $deliveries->getCollection()->transform(fn (EmailDelivery $d) => [
            'id' => $d->id,
            'type' => self::TYPE_LABELS[$d->type] ?? $d->type,
            'user' => $d->user ? ['id' => $d->user->id, 'name' => $d->user->name] : null,
            'order_id' => $d->order_id,
            'status' => $d->status,
            'mailer' => $d->mailer,
            'error' => $d->error,
            'created_at' => $d->created_at?->toIso8601String(),
            'sent_at' => $d->sent_at?->toIso8601String(),
            'failed_at' => $d->failed_at?->toIso8601String(),
        ]);

        return Inertia::render('admin/emails/index', [
            'config' => $this->configStatus(),
            'queue' => $this->queueStatus(),
            'counts' => EmailDelivery::where('created_at', '>=', now()->subDays(30))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'failedJobs' => $this->failedMailJobs(),
            'deliveries' => $this->paginatedData($deliveries),
            'filters' => array_filter(['status' => $data['status'] ?? null]),
        ]);
    }

    /** Puts one failed email job (or all of them) back on the queue. */
    public function retry(Request $request): RedirectResponse
    {
        $data = $request->validate(['uuid' => ['nullable', 'uuid']]);
        $jobs = DB::table('failed_jobs')->where('payload', 'like', '%SendQueuedNotifications%')
            ->when($data['uuid'] ?? null, fn ($q, $uuid) => $q->where('uuid', $uuid))
            ->get(['uuid', 'payload']);

        if ($jobs->isEmpty()) {
            return back()->with('error', 'There is no failed email to retry.');
        }

        try {
            Artisan::call('queue:retry', ['id' => $jobs->pluck('uuid')->all()]);
        } catch (Throwable $e) {
            Log::error('Failed emails could not be retried', ['error' => EmailDelivery::safeError($e)]);

            return back()->with('error', 'The emails could not be put back on the queue. See the application log.');
        }

        // Their rows go back to "queued" until the worker sends them (or they fail again).
        $ids = $jobs->flatMap(fn ($job) => $this->notificationIds($job->payload))->unique()->all();
        EmailDelivery::whereIn('notification_id', $ids)->where('status', EmailDelivery::FAILED)
            ->update(['status' => EmailDelivery::QUEUED, 'queued_at' => now(), 'failed_at' => null]);
        Log::info('emails.retried', ['admin' => $request->user()->id, 'jobs' => $jobs->count()]);

        $n = $jobs->count();

        return back()->with('success', $n === 1 ? 'The email is back on the queue.' : "$n emails are back on the queue.");
    }

    /** Present or not; no value is ever sent to the browser. */
    private function configStatus(): array
    {
        $mailer = (string) config('mail.default');
        $smtp = (array) config('mail.mailers.smtp');
        $from = (string) config('mail.from.address');

        return [
            'mailer' => $mailer,
            'delivers' => ! in_array($mailer, ['log', 'array'], true),
            'smtp' => [
                'host' => filled($smtp['host'] ?? null) && ! in_array($smtp['host'], ['127.0.0.1', 'localhost'], true),
                'username' => filled($smtp['username'] ?? null),
                'password' => filled($smtp['password'] ?? null),
            ],
            'from_address' => $from !== '' && $from !== 'hello@example.com' ? $from : null,
            'from_name' => (string) config('mail.from.name'),
            'frontend_url' => (string) config('app.frontend_url') ?: null,
        ];
    }

    private function queueStatus(): array
    {
        $connection = (string) config('queue.default');
        if ($connection !== 'database') {
            return ['connection' => $connection, 'measurable' => false];
        }

        $mail = DB::table('jobs')->where('payload', 'like', '%SendQueuedNotifications%');
        $oldest = (clone $mail)->min('created_at');
        $waitingMinutes = $oldest ? (int) floor((time() - (int) $oldest) / 60) : null;

        return [
            'connection' => $connection,
            'measurable' => true,
            'waiting' => (clone $mail)->count(),
            'oldest_minutes' => $waitingMinutes,
            'stale' => $waitingMinutes !== null && $waitingMinutes >= self::STALE_MINUTES,
            'stale_after_minutes' => self::STALE_MINUTES,
        ];
    }

    private function failedMailJobs(): array
    {
        return DB::table('failed_jobs')->where('payload', 'like', '%SendQueuedNotifications%')
            ->orderByDesc('failed_at')->limit(50)->get(['uuid', 'payload', 'exception', 'failed_at'])
            ->map(function ($job) {
                $name = json_decode($job->payload, true)['displayName'] ?? '';
                $type = class_basename((string) $name);

                return [
                    'uuid' => $job->uuid,
                    'type' => self::TYPE_LABELS[$type] ?? ($type ?: 'Email'),
                    'failed_at' => $job->failed_at,
                    'error' => EmailDelivery::safeError(strtok((string) $job->exception, "\n") ?: ''),
                ];
            })->all();
    }

    /** The notification ids inside a queued notification's serialized command. */
    private function notificationIds(string $payload): array
    {
        $command = (string) (json_decode($payload, true)['data']['command'] ?? '');
        preg_match_all('/"id";s:36:"([0-9a-f-]{36})"/', $command, $m);

        return $m[1] ?? [];
    }
}
