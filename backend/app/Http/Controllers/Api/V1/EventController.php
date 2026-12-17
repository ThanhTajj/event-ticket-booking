<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EventStatus;
use App\Enums\TicketTypeStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicTicketTypeResource;
use App\Models\Event;
use App\Services\EventImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class EventController extends Controller
{
    public function __construct(private readonly EventImageService $eventImages) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $events = Event::query()
            ->publiclyAvailable()
            ->when($validated['keyword'] ?? null, function ($query, string $keyword) {
                $query->where(function ($query) use ($keyword) {
                    $query->where('name', 'like', "%{$keyword}%")
                        ->orWhere('location', 'like', "%{$keyword}%");
                });
            })
            ->orderBy('start_at')
            ->orderBy('id')
            ->paginate(
                (int) ($validated['per_page'] ?? 15),
                [
                    'id', 'name', 'slug', 'description', 'location', 'image_path',
                    'start_at', 'end_at', 'sale_start_at', 'sale_end_at', 'status',
                ],
                'page',
                (int) ($validated['page'] ?? 1)
            )
            ->appends($request->only(['keyword', 'per_page']));

        return response()->json([
            'success' => true,
            'message' => 'Events retrieved successfully.',
            'data' => [
                'events' => $events->getCollection()
                    ->map(fn (Event $event): array => $this->eventData($event))
                    ->values(),
                'pagination' => $this->pagination($events),
            ],
        ]);
    }

    public function show(Event $event): JsonResponse
    {
        abort_unless($event->isPubliclyAvailable(), 404);

        $now = now()->utc();
        $ticketTypes = $event->sale_start_at->lte($now) && $event->sale_end_at->gte($now)
            ? $event->ticketTypes()
                ->where('status', TicketTypeStatus::ACTIVE->value)
                ->whereRaw('total_quantity > reserved_quantity + sold_quantity')
                ->orderBy('id')
                ->get()
            : collect();

        return response()->json([
            'success' => true,
            'message' => 'Event retrieved successfully.',
            'data' => [
                'event' => [
                    ...$this->eventData($event),
                    'ticket_types' => PublicTicketTypeResource::collection($ticketTypes)->resolve(),
                ],
            ],
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'required', 'string', Rule::enum(EventStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $events = Event::query()
            ->when(($validated['keyword'] ?? null) !== null, function ($query) use ($validated) {
                $keyword = $validated['keyword'];
                $query->where(function ($query) use ($keyword) {
                    $query->where('name', 'like', "%{$keyword}%")
                        ->orWhere('location', 'like', "%{$keyword}%");
                });
            })
            ->when(isset($validated['status']), function ($query) use ($validated) {
                $query->where('status', $validated['status']);
            })
            ->orderBy('start_at')
            ->orderBy('id')
            ->paginate(
                (int) ($validated['per_page'] ?? 15),
                [
                    'id', 'name', 'slug', 'description', 'location', 'image_path',
                    'start_at', 'end_at', 'sale_start_at', 'sale_end_at', 'status',
                ],
                'page',
                (int) ($validated['page'] ?? 1)
            )
            ->appends($request->only(['keyword', 'status', 'per_page']));

        return response()->json([
            'success' => true,
            'message' => 'Events retrieved successfully.',
            'data' => [
                'events' => $events->getCollection()
                    ->map(fn (Event $event): array => $this->eventData($event))
                    ->values(),
                'pagination' => $this->pagination($events),
            ],
        ]);
    }

    public function adminShow(string $event): JsonResponse
    {
        abort_unless(ctype_digit($event), 404);

        $eventModel = Event::query()->findOrFail($event);

        return response()->json([
            'success' => true,
            'message' => 'Event retrieved successfully.',
            'data' => [
                'event' => $this->eventData($eventModel),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('events', 'slug')],
            'description' => ['sometimes', 'nullable', 'string'],
            'location' => ['required', 'string', 'max:255'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', $this->imageContentRule()],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:1024', $this->imagePathRule()],
            'remove_image' => ['sometimes', 'boolean'],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'sale_start_at' => ['required', 'date'],
            'sale_end_at' => ['required', 'date', 'after:sale_start_at'],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
        ], $this->eventValidationMessages());

        $this->validateEventSaleWindow(
            $validated['start_at'],
            $validated['sale_start_at'],
            $validated['sale_end_at']
        );
        $this->normalizeEventDates($validated);
        $this->validateImageIntent($request);

        unset($validated['image'], $validated['remove_image']);
        $storedImagePath = null;

        try {
            if ($request->hasFile('image')) {
                $storedImagePath = $this->eventImages->store($request->file('image'));
                $validated['image_path'] = $storedImagePath;
            }

            $event = DB::transaction(
                fn () => $request->user()->createdEvents()->create($validated)
            );
        } catch (Throwable $exception) {
            $this->cleanupFailedUpload($storedImagePath, $exception);

            throw $exception;
        }

        $event->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Event created successfully.',
            'data' => [
                'event' => $this->eventData($event),
            ],
        ], 201);
    }

    public function update(Request $request, Event $event): JsonResponse
    {
        $startAt = $request->input('start_at', $event->start_at->format('Y-m-d H:i:s'));
        $endAt = $request->input('end_at', $event->end_at->format('Y-m-d H:i:s'));
        $saleStartAt = $request->input('sale_start_at', $event->sale_start_at->format('Y-m-d H:i:s'));
        $saleEndAt = $request->input('sale_end_at', $event->sale_end_at->format('Y-m-d H:i:s'));

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('events', 'slug')->ignore($event->id)],
            'description' => ['sometimes', 'nullable', 'string'],
            'location' => ['sometimes', 'required', 'string', 'max:255'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', $this->imageContentRule()],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:1024', $this->imagePathRule()],
            'remove_image' => ['sometimes', 'boolean'],
            'start_at' => ['sometimes', 'required', 'date', "before:{$endAt}"],
            'end_at' => ['sometimes', 'required', 'date', "after:{$startAt}"],
            'sale_start_at' => ['sometimes', 'required', 'date', "before:{$saleEndAt}"],
            'sale_end_at' => ['sometimes', 'required', 'date', "after:{$saleStartAt}"],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
        ], $this->eventValidationMessages());

        $this->validateEventSaleWindow(
            $validated['start_at'] ?? $event->start_at,
            $validated['sale_start_at'] ?? $event->sale_start_at,
            $validated['sale_end_at'] ?? $event->sale_end_at
        );
        $this->normalizeEventDates($validated);
        $this->validateImageIntent($request);

        unset($validated['image'], $validated['remove_image']);
        $previousImagePath = $event->image_path;
        $storedImagePath = null;

        try {
            if ($request->hasFile('image')) {
                $storedImagePath = $this->eventImages->store($request->file('image'));
                $validated['image_path'] = $storedImagePath;
            } elseif ($request->boolean('remove_image')) {
                $validated['image_path'] = null;
            }

            DB::transaction(fn () => $event->update($validated));
        } catch (Throwable $exception) {
            $this->cleanupFailedUpload($storedImagePath, $exception);

            throw $exception;
        }

        $event->refresh();

        if (
            $previousImagePath !== $event->image_path
            && $previousImagePath !== null
            && ! $this->eventImages->deleteIfUnused($previousImagePath)
        ) {
            Log::warning('Unable to delete replaced event image.', [
                'event_id' => $event->id,
                'image_path' => $previousImagePath,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Event updated successfully.',
            'data' => [
                'event' => $this->eventData($event),
            ],
        ]);
    }

    public function publish(Event $event): JsonResponse
    {
        $result = DB::transaction(function () use ($event) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);

            if ($event->status !== EventStatus::DRAFT) {
                return $this->conflict(
                    'EVENT_STATUS_CONFLICT',
                    'Only draft events can be published.'
                );
            }

            $event->status = EventStatus::PUBLISHED;
            $event->save();

            return $event;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'success' => true,
            'message' => 'Event published successfully.',
            'data' => [
                'event' => $this->eventData($result),
            ],
        ]);
    }

    public function cancel(Event $event): JsonResponse
    {
        $result = DB::transaction(function () use ($event) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);

            if (! \in_array($event->status, [EventStatus::DRAFT, EventStatus::PUBLISHED], true)) {
                return $this->conflict(
                    'EVENT_STATUS_CONFLICT',
                    'Only draft or published events can be cancelled.'
                );
            }

            if ($event->bookings()->exists()) {
                return $this->conflict(
                    'EVENT_HAS_BOOKINGS',
                    'Events with bookings cannot be cancelled.'
                );
            }

            $event->status = EventStatus::CANCELLED;
            $event->save();

            return $event;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'success' => true,
            'message' => 'Event cancelled successfully.',
            'data' => [
                'event' => $this->eventData($result),
            ],
        ]);
    }

    private function imagePathRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! \is_string($value)) {
                return;
            }

            if (
                str_starts_with($value, '/')
                || str_contains($value, '\\')
                || preg_match('/(?:^|\/)\.\.(?:\/|$)/', $value) === 1
                || filter_var($value, FILTER_VALIDATE_URL) !== false
            ) {
                $fail("The {$attribute} field must be a relative storage path.");
            }
        };
    }

    /**
     * @return array<string, string>
     */
    private function imageValidationMessages(): array
    {
        return [
            'image.image' => 'Tệp tải lên phải là ảnh JPG, JPEG, PNG hoặc WEBP.',
            'image.mimes' => 'Chỉ chấp nhận ảnh JPG, JPEG, PNG hoặc WEBP.',
            'image.max' => 'Ảnh sự kiện không được lớn hơn 5 MB.',
            'image.uploaded' => 'Không thể tải ảnh lên. Vui lòng kiểm tra tệp và thử lại.',
            'remove_image.boolean' => 'Yêu cầu xóa ảnh không hợp lệ.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function eventValidationMessages(): array
    {
        return array_merge($this->imageValidationMessages(), [
            'start_at.required' => 'Vui lòng nhập thời gian bắt đầu sự kiện.',
            'start_at.date' => 'Thời gian bắt đầu sự kiện không hợp lệ.',
            'end_at.required' => 'Vui lòng nhập thời gian kết thúc sự kiện.',
            'end_at.date' => 'Thời gian kết thúc sự kiện không hợp lệ.',
            'sale_start_at.required' => 'Vui lòng nhập thời gian mở bán.',
            'sale_start_at.date' => 'Thời gian mở bán không hợp lệ.',
            'sale_end_at.required' => 'Vui lòng nhập thời gian kết thúc bán.',
            'sale_end_at.date' => 'Thời gian kết thúc bán không hợp lệ.',
            'sale_end_at.after' => 'Thời gian kết thúc bán phải sau thời gian mở bán.',
        ]);
    }

    private function validateEventSaleWindow(
        mixed $startAt,
        mixed $saleStartAt,
        mixed $saleEndAt
    ): void {
        $saleEnd = Carbon::parse($saleEndAt);

        if ($saleEnd->greaterThan(Carbon::parse($startAt))) {
            throw ValidationException::withMessages([
                'sale_end_at' => [
                    'Thời gian kết thúc bán phải trước hoặc bằng thời gian bắt đầu sự kiện.',
                ],
            ]);
        }

        if ($saleEnd->lessThanOrEqualTo(Carbon::parse($saleStartAt))) {
            throw ValidationException::withMessages([
                'sale_end_at' => ['Thời gian kết thúc bán phải sau thời gian mở bán.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function normalizeEventDates(array &$validated): void
    {
        foreach (['start_at', 'end_at', 'sale_start_at', 'sale_end_at'] as $field) {
            if (array_key_exists($field, $validated)) {
                $validated[$field] = Carbon::parse($validated[$field])->utc();
            }
        }
    }

    private function imageContentRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! $value instanceof UploadedFile || $value->isFile() === false) {
                return;
            }

            $mime = @getimagesize($value->getRealPath())['mime'] ?? null;

            if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $fail('Nội dung tệp tải lên không phải ảnh JPG, JPEG, PNG hoặc WEBP hợp lệ.');
            }
        };
    }

    private function validateImageIntent(Request $request): void
    {
        $errors = [];

        if ($request->hasFile('image') && $request->exists('image_path')) {
            $errors['image_path'] = 'Không gửi đường dẫn ảnh khi tải lên tệp ảnh.';
        }

        if ($request->boolean('remove_image') && $request->hasFile('image')) {
            $errors['image'] = 'Không thể vừa thay vừa xóa ảnh sự kiện.';
        }

        if ($request->boolean('remove_image') && $request->exists('image_path')) {
            $errors['image_path'] = 'Không gửi đường dẫn ảnh khi yêu cầu xóa ảnh.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function cleanupFailedUpload(?string $path, Throwable $exception): void
    {
        if ($path === null || $this->eventImages->delete($path)) {
            return;
        }

        Log::critical('Unable to clean up event image after database failure.', [
            'image_path' => $path,
            'exception' => $exception,
        ]);
    }

    private function conflict(string $code, string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $code,
            'message' => $message,
        ], 409);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function eventData(Event $event): array
    {
        return [
            'id' => $event->id,
            'name' => $event->name,
            'slug' => $event->slug,
            'description' => $event->description,
            'location' => $event->location,
            'image_path' => $event->image_path,
            'image_url' => $this->eventImages->url($event->image_path),
            'start_at' => $event->start_at->toISOString(),
            'end_at' => $event->end_at->toISOString(),
            'sale_start_at' => $event->sale_start_at->toISOString(),
            'sale_end_at' => $event->sale_end_at->toISOString(),
            'status' => $event->status->value,
        ];
    }
}
