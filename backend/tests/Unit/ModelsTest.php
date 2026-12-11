<?php

namespace Tests\Unit;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BookingStatusHistory;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\IdempotencyKey;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Tests\TestCase;

class ModelsTest extends TestCase
{
    public function test_all_business_models_can_be_instantiated(): void
    {
        foreach ([
            User::class,
            Event::class,
            TicketType::class,
            Booking::class,
            BookingItem::class,
            Payment::class,
            WebhookEvent::class,
            Ticket::class,
            CheckIn::class,
            IdempotencyKey::class,
            BookingStatusHistory::class,
        ] as $modelClass) {
            $this->assertInstanceOf($modelClass, new $modelClass);
        }
    }

    public function test_relationships_use_expected_types_related_models_and_foreign_keys(): void
    {
        $relationships = [
            [new User, 'createdEvents', HasMany::class, Event::class, 'created_by'],
            [new User, 'bookings', HasMany::class, Booking::class, 'user_id'],
            [new User, 'checkIns', HasMany::class, CheckIn::class, 'checked_in_by'],
            [new User, 'idempotencyKeys', HasMany::class, IdempotencyKey::class, 'user_id'],
            [new Event, 'creator', BelongsTo::class, User::class, 'created_by'],
            [new Event, 'ticketTypes', HasMany::class, TicketType::class, 'event_id'],
            [new Event, 'bookings', HasMany::class, Booking::class, 'event_id'],
            [new TicketType, 'event', BelongsTo::class, Event::class, 'event_id'],
            [new TicketType, 'bookingItems', HasMany::class, BookingItem::class, 'ticket_type_id'],
            [new Booking, 'user', BelongsTo::class, User::class, 'user_id'],
            [new Booking, 'event', BelongsTo::class, Event::class, 'event_id'],
            [new Booking, 'bookingItems', HasMany::class, BookingItem::class, 'booking_id'],
            [new Booking, 'payments', HasMany::class, Payment::class, 'booking_id'],
            [new Booking, 'tickets', HasMany::class, Ticket::class, 'booking_id'],
            [new Booking, 'statusHistories', HasMany::class, BookingStatusHistory::class, 'booking_id'],
            [new BookingItem, 'booking', BelongsTo::class, Booking::class, 'booking_id'],
            [new BookingItem, 'ticketType', BelongsTo::class, TicketType::class, 'ticket_type_id'],
            [new BookingItem, 'tickets', HasMany::class, Ticket::class, 'booking_item_id'],
            [new Payment, 'booking', BelongsTo::class, Booking::class, 'booking_id'],
            [new Payment, 'webhookEvents', HasMany::class, WebhookEvent::class, 'payment_id'],
            [new WebhookEvent, 'payment', BelongsTo::class, Payment::class, 'payment_id'],
            [new Ticket, 'booking', BelongsTo::class, Booking::class, 'booking_id'],
            [new Ticket, 'bookingItem', BelongsTo::class, BookingItem::class, 'booking_item_id'],
            [new Ticket, 'checkIn', HasOne::class, CheckIn::class, 'ticket_id'],
            [new CheckIn, 'ticket', BelongsTo::class, Ticket::class, 'ticket_id'],
            [new CheckIn, 'user', BelongsTo::class, User::class, 'checked_in_by'],
            [new IdempotencyKey, 'user', BelongsTo::class, User::class, 'user_id'],
            [new BookingStatusHistory, 'booking', BelongsTo::class, Booking::class, 'booking_id'],
        ];

        foreach ($relationships as [$model, $method, $relationType, $relatedModel, $foreignKey]) {
            $relation = $model->$method();

            $this->assertInstanceOf($relationType, $relation, "$model::$method relationship type");
            $this->assertInstanceOf($relatedModel, $relation->getRelated(), "$model::$method related model");
            $this->assertSame($foreignKey, $relation->getForeignKeyName(), "$model::$method foreign key");
        }
    }

    public function test_important_attributes_have_the_expected_casts(): void
    {
        $expectedCasts = [
            [new Event, 'start_at', 'datetime'],
            [new TicketType, 'price', 'decimal:2'],
            [new TicketType, 'reserved_quantity', 'integer'],
            [new Booking, 'total_amount', 'decimal:2'],
            [new BookingItem, 'quantity', 'integer'],
            [new BookingItem, 'subtotal', 'decimal:2'],
            [new Payment, 'amount', 'decimal:2'],
            [new WebhookEvent, 'payload', 'array'],
            [new WebhookEvent, 'signature_valid', 'boolean'],
            [new Ticket, 'issued_at', 'datetime'],
            [new CheckIn, 'checked_in_at', 'datetime'],
            [new IdempotencyKey, 'response_data', 'array'],
            [new BookingStatusHistory, 'created_at', 'datetime'],
        ];

        foreach ($expectedCasts as [$model, $attribute, $cast]) {
            $this->assertSame($cast, $model->getCasts()[$attribute] ?? null, "$model::$attribute cast");
        }
    }

    public function test_sensitive_and_database_generated_attributes_are_not_mass_assignable(): void
    {
        $this->assertNotContains('role', (new User)->getFillable());
        $this->assertNotContains('created_by', (new Event)->getFillable());
        $this->assertNotContains('reserved_quantity', (new TicketType)->getFillable());
        $this->assertNotContains('status', (new Event)->getFillable());
        $this->assertNotContains('status', (new TicketType)->getFillable());
        $this->assertNotContains('user_id', (new Booking)->getFillable());
        $this->assertNotContains('total_amount', (new Booking)->getFillable());
        $this->assertNotContains('status', (new Booking)->getFillable());
        $this->assertNotContains('amount', (new Payment)->getFillable());
        $this->assertNotContains('status', (new Payment)->getFillable());
        $this->assertNotContains('signature_valid', (new WebhookEvent)->getFillable());
        $this->assertNotContains('checked_in_by', (new CheckIn)->getFillable());
        $this->assertNotContains('response_data', (new IdempotencyKey)->getFillable());
        $this->assertNotContains('to_status', (new BookingStatusHistory)->getFillable());
        $this->assertNotContains('successful_booking_id', (new Payment)->getFillable());
    }
}
