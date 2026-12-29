<?php

namespace App\Support\Reservations;

use App\Http\Controllers\FrontDesk\FolioController;
use App\Http\Controllers\FrontDesk\ReservationController;
use App\Http\Controllers\FrontDesk\ReservationPayerController;
use App\Http\Controllers\FrontDesk\SecurityDepositController;
use App\Models\Property;
use App\Support\Folio\Folios;
use App\Support\Folio\Payers;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What the desk does to the bill during a check-out: charge the night, change who pays, take money, settle the deposit.
 * The dialog holds these until the last step, then they are all saved with the check-out, or none are.
 *
 * Each one runs through the controller that does it on its own, so the rules, messages and audit entries are the same.
 */
final class CheckOutActions
{
    /** The permission each action needs. Keep in step with the action's own route in routes/api.php. */
    private const PERMISSIONS = [
        'room_night' => 'folio.post',
        'payer' => 'folio.post',
        'payment' => 'folio.post',
        'deposit_refund' => 'deposits.settle',
        'deposit_apply' => 'deposits.settle',
        'deposit_withhold' => 'deposits.withhold',
        'deposit_undo' => 'folio.adjust',
    ];

    public function __construct(private readonly Folios $folios, private readonly Payers $payers) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'actions' => ['sometimes', 'array', 'max:30'],
            'actions.*.type' => ['required', 'string', Rule::in(array_keys(self::PERMISSIONS))],
            'actions.*.data' => ['sometimes', 'array'],
        ];
    }

    /**
     * Runs the actions in the order the desk took them. Call inside a transaction, so a refused one undoes the rest.
     *
     * @param  list<array{type: string, data?: array<string, mixed>}>  $actions
     */
    public function run(Request $request, Property $property, int $reservation, array $actions): void
    {
        foreach ($actions as $action) {
            abort_unless((bool) $request->user()?->hasPermission(self::PERMISSIONS[$action['type']]), Response::HTTP_FORBIDDEN, 'Your account cannot do one of these check-out steps.');

            $data = $action['data'] ?? [];
            $step = Request::create('/', 'POST', $data);
            $step->setUserResolver($request->getUserResolver());

            match ($action['type']) {
                'room_night' => app(ReservationController::class)->chargeRoomNight($step, $property, $reservation),
                'payer' => app(ReservationPayerController::class)->update($step, $property, $reservation),
                'payment' => $this->pay($step, $property, $reservation),
                'deposit_refund' => app(SecurityDepositController::class)->refund($step, $property, $reservation),
                'deposit_apply' => app(SecurityDepositController::class)->apply($step, $property, $reservation),
                'deposit_withhold' => app(SecurityDepositController::class)->withhold($step, $property, $reservation),
                'deposit_undo' => app(SecurityDepositController::class)->reverse($step, $property, $reservation, (int) ($data['transaction'] ?? 0)),
            };
        }
    }

    /**
     * Takes a payment of at most what the guest owes. A guest who is leaving has no later charge for the rest to cover,
     * so a larger amount is a typing mistake.
     */
    private function pay(Request $step, Property $property, int $reservation): void
    {
        $this->folios->openMissing($property, [$reservation]);
        $folio = DB::table('folios')->where('reservation_id', $reservation)->first();
        // The limit below is the stricter one, so the one on the Bills page is not asked too.
        $step->merge(['allow_overpayment' => true]);
        app(FolioController::class)->recordPayment($step, $property, (int) $folio->id);

        $owed = max($this->payers->dueFromGuest($folio), 0);

        if (Money::cents($step->input('amount')) > $owed) {
            throw ValidationException::withMessages(['amount' => $owed === 0
                ? 'The guest owes nothing, so there is no payment to take. Remove the payment if one is listed.'
                : 'The guest owes ₱'.number_format($owed / 100, 2).'. Enter that amount or less.']);
        }
    }
}
