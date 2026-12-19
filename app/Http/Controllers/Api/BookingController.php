<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class BookingController extends Controller
{
    // Standard JSON response
    private function respond(
        bool $success,
        string $message,
        mixed $data = null,
        int $status = 200
    ): JsonResponse {
        return response()->json([
            'success' => $success,
            'message' => $message,
            'data' => $data
        ], $status);
    }

    // Reusable validation
    private function validateData(
        Request $request,
        array $rules
    ): array|JsonResponse {

        $validator = Validator::make(
            $request->all(),
            $rules
        );

        if ($validator->fails()) {
            return $this->respond(
                false,
                'Validation failed',
                $validator->errors(),
                422
            );
        }

        return $validator->validated();
    }

    // Check room availability
    private function roomIsAvailable(
        int $roomId,
        string $checkIn,
        string $checkOut,
        ?int $exceptBookingId = null
    ): bool {

        return !Booking::where('room_id', $roomId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->when(
                $exceptBookingId,
                fn ($query) => $query->where(
                    'id',
                    '!=',
                    $exceptBookingId
                )
            )
            ->where('check_in', '<', $checkOut)
            ->where('check_out', '>', $checkIn)
            ->exists();
    }

    // GET /api/bookings
    public function index()
    {
        $bookings = Booking::with([
            'room',
            'user',
            'payments'
        ])
            ->latest()
            ->paginate(15);

        return $this->respond(
            true,
            'Bookings retrieved successfully',
            $bookings
        );
    }

    // GET /api/bookings/{id}
    public function show($id)
    {
        $booking = Booking::with([
            'room',
            'user',
            'payments'
        ])->find($id);

        if (!$booking) {
            return $this->respond(
                false,
                'Booking not found',
                null,
                404
            );
        }

        return $this->respond(
            true,
            'Booking details retrieved successfully',
            $booking
        );
    }

    // POST /api/bookings
    public function store(Request $request)
    {
        $validated = $this->validateData($request, [
            'room_id' => [
                'required',
                'integer',
                'exists:rooms,id'
            ],

            'contact_name' => [
                'required',
                'string',
                'max:255'
            ],

            'contact_email' => [
                'required',
                'email',
                'max:255'
            ],

            'contact_phone' => [
                'required',
                'string',
                'max:20'
            ],

            'check_in' => [
                'required',
                'date',
                'after_or_equal:today'
            ],

            'check_out' => [
                'required',
                'date',
                'after:check_in'
            ],

            'adults' => [
                'required',
                'integer',
                'min:1'
            ],

            'children' => [
                'nullable',
                'integer',
                'min:0'
            ],

            'number_of_rooms' => [
                'required',
                'integer',
                'min:1'
            ],

            'special_request' => [
                'nullable',
                'string',
                'max:2000'
            ]
        ]);

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        try {
            $booking = DB::transaction(function () use ($validated) {

                // Lock room row to prevent simultaneous
                // booking checks for the same room
                $room = Room::whereKey($validated['room_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$room) {
                    throw new \DomainException(
                        'Room not found'
                    );
                }

                $adults = $validated['adults'];
                $children = $validated['children'] ?? 0;
                $rooms = $validated['number_of_rooms'];

                // Check guest capacity
                $totalGuests = $adults + $children;

                $capacity = $room->capacity * $rooms;

                if ($totalGuests > $capacity) {
                    throw new \DomainException(
                        'Guest count exceeds room capacity'
                    );
                }

                // Check date conflicts
                if (!$this->roomIsAvailable(
                    $room->id,
                    $validated['check_in'],
                    $validated['check_out']
                )) {
                    throw new \DomainException(
                        'Room is not available for these dates'
                    );
                }

                // Calculate number of nights
                $checkIn = Carbon::parse(
                    $validated['check_in']
                );

                $checkOut = Carbon::parse(
                    $validated['check_out']
                );

                $nights = $checkIn->diffInDays($checkOut);

                // Get room price from database
                $price = $room->price_per_night;

                // Calculate total price
                $total = $price * $nights * $rooms;

                // Generate unique booking code
                do {
                    $code = 'KSR-' .
                        strtoupper(Str::random(10));

                } while (
                    Booking::where('booking_code', $code)->exists()
                );

                // Save booking
                return Booking::create([
                    'booking_code' => $code,

                    // 'user_id' => auth()->id(),

                    'room_id' => $room->id,

                    'contact_name' => $validated['contact_name'],
                    'contact_email' => $validated['contact_email'],
                    'contact_phone' => $validated['contact_phone'],

                    'check_in' => $validated['check_in'],
                    'check_out' => $validated['check_out'],

                    'adults' => $adults,
                    'children' => $children,
                    'number_of_rooms' => $rooms,

                    'price_per_night' => $price,
                    'total_amount' => $total,

                    'special_request' =>
                        $validated['special_request'] ?? null,

                    'status' => 'pending'
                ]);
            });

            return $this->respond(
                true,
                'Booking created successfully',
                $booking->load(['room', 'payments']),
                201
            );

        } catch (\DomainException $e) {

            return $this->respond(
                false,
                $e->getMessage(),
                null,
                409
            );
        }
    }

    // PUT /api/bookings/{id}
    public function update(Request $request, $id)
    {
        $validated = $this->validateData($request, [
            'room_id' => [
                'sometimes',
                'required',
                'exists:rooms,id'
            ],

            'contact_name' => [
                'sometimes',
                'required',
                'string',
                'max:255'
            ],

            'contact_email' => [
                'sometimes',
                'required',
                'email',
                'max:255'
            ],

            'contact_phone' => [
                'sometimes',
                'required',
                'string',
                'max:20'
            ],

            'check_in' => [
                'sometimes',
                'required',
                'date'
            ],

            'check_out' => [
                'sometimes',
                'required',
                'date'
            ],

            'adults' => [
                'sometimes',
                'required',
                'integer',
                'min:1'
            ],

            'children' => [
                'sometimes',
                'integer',
                'min:0'
            ],

            'number_of_rooms' => [
                'sometimes',
                'required',
                'integer',
                'min:1'
            ],

            'special_request' => [
                'sometimes',
                'nullable',
                'string',
                'max:2000'
            ]
        ]);

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        $booking = Booking::find($id);

        if (!$booking) {
            return $this->respond(
                false,
                'Booking not found',
                null,
                404
            );
        }

        if (in_array(
            $booking->status,
            ['cancelled', 'completed']
        )) {
            return $this->respond(
                false,
                'This booking cannot be updated',
                null,
                422
            );
        }

        try {
            $updatedBooking = DB::transaction(function () use (
                $booking,
                $validated
            ) {

                // Lock the existing and target room rows
                $roomId = $validated['room_id']
                    ?? $booking->room_id;

                $room = Room::whereKey($roomId)
                    ->lockForUpdate()
                    ->first();

                if (!$room) {
                    throw new \DomainException(
                        'Room not found'
                    );
                }

                // Merge old data and new data
                $data = array_merge(
                    $booking->only([
                        'room_id',
                        'contact_name',
                        'contact_email',
                        'contact_phone',
                        'check_in',
                        'check_out',
                        'adults',
                        'children',
                        'number_of_rooms',
                        'special_request'
                    ]),
                    $validated
                );

                // Validate date range
                $checkIn = Carbon::parse($data['check_in']);
                $checkOut = Carbon::parse($data['check_out']);

                if ($checkOut->lte($checkIn)) {
                    throw new \DomainException(
                        'Check-out must be after check-in'
                    );
                }

                if ($checkIn->lt(today())) {
                    throw new \DomainException(
                        'Check-in cannot be in the past'
                    );
                }

                // Capacity check
                $guests = $data['adults'] + $data['children'];

                $capacity = $room->capacity *
                    $data['number_of_rooms'];

                if ($guests > $capacity) {
                    throw new \DomainException(
                        'Guest count exceeds room capacity'
                    );
                }

                // Availability check
                if (!$this->roomIsAvailable(
                    $room->id,
                    $data['check_in'],
                    $data['check_out'],
                    $booking->id
                )) {
                    throw new \DomainException(
                        'Room is not available for these dates'
                    );
                }

                // Recalculate total
                $nights = $checkIn->diffInDays($checkOut);

                $price = $room->price_per_night;

                $data['price_per_night'] = $price;

                $data['total_amount'] =
                    $price *
                    $nights *
                    $data['number_of_rooms'];

                $booking->update($data);

                return $booking->fresh([
                    'room',
                    'payments'
                ]);
            });

            return $this->respond(
                true,
                'Booking updated successfully',
                $updatedBooking
            );

        } catch (\DomainException $e) {

            return $this->respond(
                false,
                $e->getMessage(),
                null,
                409
            );
        }
    }

    // PATCH /api/bookings/{id}/status
    public function updateStatus(Request $request, $id)
    {
        $validated = $this->validateData($request, [
            'status' => [
                'required',
                Rule::in([
                    'pending',
                    'confirmed',
                    'cancelled',
                    'completed'
                ])
            ]
        ]);

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        try {
            $booking = DB::transaction(function () use (
                $id,
                $validated
            ) {
                $booking = Booking::whereKey($id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new \DomainException(
                        'Booking not found'
                    );
                }

                if (in_array(
                    $booking->status,
                    ['cancelled', 'completed']
                )) {
                    throw new \DomainException(
                        'This booking cannot change status'
                    );
                }

                $newStatus = $validated['status'];

                // Recheck availability before confirmation
                if ($newStatus === 'confirmed') {
                    $room = Room::whereKey($booking->room_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$room) {
                        throw new \DomainException(
                            'Room not found'
                        );
                    }

                    if (!$this->roomIsAvailable(
                        $booking->room_id,
                        $booking->check_in->toDateString(),
                        $booking->check_out->toDateString(),
                        $booking->id
                    )) {
                        throw new \DomainException(
                            'Room is not available'
                        );
                    }
                }

                $booking->update([
                    'status' => $newStatus
                ]);

                return $booking->fresh([
                    'room',
                    'payments'
                ]);
            });

            return $this->respond(
                true,
                'Booking status updated successfully',
                $booking
            );

        } catch (\DomainException $e) {

            $code = $e->getMessage() === 'Booking not found'
                ? 404
                : 409;

            return $this->respond(
                false,
                $e->getMessage(),
                null,
                $code
            );
        }
    }

    // DELETE /api/bookings/{id}
    // Cancel booking without deleting history
    public function destroy($id)
    {
        $booking = Booking::find($id);

        if (!$booking) {
            return $this->respond(
                false,
                'Booking not found',
                null,
                404
            );
        }

        if ($booking->status === 'completed') {
            return $this->respond(
                false,
                'Completed booking cannot be cancelled',
                null,
                422
            );
        }

        if ($booking->status === 'cancelled') {
            return $this->respond(
                false,
                'Booking is already cancelled',
                null,
                422
            );
        }

        $booking->update([
            'status' => 'cancelled'
        ]);

        return $this->respond(
            true,
            'Booking cancelled successfully',
            $booking
        );
    }
}
