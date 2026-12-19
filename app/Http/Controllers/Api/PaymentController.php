
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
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

    // GET /api/payments
    public function index()
    {
        $payments = Payment::with('booking')
            ->latest()
            ->paginate(15);

        return $this->respond(
            true,
            'Payments retrieved successfully',
            $payments
        );
    }

    // GET /api/payments/{id}
    public function show($id)
    {
        $payment = Payment::with('booking')->find($id);

        if (!$payment) {
            return $this->respond(
                false,
                'Payment not found',
                null,
                404
            );
        }

        return $this->respond(
            true,
            'Payment details retrieved successfully',
            $payment
        );
    }

    // POST /api/payments
    public function store(Request $request)
    {
        $validated = $this->validateData($request, [
            'booking_id' => [
                'required',
                'integer',
                'exists:bookings,id'
            ],

            'amount' => [
                'required',
                'numeric',
                'gt:0'
            ],

            'currency' => [
                'nullable',
                'string',
                'size:3'
            ],

            'payment_method' => [
                'required',
                Rule::in([
                    'cash',
                    'bank_transfer',
                    'card',
                    'other'
                ])
            ],

            'transaction_reference' => [
                'nullable',
                'string',
                'max:255'
            ]
        ]);

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        try {
            $payment = DB::transaction(function () use ($validated) {

                // Lock booking to prevent concurrent
                // payment records exceeding its balance
                $booking = Booking::whereKey(
                    $validated['booking_id']
                )
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new \DomainException(
                        'Booking not found'
                    );
                }

                if ($booking->status !== 'confirmed') {
                    throw new \DomainException(
                        'Payment requires a confirmed booking'
                    );
                }

                // Calculate existing paid and pending amounts
                $recordedAmount = Payment::where(
                    'booking_id',
                    $booking->id
                )
                    ->whereIn('status', ['pending', 'paid'])
                    ->sum('amount');

                $remaining = (float) $booking->total_amount
                    - (float) $recordedAmount;

                if ($remaining <= 0) {
                    throw new \DomainException(
                        'Booking has already been fully paid or recorded'
                    );
                }

                if ((float) $validated['amount'] > $remaining) {
                    throw new \DomainException(
                        'Payment exceeds remaining balance'
                    );
                }

                return Payment::create([
                    'booking_id' => $booking->id,

                    'amount' => $validated['amount'],

                    'currency' => strtoupper(
                        $validated['currency'] ?? 'USD'
                    ),

                    'payment_method' =>
                        $validated['payment_method'],

                    'transaction_reference' =>
                        $validated['transaction_reference'] ?? null,

                    // New payment is always pending
                    'status' => 'pending',

                    'paid_at' => null
                ]);
            });

            return $this->respond(
                true,
                'Payment record created successfully. Verification is pending.',
                $payment->load('booking'),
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

    // PATCH /api/payments/{id}/status
    public function updateStatus(Request $request, $id)
    {
        $validated = $this->validateData($request, [
            'status' => [
                'required',
                Rule::in([
                    'pending',
                    'paid',
                    'failed',
                    'refunded'
                ])
            ]
        ]);

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        try {
            $payment = DB::transaction(function () use (
                $id,
                $validated
            ) {

                $payment = Payment::whereKey($id)
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    throw new \DomainException(
                        'Payment not found'
                    );
                }

                $oldStatus = $payment->status;
                $newStatus = $validated['status'];

                // Define allowed status transitions
                $allowedTransitions = [
                    'pending' => ['pending', 'paid', 'failed'],
                    'paid' => ['paid', 'refunded'],
                    'failed' => ['failed'],
                    'refunded' => ['refunded']
                ];

                if (!in_array(
                    $newStatus,
                    $allowedTransitions[$oldStatus] ?? []
                )) {
                    throw new \DomainException(
                        'Invalid payment status transition'
                    );
                }

                // Verify that marking paid does not
                // exceed the booking's total amount
                if ($newStatus === 'paid' && $oldStatus !== 'paid') {

                    $booking = Booking::whereKey(
                        $payment->booking_id
                    )
                        ->lockForUpdate()
                        ->first();

                    if (!$booking) {
                        throw new \DomainException(
                            'Booking not found'
                        );
                    }

                    $otherPaid = Payment::where(
                        'booking_id',
                        $booking->id
                    )
                        ->where('id', '!=', $payment->id)
                        ->where('status', 'paid')
                        ->sum('amount');

                    if (
                        (float) $otherPaid +
                        (float) $payment->amount >
                        (float) $booking->total_amount
                    ) {
                        throw new \DomainException(
                            'Verified payments exceed booking total'
                        );
                    }
                }

                $payment->update([
                    'status' => $newStatus,

                    'paid_at' => $newStatus === 'paid'
                        ? ($payment->paid_at ?? now())
                        : null
                ]);

                return $payment->fresh('booking');
            });

            return $this->respond(
                true,
                'Payment status updated successfully',
                $payment
            );

        } catch (\DomainException $e) {

            $code = $e->getMessage() === 'Payment not found'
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
}
