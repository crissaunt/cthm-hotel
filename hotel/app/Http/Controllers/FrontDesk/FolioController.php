<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Folios;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Guest folios: the bill for each booking, with room nights, extra charges and payments.
 */
class FolioController extends Controller
{
    /** Payment modes a cashier can record, as documented on the folio payments table. */
    private const PAYMENT_MODES = ['Cash', 'Foreign Cash', 'Card', 'UPI', 'QRIS', 'Alipay', 'WeChat Pay', 'Bank Transfer', 'OTA Prepaid', 'Company Credit', 'Payment Link', 'Cheque', 'Other'];

    private const PAYMENT_KINDS = ['Payment', 'Advance', 'Security Deposit'];

    /** Charge types a desk user can post by hand. Room nights are posted by the night audit. */
    private const CHARGE_TYPES = ['Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi', 'Early Check-in', 'Late Checkout', 'Early Departure', 'Cleaning Fee', 'Extra Guests', 'Pet Charge', 'Stolen / Damaged Items', 'Misc'];

    /** GST rate in percent for charge types that carry one. Other charge types have none. */
    private const GST_RATES = ['Food & Beverage' => 5.0];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Folios $folios,
    ) {}

    /**
     * Folios of the hotel. A folio is opened for every live booking that does not have one yet.
     */
    public function index(Property $property): JsonResponse
    {
        $this->folios->openMissing($property);

        $folios = DB::table('folios')
            ->leftJoin('reservations', 'reservations.id', '=', 'folios.reservation_id')
            ->where('folios.property_id', $property->getKey())
            ->where(fn ($query) => $query->whereNull('reservations.status')->orWhere('reservations.status', '!=', 'Cancelled'))
            ->orderBy('folios.code')
            ->get(['folios.id', 'folios.code', 'folios.guest_name', 'folios.status', 'folios.reservation_id', 'folios.grand_total', 'folios.payments_total', 'folios.balance']);

        return response()->json(['data' => $folios->map(fn (object $folio): array => [
            'id' => (int) $folio->id,
            'number' => (string) $folio->code,
            'guest' => (string) ($folio->guest_name ?? ''),
            'status' => (string) ($folio->status ?? 'Open'),
            'reservation_id' => $folio->reservation_id !== null ? (int) $folio->reservation_id : null,
            'total' => (float) ($folio->grand_total ?? 0),
            'paid' => (float) ($folio->payments_total ?? 0),
            'balance' => (float) ($folio->balance ?? 0),
        ])->values()->all()]);
    }

    public function show(Property $property, int $folio): JsonResponse
    {
        return response()->json(['data' => $this->detail($property, $this->findFolio($property, $folio))]);
    }

    /**
     * Posts one charge to an open folio. The tax is worked out from the charge type.
     */
    public function postCharge(Request $request, Property $property, int $folio): JsonResponse
    {
        $validated = $request->validate([
            'charge_type' => ['required', 'string', 'in:'.implode(',', self::CHARGE_TYPES)],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'is_alcohol' => ['sometimes', 'boolean'],
        ]);

        $record = $this->findOpenFolio($property, $folio);

        $amount = round((float) $validated['amount'], 2);
        $gstRate = self::GST_RATES[$validated['charge_type']] ?? 0.0;
        $gstAmount = round($amount * $gstRate / 100, 2);

        DB::table('folio_charges')->insert([
            'folio_id' => $record->id,
            'posting_date' => $this->businessDate->current($property)->toDateString(),
            'charge_type' => $validated['charge_type'],
            'description' => $validated['description'],
            'qty' => 1,
            'rate' => $amount,
            'amount' => $amount,
            'gst_rate' => $gstRate,
            'gst_amount' => $gstAmount,
            'total' => round($amount + $gstAmount, 2),
            'auto_posted' => false,
            'is_alcohol' => (bool) ($validated['is_alcohol'] ?? false),
            'reservation_id' => $record->reservation_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->folios->recalculate((int) $record->id);
        $this->audit->record('folio.charge_posted', null, [
            'folio' => $record->code,
            'charge_type' => $validated['charge_type'],
            'amount' => $amount,
        ], $property);

        return response()->json(['data' => $this->detail($property, $this->findFolio($property, $folio))], Response::HTTP_CREATED);
    }

    /**
     * Records a payment against an open folio. Refunds are not recorded here; a negative amount is refused.
     */
    public function recordPayment(Request $request, Property $property, int $folio): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:'.implode(',', self::PAYMENT_MODES)],
            'payment_kind' => ['sometimes', 'string', 'in:'.implode(',', self::PAYMENT_KINDS)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        $record = $this->findOpenFolio($property, $folio);

        DB::table('folio_payments')->insert([
            'folio_id' => $record->id,
            'posting_date' => $this->businessDate->current($property)->toDateString(),
            'payment_kind' => $validated['payment_kind'] ?? 'Payment',
            'mode' => $validated['mode'],
            'amount' => round((float) $validated['amount'], 2),
            'reference' => $validated['reference'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->folios->recalculate((int) $record->id);
        $this->audit->record('folio.payment_recorded', null, [
            'folio' => $record->code,
            'mode' => $validated['mode'],
            'amount' => round((float) $validated['amount'], 2),
        ], $property);

        return response()->json(['data' => $this->detail($property, $this->findFolio($property, $folio))], Response::HTTP_CREATED);
    }

    private function findFolio(Property $property, int $folio): object
    {
        $record = DB::table('folios')
            ->where('property_id', $property->getKey())
            ->where('id', $folio)
            ->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    private function findOpenFolio(Property $property, int $folio): object
    {
        $record = $this->findFolio($property, $folio);

        if (($record->status ?? 'Open') !== 'Open') {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'This folio is closed.');
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Property $property, object $folio): array
    {
        $reservation = $folio->reservation_id !== null
            ? DB::table('reservations')
                ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
                ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
                ->where('reservations.property_id', $property->getKey())
                ->where('reservations.id', $folio->reservation_id)
                ->first(['reservations.code', 'reservations.status', 'reservations.check_in_date', 'reservations.check_out_date', 'reservations.nights', 'reservations.adults', 'room_types.room_type_name', 'rooms.room_number'])
            : null;

        $charges = DB::table('folio_charges')->where('folio_id', $folio->id)->orderBy('posting_date')->orderBy('id')->get();
        $payments = DB::table('folio_payments')->where('folio_id', $folio->id)->orderBy('posting_date')->orderBy('id')->get();

        return [
            'id' => (int) $folio->id,
            'number' => (string) $folio->code,
            'status' => (string) ($folio->status ?? 'Open'),
            'guest' => (string) ($folio->guest_name ?? ''),
            'reservation' => $reservation === null ? null : [
                'ref' => (string) $reservation->code,
                'status' => (string) $reservation->status,
                'room' => (string) ($reservation->room_number ?? $reservation->room_type_name),
                'arrival' => (string) $reservation->check_in_date,
                'departure' => (string) $reservation->check_out_date,
                'nights' => (int) $reservation->nights,
                'adults' => (int) $reservation->adults,
            ],
            'charges' => $charges->map(fn (object $charge): array => [
                'id' => (int) $charge->id,
                'date' => (string) $charge->posting_date,
                'type' => (string) $charge->charge_type,
                'description' => (string) ($charge->description ?? ''),
                'amount' => (float) $charge->amount,
                'gst' => (float) ($charge->gst_amount ?? 0),
                'total' => (float) ($charge->total ?? $charge->amount),
            ])->values()->all(),
            'payments' => $payments->map(fn (object $payment): array => [
                'id' => (int) $payment->id,
                'date' => (string) $payment->posting_date,
                'kind' => (string) $payment->payment_kind,
                'mode' => (string) $payment->mode,
                'reference' => (string) ($payment->reference ?? ''),
                'amount' => (float) $payment->amount,
            ])->values()->all(),
            'totals' => [
                'charges' => round((float) ($folio->charges_total ?? 0), 2),
                'tax' => round((float) ($folio->tax_total ?? 0), 2),
                'grand_total' => round((float) ($folio->grand_total ?? 0), 2),
                'payments' => round((float) ($folio->payments_total ?? 0), 2),
                'balance' => round((float) ($folio->balance ?? 0), 2),
            ],
        ];
    }
}
