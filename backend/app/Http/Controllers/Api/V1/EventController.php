<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EventStatus;
use App\Enums\TicketTypeStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicTicketTypeResource;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EventController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $events = Event::query()
            ->where('status', EventStatus::PUBLISHED->value)
            ->when($validated['keyword'] ?? null, function ($query, string $keyword) {
                $query->where(function ($query) use ($keyword) {
                    $query->where('name', 'like', "%{$keyword}%")
                        ->orWhere('location', 'like', "%{$keyword}%");
                });
            })
            ->orderBy('start_at')
            ->orderBy('id')
            ->paginate(
                $validated['per_page'] ?? 15,
                ['*'],
                'page',
                $validated['page'] ?? 1
            );

        return response()->json([
            'success' => true,
            'message' => 'Events retrieved successfully.',
            'data' => [
                'events' => $events->getCollection()
                    ->map(fn (Event $event): array => $this->eventData($event))
                    ->values(),
                'pagination' => [
                    'current_page' => $events->currentPage(),
                    'last_page' => $events->lastPage(),
                    'per_page' => $events->perPage(),
                    'total' => $events->total(),
                ],
            ],
        ]);
    }

    public function show(Event $event): JsonResponse
    {
        abort_unless($event->status === EventStatus::PUBLISHED, 404);

        $now = now()->utc();
        $queryTime = $now->format('Y-m-d H:i:s.u');
        $ticketTypes = $event->ticketTypes()
            ->where('status', TicketTypeStatus::ACTIVE->value)
            ->where(function ($query) use ($event, $now, $queryTime) {
                $query->where('sale_start_at', '<=', $queryTime)
                    ->when($event->sale_start_at === null || $event->sale_start_at->lte($now), function ($query) {
                        $query->orWhereNull('sale_start_at');
                    });
            })
            ->where(function ($query) use ($event, $now, $queryTime) {
                $query->where('sale_end_at', '>=', $queryTime)
                    ->when($event->sale_end_at === null || $event->sale_end_at->gte($now), function ($query) {
                        $query->orWhereNull('sale_end_at');
                    });
            })
            ->whereRaw('total_quantity > reserved_quantity + sold_quantity')
            ->orderBy('id')
            ->get();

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
                ['*'],
                'page',
                (int) ($validated['page'] ?? 1)
            );

        return response()->json([
            'success' => true,
            'message' => 'Events retrieved successfully.',
            'data' => [
                'events' => $events->getCollection()
                    ->map(fn (Event $event): array => $this->eventData($event))
                    ->values(),
                'pagination' => [
                    'current_page' => $events->currentPage(),
                    'last_page' => $events->lastPage(),
                    'per_page' => $events->perPage(),
                    'total' => $events->total(),
                ],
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
            'image_path' => ['sometimes', 'nullable', 'string', 'max:1024', $this->imagePathRule()],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'sale_start_at' => ['required', 'date'],
            'sale_end_at' => ['required', 'date', 'after:sale_start_at'],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
        ]);

        $event = $request->user()->createdEvents()->create($validated);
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
            'image_path' => ['sometimes', 'nullable', 'string', 'max:1024', $this->imagePathRule()],
            'start_at' => ['sometimes', 'required', 'date', "before:{$endAt}"],
            'end_at' => ['sometimes', 'required', 'date', "after:{$startAt}"],
            'sale_start_at' => ['sometimes', 'required', 'date', "before:{$saleEndAt}"],
            'sale_end_at' => ['sometimes', 'required', 'date', "after:{$saleStartAt}"],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
        ]);

        $event->update($validated);
        $event->refresh();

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
            'start_at' => $event->start_at->toISOString(),
            'end_at' => $event->end_at->toISOString(),
            'sale_start_at' => $event->sale_start_at->toISOString(),
            'sale_end_at' => $event->sale_end_at->toISOString(),
            'status' => $event->status->value,
        ];
    }
}
