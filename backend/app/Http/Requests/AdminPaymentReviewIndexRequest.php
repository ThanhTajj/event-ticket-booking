<?php

namespace App\Http\Requests;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdminPaymentReviewIndexRequest extends FormRequest
{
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
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'payment_status' => ['sometimes', 'nullable', 'string', Rule::enum(PaymentStatus::class)],
            'booking_status' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in([
                    BookingStatus::PAYMENT_REVIEW->value,
                    BookingStatus::CONFIRMED->value,
                    BookingStatus::CANCELLED->value,
                ]),
            ],
            'event_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'timezone' => ['sometimes', 'nullable', 'string', 'timezone:all_with_bc'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'keyword.string' => 'Từ khóa tìm kiếm không hợp lệ.',
            'keyword.max' => 'Từ khóa tìm kiếm không được vượt quá 255 ký tự.',
            'from.date' => 'Ngày bắt đầu không hợp lệ.',
            'to.date' => 'Ngày kết thúc không hợp lệ.',
            'payment_status.*' => 'Trạng thái thanh toán lọc không hợp lệ.',
            'booking_status.*' => 'Trạng thái đơn đặt vé lọc không hợp lệ.',
            'event_id.integer' => 'Mã sự kiện không hợp lệ.',
            'event_id.min' => 'Mã sự kiện không hợp lệ.',
            'timezone.string' => 'Múi giờ không hợp lệ.',
            'timezone.timezone' => 'Múi giờ không hợp lệ.',
            'page.integer' => 'Số trang không hợp lệ.',
            'page.min' => 'Số trang phải lớn hơn hoặc bằng 1.',
            'per_page.integer' => 'Số bản ghi mỗi trang không hợp lệ.',
            'per_page.min' => 'Số bản ghi mỗi trang tối thiểu là 1.',
            'per_page.max' => 'Số bản ghi mỗi trang tối đa là 100.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (
                $validator->errors()->has('from')
                || $validator->errors()->has('to')
                || $validator->errors()->has('timezone')
            ) {
                return;
            }

            $timezone = is_string($this->input('timezone')) && trim((string) $this->input('timezone')) !== ''
                ? trim((string) $this->input('timezone'))
                : (string) config('app.timezone', 'UTC');

            $from = $this->input('from');
            $to = $this->input('to');

            if (! is_string($from) || trim($from) === '' || ! is_string($to) || trim($to) === '') {
                return;
            }

            $fromDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($from)) === 1
                ? Carbon::createFromFormat('!Y-m-d', trim($from), $timezone)->startOfDay()->utc()
                : Carbon::parse(trim($from), $timezone)->utc();

            $toDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($to)) === 1
                ? Carbon::createFromFormat('!Y-m-d', trim($to), $timezone)->endOfDay()->utc()
                : Carbon::parse(trim($to), $timezone)->utc();

            if ($toDate->lt($fromDate)) {
                $validator->errors()->add('to', 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.');
            }
        });
    }
}
