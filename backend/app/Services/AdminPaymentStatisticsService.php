<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Http\Requests\AdminPaymentStatisticsRequest;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminPaymentStatisticsService
{
    private const EFFECTIVE_AT_SQL = 'COALESCE(payments.paid_at, payments.created_at)';

    /**
     * Build aggregated payment statistics for the admin dashboard.
     *
     * @param  array{
     *     from: Carbon,
     *     to: Carbon,
     *     period: string,
     *     event_id: int|null,
     *     timezone: string,
     *     page?: int,
     *     per_page?: int,
     *     transaction_keyword?: string,
     *     transaction_status?: string|null,
     *     transactions_page?: int,
     *     transactions_per_page?: int
     * }  $filters
     * @return array<string, mixed>
     */
    public function getStatistics(array $filters): array
    {
        $from = $filters['from'];
        $to = $filters['to'];
        $period = $filters['period'];
        $eventId = $filters['event_id'];
        $timezone = $filters['timezone'];
        if (! is_string($timezone) || ! in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException('Múi giờ không hợp lệ.');
        }
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $transactionKeyword = trim((string) ($filters['transaction_keyword'] ?? ''));
        $transactionStatus = isset($filters['transaction_status']) && is_string($filters['transaction_status']) && trim($filters['transaction_status']) !== ''
            ? trim($filters['transaction_status'])
            : null;
        $transactionsPage = max(1, (int) ($filters['transactions_page'] ?? 1));
        $transactionsPerPage = max(1, min(100, (int) ($filters['transactions_per_page'] ?? 15)));

        $utcStart = $from->copy()->startOfDay()->utc()->format('Y-m-d H:i:s');
        $utcEndExclusive = $to->copy()->startOfDay()->addDay()->utc()->format('Y-m-d H:i:s');
        $utcNow = Carbon::now('UTC')->format('Y-m-d H:i:s');

        [$statusBreakdown, $overview] = $this->aggregateOverviewAndStatus(
            $utcStart,
            $utcEndExclusive,
            $utcNow,
            $eventId
        );

        $revenueSeries = $this->aggregateRevenueSeries(
            $from,
            $to,
            $period,
            $timezone,
            $utcStart,
            $utcEndExclusive,
            $eventId
        );

        $byEvent = $this->aggregateByEvent(
            $utcStart,
            $utcEndExclusive,
            $eventId,
            $page,
            $perPage
        );

        $transactions = $this->aggregateTransactions(
            $utcStart,
            $utcEndExclusive,
            $eventId,
            $transactionKeyword,
            $transactionStatus,
            $transactionsPage,
            $transactionsPerPage
        );

        return [
            'filters' => [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'period' => $period,
                'event_id' => $eventId,
                'timezone' => $timezone,
                'page' => $page,
                'per_page' => $perPage,
                'transaction_keyword' => $transactionKeyword !== '' ? $transactionKeyword : null,
                'transaction_status' => $transactionStatus,
                'transactions_page' => $transactionsPage,
                'transactions_per_page' => $transactionsPerPage,
            ],
            'overview' => $overview,
            'revenue_series' => $revenueSeries,
            'status_breakdown' => $statusBreakdown,
            'by_event' => $byEvent['items'],
            'by_event_pagination' => $byEvent['pagination'],
            'transactions' => $transactions['items'],
            'transactions_pagination' => $transactions['pagination'],
        ];
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>}
     */
    private function aggregateOverviewAndStatus(
        string $utcStart,
        string $utcEndExclusive,
        string $utcNow,
        ?int $eventId
    ): array {
        $rows = $this->basePaymentQuery($utcStart, $utcEndExclusive, $eventId)
            ->selectRaw('payments.status as status')
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('COALESCE(SUM(payments.amount), 0) as total_amount')
            ->selectRaw(
                'COALESCE(SUM(CASE
                    WHEN payments.status = ?
                        AND bookings.status = ?
                        AND payments.expires_at IS NOT NULL
                        AND payments.expires_at > ?
                        AND bookings.expires_at > ?
                    THEN 1 ELSE 0
                END), 0) as active_pending_count',
                [
                    PaymentStatus::PENDING->value,
                    BookingStatus::PENDING_PAYMENT->value,
                    $utcNow,
                    $utcNow,
                ]
            )
            ->selectRaw(
                'COALESCE(SUM(CASE
                    WHEN payments.status = ?
                        AND bookings.status <> ?
                        AND (
                            bookings.status = ?
                            OR payments.expires_at <= ?
                            OR bookings.expires_at <= ?
                        )
                    THEN 1 ELSE 0
                END), 0) as expired_pending_count',
                [
                    PaymentStatus::PENDING->value,
                    BookingStatus::CANCELLED->value,
                    BookingStatus::EXPIRED->value,
                    $utcNow,
                    $utcNow,
                ]
            )
            ->selectRaw(
                'COALESCE(SUM(CASE
                    WHEN payments.status = ? AND bookings.status = ?
                    THEN 1 ELSE 0
                END), 0) as cancelled_pending_count',
                [
                    PaymentStatus::PENDING->value,
                    BookingStatus::CANCELLED->value,
                ]
            )
            ->groupBy('payments.status')
            ->get()
            ->keyBy('status');

        $totalAttempts = 0;
        foreach ($rows as $row) {
            $totalAttempts += (int) $row->total_count;
        }

        $statusBreakdown = [];
        foreach (PaymentStatus::cases() as $statusCase) {
            $row = $rows->get($statusCase->value);
            $count = $row !== null ? (int) $row->total_count : 0;
            $amountCents = $row !== null ? $this->decimalToCents((string) $row->total_amount) : 0;

            $statusBreakdown[] = [
                'status' => $statusCase->value,
                'count' => $count,
                'total_amount' => $this->centsToDecimal($amountCents),
                'percentage' => $totalAttempts > 0 ? round(($count / $totalAttempts) * 100, 2) : 0.0,
            ];
        }

        $succeededRow = $rows->get(PaymentStatus::SUCCEEDED->value);
        $pendingRow = $rows->get(PaymentStatus::PENDING->value);
        $failedRow = $rows->get(PaymentStatus::FAILED->value);
        $refundedRow = $rows->get(PaymentStatus::REFUNDED->value);

        $totalRevenueCents = $succeededRow !== null
            ? $this->decimalToCents((string) $succeededRow->total_amount)
            : 0;
        $successfulPayments = $succeededRow !== null
            ? (int) $succeededRow->total_count
            : 0;
        $pendingPayments = $pendingRow !== null ? (int) $pendingRow->total_count : 0;
        $activePendingPayments = $pendingRow !== null
            ? (int) $pendingRow->active_pending_count
            : 0;
        $expiredPendingPayments = $pendingRow !== null
            ? (int) $pendingRow->expired_pending_count
            : 0;
        $cancelledPendingPayments = $pendingRow !== null
            ? (int) $pendingRow->cancelled_pending_count
            : 0;
        $failedPayments = $failedRow !== null ? (int) $failedRow->total_count : 0;
        $refundedAmountCents = $refundedRow !== null
            ? $this->decimalToCents((string) $refundedRow->total_amount)
            : 0;

        $averagePaymentCents = $successfulPayments > 0
            ? (int) round($totalRevenueCents / $successfulPayments)
            : 0;

        $overview = [
            'total_revenue' => $this->centsToDecimal($totalRevenueCents),
            'successful_payments' => $successfulPayments,
            'pending_payments' => $pendingPayments,
            'active_pending_payments' => $activePendingPayments,
            'expired_pending_payments' => $expiredPendingPayments,
            'cancelled_pending_payments' => $cancelledPendingPayments,
            'failed_payments' => $failedPayments,
            'refunded_amount' => $this->centsToDecimal($refundedAmountCents),
            'average_payment' => $this->centsToDecimal($averagePaymentCents),
        ];

        return [$statusBreakdown, $overview];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function aggregateRevenueSeries(
        Carbon $from,
        Carbon $to,
        string $period,
        string $timezone,
        string $utcStart,
        string $utcEndExclusive,
        ?int $eventId
    ): array {
        [$bucketExpr, $bucketBindings] = $this->bucketSqlExpression($period, $from->format('P'));

        $aggregated = $this->basePaymentQuery($utcStart, $utcEndExclusive, $eventId)
            ->where('payments.status', PaymentStatus::SUCCEEDED->value)
            ->selectRaw("{$bucketExpr} as bucket", $bucketBindings)
            ->selectRaw('COALESCE(SUM(payments.amount), 0) as total_revenue')
            ->selectRaw('COUNT(DISTINCT bookings.id) as successful_payments')
            ->groupBy('bucket')
            ->get()
            ->keyBy('bucket');

        $buckets = $this->buildContinuousBuckets($from, $to, $period, $timezone);
        $series = [];

        foreach ($buckets as $bucket) {
            $row = $aggregated->get($bucket['bucket']);
            $revenueCents = $row !== null ? $this->decimalToCents((string) $row->total_revenue) : 0;
            $count = $row !== null ? (int) $row->successful_payments : 0;

            $series[] = [
                'bucket' => $bucket['bucket'],
                'label' => $bucket['label'],
                'total_revenue' => $this->centsToDecimal($revenueCents),
                'successful_payments' => $count,
            ];
        }

        return $series;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int|null>}
     */
    private function aggregateByEvent(
        string $utcStart,
        string $utcEndExclusive,
        ?int $eventId,
        int $page,
        int $perPage
    ): array {
        $paginator = $this->basePaymentQuery($utcStart, $utcEndExclusive, $eventId)
            ->join('events', 'events.id', '=', 'bookings.event_id')
            ->where('payments.status', PaymentStatus::SUCCEEDED->value)
            ->groupBy('events.id', 'events.name')
            ->selectRaw('events.id as event_id')
            ->selectRaw('events.name as event_name')
            ->selectRaw('COUNT(DISTINCT bookings.id) as successful_payments')
            ->selectRaw('COALESCE(SUM(payments.amount), 0) as total_revenue')
            ->orderByDesc('total_revenue')
            ->orderByDesc('successful_payments')
            ->orderBy('events.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (object $row): array {
            $count = (int) $row->successful_payments;
            $revenueCents = $this->decimalToCents((string) $row->total_revenue);
            $averageCents = $count > 0 ? (int) round($revenueCents / $count) : 0;

            return [
                'event_id' => (int) $row->event_id,
                'event_name' => (string) $row->event_name,
                'successful_payments' => $count,
                'total_revenue' => $this->centsToDecimal($revenueCents),
                'average_payment' => $this->centsToDecimal($averageCents),
            ];
        })->values()->all();

        return [
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    /**
     * Paginated payment transactions across all statuses, including SUCCEEDED payments whose bookings are in PAYMENT_REVIEW.
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int|null>}
     */
    private function aggregateTransactions(
        string $utcStart,
        string $utcEndExclusive,
        ?int $eventId,
        string $keyword,
        ?string $status,
        int $page,
        int $perPage
    ): array {
        $paginator = $this->basePaymentQuery($utcStart, $utcEndExclusive, $eventId)
            ->join('users', 'users.id', '=', 'bookings.user_id')
            ->join('events', 'events.id', '=', 'bookings.event_id')
            ->when(
                $status !== null,
                fn (Builder $query) => $query->where('payments.status', $status)
            )
            ->when($keyword !== '', function (Builder $query) use ($keyword): void {
                $like = "%{$keyword}%";

                $query->where(function (Builder $searchQuery) use ($like): void {
                    $searchQuery->where('payments.transaction_code', 'like', $like)
                        ->orWhere('payments.provider_transaction_id', 'like', $like)
                        ->orWhere('bookings.code', 'like', $like)
                        ->orWhere('users.name', 'like', $like)
                        ->orWhere('users.email', 'like', $like)
                        ->orWhere('events.name', 'like', $like);
                });
            })
            ->select([
                'payments.id as id',
                'payments.transaction_code as transaction_code',
                'payments.provider_transaction_id as provider_transaction_id',
                'payments.provider as provider',
                'payments.amount as amount',
                'payments.status as status',
                'payments.created_at as created_at',
                'payments.paid_at as paid_at',
                'bookings.id as booking_id',
                'bookings.code as booking_code',
                'bookings.status as booking_status',
                'users.id as customer_id',
                'users.name as customer_name',
                'users.email as customer_email',
                'events.id as event_id',
                'events.name as event_name',
            ])
            ->orderByRaw(self::EFFECTIVE_AT_SQL.' DESC')
            ->orderByDesc('payments.created_at')
            ->orderByDesc('payments.id')
            ->paginate($perPage, ['*'], 'transactions_page', $page);

        $items = $paginator->getCollection()->map(function (object $row): array {
            return [
                'id' => (int) $row->id,
                'transaction_code' => (string) $row->transaction_code,
                'provider_transaction_id' => $row->provider_transaction_id !== null && $row->provider_transaction_id !== ''
                    ? (string) $row->provider_transaction_id
                    : null,
                'provider' => (string) $row->provider,
                'amount' => $this->centsToDecimal($this->decimalToCents((string) $row->amount)),
                'status' => (string) $row->status,
                'created_at' => $this->formatUtcTimestamp($row->created_at),
                'paid_at' => $this->formatUtcTimestamp($row->paid_at),
                'booking' => [
                    'id' => (int) $row->booking_id,
                    'code' => (string) $row->booking_code,
                    'status' => (string) $row->booking_status,
                ],
                'customer' => [
                    'id' => (int) $row->customer_id,
                    'name' => (string) $row->customer_name,
                    'email' => (string) $row->customer_email,
                ],
                'event' => [
                    'id' => (int) $row->event_id,
                    'name' => (string) $row->event_name,
                ],
            ];
        })->values()->all();

        return [
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    private function basePaymentQuery(
        string $utcStart,
        string $utcEndExclusive,
        ?int $eventId
    ): Builder {
        return DB::table('payments')
            ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
            ->whereRaw(
                self::EFFECTIVE_AT_SQL.' >= ? AND '.self::EFFECTIVE_AT_SQL.' < ?',
                [$utcStart, $utcEndExclusive]
            )
            ->when(
                $eventId !== null,
                fn (Builder $query) => $query->where('bookings.event_id', $eventId)
            );
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function bucketSqlExpression(string $period, string $offset): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $modifier = $this->sqliteOffsetModifier($offset);
            $shifted = 'datetime('.self::EFFECTIVE_AT_SQL.", '{$modifier}')";

            return match ($period) {
                AdminPaymentStatisticsRequest::PERIOD_WEEK => ["strftime('%Y-W%W', {$shifted})", []],
                AdminPaymentStatisticsRequest::PERIOD_MONTH => ["strftime('%Y-%m', {$shifted})", []],
                AdminPaymentStatisticsRequest::PERIOD_YEAR => ["strftime('%Y', {$shifted})", []],
                default => ["strftime('%Y-%m-%d', {$shifted})", []],
            };
        }

        // Using numeric +/-HH:MM offset ensures CONVERT_TZ works without MySQL timezone tables.
        $shifted = 'CONVERT_TZ('.self::EFFECTIVE_AT_SQL.", '+00:00', ?)";

        return match ($period) {
            AdminPaymentStatisticsRequest::PERIOD_WEEK => ["DATE_FORMAT({$shifted}, '%x-W%v')", [$offset]],
            AdminPaymentStatisticsRequest::PERIOD_MONTH => ["DATE_FORMAT({$shifted}, '%Y-%m')", [$offset]],
            AdminPaymentStatisticsRequest::PERIOD_YEAR => ["DATE_FORMAT({$shifted}, '%Y')", [$offset]],
            default => ["DATE_FORMAT({$shifted}, '%Y-%m-%d')", [$offset]],
        };
    }

    /**
     * @return array<int, array{bucket: string, label: string}>
     */
    private function buildContinuousBuckets(
        Carbon $from,
        Carbon $to,
        string $period,
        string $timezone
    ): array {
        $buckets = [];

        if ($period === AdminPaymentStatisticsRequest::PERIOD_WEEK) {
            $cursor = $from->copy()->setTimezone($timezone)->startOfWeek(CarbonInterface::MONDAY);
            $end = $to->copy()->setTimezone($timezone)->startOfWeek(CarbonInterface::MONDAY);

            while ($cursor->lte($end)) {
                $weekEnd = $cursor->copy()->endOfWeek(CarbonInterface::SUNDAY);
                $buckets[] = [
                    'bucket' => $cursor->format('o-\WW'),
                    'label' => 'Tuần '.$cursor->format('W/o').' ('.$cursor->format('d/m').'–'.$weekEnd->format('d/m').')',
                ];
                $cursor = $cursor->addWeek();
            }

            return $buckets;
        }

        if ($period === AdminPaymentStatisticsRequest::PERIOD_MONTH) {
            $cursor = $from->copy()->setTimezone($timezone)->startOfMonth();
            $end = $to->copy()->setTimezone($timezone)->startOfMonth();

            while ($cursor->lte($end)) {
                $buckets[] = [
                    'bucket' => $cursor->format('Y-m'),
                    'label' => $cursor->format('m/Y'),
                ];
                $cursor = $cursor->addMonth();
            }

            return $buckets;
        }

        if ($period === AdminPaymentStatisticsRequest::PERIOD_YEAR) {
            $cursor = $from->copy()->setTimezone($timezone)->startOfYear();
            $end = $to->copy()->setTimezone($timezone)->startOfYear();

            while ($cursor->lte($end)) {
                $buckets[] = [
                    'bucket' => $cursor->format('Y'),
                    'label' => $cursor->format('Y'),
                ];
                $cursor = $cursor->addYear();
            }

            return $buckets;
        }

        $cursor = $from->copy()->setTimezone($timezone)->startOfDay();
        $end = $to->copy()->setTimezone($timezone)->startOfDay();

        while ($cursor->lte($end)) {
            $buckets[] = [
                'bucket' => $cursor->format('Y-m-d'),
                'label' => $cursor->format('d/m/Y'),
            ];
            $cursor = $cursor->addDay();
        }

        return $buckets;
    }

    private function sqliteOffsetModifier(string $offset): string
    {
        if (preg_match('/^([+-])(\d{2}):(\d{2})$/', $offset, $matches) !== 1) {
            return '+0 hours';
        }

        $sign = $matches[1];
        $hours = (int) $matches[2];
        $minutes = (int) $matches[3];
        $totalMinutes = $hours * 60 + $minutes;

        return $minutes === 0
            ? "{$sign}{$hours} hours"
            : "{$sign}{$totalMinutes} minutes";
    }

    private function formatUtcTimestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value, 'UTC')->toISOString();
    }

    private function decimalToCents(string $decimal): int
    {
        $trimmed = trim($decimal);
        $negative = str_starts_with($trimmed, '-');
        $unsigned = ltrim($trimmed, '+-');
        $parts = explode('.', $unsigned, 2);
        $whole = (int) ($parts[0] !== '' ? $parts[0] : '0');
        $fraction = isset($parts[1])
            ? (int) str_pad(substr($parts[1], 0, 2), 2, '0')
            : 0;

        $cents = $whole * 100 + $fraction;

        return $negative ? -$cents : $cents;
    }

    private function centsToDecimal(int $cents): string
    {
        $negative = $cents < 0;
        $absCents = abs($cents);
        $whole = intdiv($absCents, 100);
        $fraction = $absCents % 100;
        $formatted = sprintf('%d.%02d', $whole, $fraction);

        return $negative ? '-'.$formatted : $formatted;
    }
}
