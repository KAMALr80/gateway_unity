<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscriber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin → Newsletter (#4): the sign-ups from the storefront footer, with search, a date range, delete and a CSV
 * export of exactly what the filters select (everything when there is no filter).
 */
class NewsletterController extends Controller
{
    private const FILTER_MESSAGES = [
        'from.date_format' => 'Choose a valid "From" date.',
        'to.date_format' => 'Choose a valid "To" date.',
        'to.after_or_equal' => 'The "To" date cannot be before the "From" date.',
        'tz.timezone' => 'Unknown time zone.',
    ];

    public function index(Request $request)
    {
        $data = $request->validate(self::filterRules() + [
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ], self::FILTER_MESSAGES);

        $subscribers = self::filtered($data)->orderByDesc('subscribed_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25), ['id', 'email', 'subscribed_at'])
            ->withQueryString();

        // Deleting the last row of the last page would leave an empty page: show the page before it instead.
        if ($subscribers->isEmpty() && $subscribers->currentPage() > 1 && $subscribers->lastPage() < $subscribers->currentPage()) {
            return redirect()->to($subscribers->url($subscribers->lastPage()));
        }

        return Inertia::render('admin/newsletter/index', [
            'subscribers' => $this->paginatedData($subscribers),
            'total' => NewsletterSubscriber::count(),
            'filters' => array_filter([
                'search' => $data['search'] ?? null,
                'from' => $data['from'] ?? null,
                'to' => $data['to'] ?? null,
                'tz' => $data['tz'] ?? null,
                'per_page' => $data['per_page'] ?? null,
            ]),
        ]);
    }

    /**
     * Removes one address from the list. The person can sign up again from the storefront later; this is not a
     * block list. Logged with IDs only, no address.
     */
    public function destroy(Request $request, int $subscriber): RedirectResponse
    {
        $row = NewsletterSubscriber::find($subscriber);
        if (! $row) {
            return back()->with('error', 'That subscriber was already removed.');
        }

        $row->delete();
        Log::info('newsletter.deleted', ['admin' => $request->user()->id, 'subscriber' => $row->id]);

        return back()->with('success', "{$row->email} was removed from the newsletter list.");
    }

    /**
     * The subscribers the list's filters select (all of them without a filter, never only the page on screen),
     * oldest first, streamed in chunks so a long list does not have to fit in memory. UTF-8 with a byte-order mark
     * so Excel opens it correctly; a value that Excel would read as a formula is prefixed with an apostrophe.
     */
    public function export(Request $request): StreamedResponse|Response
    {
        // Not $request->validate(): its redirect would be downloaded as the "CSV".
        $validator = Validator::make($request->query(), self::filterRules(), self::FILTER_MESSAGES);
        if ($validator->fails()) {
            return response($validator->errors()->first(), 422, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $data = $validator->validated();
        $query = self::filtered($data);

        Log::info('newsletter.exported', [
            'admin' => $request->user()->id,
            'count' => (clone $query)->count(),
            'filtered' => self::isFiltered($data),
        ]);

        $range = implode('-to-', array_filter([$data['from'] ?? null, $data['to'] ?? null]));
        $name = 'newsletter-subscribers-'.($range !== '' ? $range.'-' : '').now()->utc()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Email', 'Subscribed at (UTC)'], ',', '"', '');
            $query->select(['id', 'email', 'subscribed_at'])
                ->chunkById(1000, function ($rows) use ($out) {
                    foreach ($rows as $row) {
                        fputcsv($out, [self::csvSafe($row->email), $row->subscribed_at?->utc()->format('Y-m-d H:i:s')], ',', '"', '');
                    }
                    flush();
                });
            fclose($out);
        }, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function csvSafe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** The list's filters; the export takes the same ones, so it contains exactly what the list shows. */
    private static function filterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:254'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            // The admin's browser time zone, so "from 7 Dec" means 7 Dec as the dates on screen show it. Old names
            // count too: Chrome in India reports "Asia/Calcutta", which PHP lists only among the backward-compatible ones.
            'tz' => ['nullable', 'string', 'timezone:all_with_bc'],
        ];
    }

    /**
     * Search (case-insensitive, % and _ taken literally) and an inclusive date range. Each date is a whole day in
     * the admin's time zone (UTC without one), converted to UTC for the query.
     */
    private static function filtered(array $data): Builder
    {
        $query = NewsletterSubscriber::query();
        if ($search = trim((string) ($data['search'] ?? ''))) {
            $query->where('email', 'like', '%'.addcslashes(mb_strtolower($search), '\\%_').'%');
        }

        $tz = $data['tz'] ?? 'UTC';
        if (! empty($data['from'])) {
            $query->where('subscribed_at', '>=', Carbon::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay()->utc());
        }
        if (! empty($data['to'])) {
            $query->where('subscribed_at', '<=', Carbon::createFromFormat('Y-m-d', $data['to'], $tz)->endOfDay()->utc());
        }

        return $query;
    }

    private static function isFiltered(array $data): bool
    {
        return trim((string) ($data['search'] ?? '')) !== '' || ! empty($data['from']) || ! empty($data['to']);
    }
}
