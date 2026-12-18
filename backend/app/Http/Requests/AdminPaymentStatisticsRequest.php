<?php

namespace App\Http\Requests;

use App\Enums\PaymentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

class AdminPaymentStatisticsRequest extends FormRequest
{
    public const PERIOD_DAY = 'day';

    public const PERIOD_WEEK = 'week';

    public const PERIOD_MONTH = 'month';

    public const PERIOD_YEAR = 'year';

    private const MAX_DAYS_BY_PERIOD = [
        self::PERIOD_DAY => 366,
        self::PERIOD_WEEK => 735,
        self::PERIOD_MONTH => 1830,
        self::PERIOD_YEAR => 7305,
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['prohibited'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'period' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in([
                    self::PERIOD_DAY,
                    self::PERIOD_WEEK,
                    self::PERIOD_MONTH,
                    self::PERIOD_YEAR,
                ]),
            ],
            'event_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'timezone' => ['sometimes', 'nullable', 'string', 'timezone:all_with_bc'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'transaction_keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'transaction_status' => ['sometimes', 'nullable', 'string', Rule::enum(PaymentStatus::class)],
            'transactions_page' => ['sometimes', 'integer', 'min:1'],
            'transactions_per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.date' => 'Ngày bắt đầu không hợp lệ.',
            'to.date' => 'Ngày kết thúc không hợp lệ.',
            'period.in' => 'Kỳ thống kê không hợp lệ.',
            'event_id.integer' => 'Mã sự kiện không hợp lệ.',
            'event_id.min' => 'Mã sự kiện không hợp lệ.',
            'timezone.string' => 'Múi giờ không hợp lệ.',
            'timezone.timezone' => 'Múi giờ không hợp lệ.',
            'page.integer' => 'Số trang không hợp lệ.',
            'page.min' => 'Số trang phải lớn hơn hoặc bằng 1.',
            'per_page.integer' => 'Số bản ghi mỗi trang không hợp lệ.',
            'per_page.min' => 'Số bản ghi mỗi trang tối thiểu là 1.',
            'per_page.max' => 'Số bản ghi mỗi trang tối đa là 100.',
            'transaction_keyword.string' => 'Từ khóa tìm kiếm giao dịch không hợp lệ.',
            'transaction_keyword.max' => 'Từ khóa tìm kiếm giao dịch không được vượt quá 255 ký tự.',
            'transaction_status.*' => 'Trạng thái giao dịch lọc không hợp lệ.',
            'transactions_page.integer' => 'Số trang danh sách giao dịch không hợp lệ.',
            'transactions_page.min' => 'Số trang danh sách giao dịch phải lớn hơn hoặc bằng 1.',
            'transactions_per_page.integer' => 'Số giao dịch mỗi trang không hợp lệ.',
            'transactions_per_page.min' => 'Số giao dịch mỗi trang tối thiểu là 1.',
            'transactions_per_page.max' => 'Số giao dịch mỗi trang tối đa là 100.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $timezone = $this->resolvedTimezone();
            $period = $this->resolvedPeriod();

            $toInput = $this->input('to');
            $fromInput = $this->input('from');

            $toDate = $this->parseDate($toInput, $timezone)
                ?? Carbon::now($timezone)->startOfDay();
            $fromDate = $this->parseDate($fromInput, $timezone)
                ?? $toDate->copy()->subDays(29);

            if ($fromDate->gt($toDate)) {
                $validator->errors()->add('from', 'Ngày bắt đầu không được lớn hơn ngày kết thúc.');

                return;
            }

            $maxDays = self::MAX_DAYS_BY_PERIOD[$period] ?? 366;
            $spanDays = (int) $fromDate->diffInDays($toDate) + 1;

            if ($spanDays > $maxDays) {
                $validator->errors()->add(
                    'to',
                    "Khoảng thời gian thống kê tối đa cho kỳ '{$period}' là {$maxDays} ngày."
                );
            }
        });
    }

    /**
     * @return array{
     *     from: Carbon,
     *     to: Carbon,
     *     period: string,
     *     event_id: int|null,
     *     timezone: string,
     *     page: int,
     *     per_page: int,
     *     transaction_keyword: string,
     *     transaction_status: string|null,
     *     transactions_page: int,
     *     transactions_per_page: int
     * }
     */
    public function resolvedFilters(): array
    {
        $timezone = $this->resolvedTimezone();
        $period = $this->resolvedPeriod();

        $to = $this->parseDate($this->input('to'), $timezone)
            ?? Carbon::now($timezone)->startOfDay();
        $from = $this->parseDate($this->input('from'), $timezone)
            ?? $to->copy()->subDays(29);

        $eventId = $this->filled('event_id') ? (int) $this->input('event_id') : null;
        $page = max(1, (int) ($this->input('page') ?? 1));
        $perPage = max(1, min(100, (int) ($this->input('per_page') ?? 15)));
        $transactionKeyword = is_string($this->input('transaction_keyword'))
            ? trim((string) $this->input('transaction_keyword'))
            : '';
        $transactionStatus = is_string($this->input('transaction_status')) && trim((string) $this->input('transaction_status')) !== ''
            ? trim((string) $this->input('transaction_status'))
            : null;
        $transactionsPage = max(1, (int) ($this->input('transactions_page') ?? 1));
        $transactionsPerPage = max(1, min(100, (int) ($this->input('transactions_per_page') ?? 15)));

        return [
            'from' => $from,
            'to' => $to,
            'period' => $period,
            'event_id' => $eventId,
            'timezone' => $timezone,
            'page' => $page,
            'per_page' => $perPage,
            'transaction_keyword' => $transactionKeyword,
            'transaction_status' => $transactionStatus,
            'transactions_page' => $transactionsPage,
            'transactions_per_page' => $transactionsPerPage,
        ];
    }

    private function resolvedTimezone(): string
    {
        $tz = $this->input('timezone');

        return is_string($tz) && trim($tz) !== ''
            ? trim($tz)
            : (string) config('app.timezone', 'UTC');
    }

    private function resolvedPeriod(): string
    {
        $period = $this->input('period');

        return is_string($period) && $period !== '' ? $period : self::PERIOD_DAY;
    }

    private function parseDate(mixed $value, string $timezone): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                return Carbon::createFromFormat('!Y-m-d', $trimmed, $timezone)->startOfDay();
            }

            return Carbon::parse($trimmed, $timezone)->setTimezone($timezone)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
