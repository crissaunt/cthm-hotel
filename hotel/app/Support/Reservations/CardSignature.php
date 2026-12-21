<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The guest's signature on the registration card: drawn on screen, or given on the printed card and confirmed by staff.
 * The drawing is kept on the booking. How it was signed, by whose hand it was recorded and when are in the booking history.
 */
final class CardSignature
{
    public const ACTION = 'card_signed';

    /** How the card was signed => how the booking history says it. */
    private const METHODS = ['screen' => 'On screen', 'paper' => 'On the printed card'];

    private const PNG_PREFIX = 'data:image/png;base64,';

    public function __construct(private readonly History $history, private readonly AuditLogger $audit) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $presence): array
    {
        return [
            'signature' => [$presence, 'nullable', 'array'],
            'signature.method' => ['required_with:signature', 'string', Rule::in(array_keys(self::METHODS))],
            'signature.image' => ['nullable', 'required_if:signature.method,screen', 'string', 'max:400000', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! self::isPng($value)) {
                    $fail('The signature could not be read. Ask the guest to sign again.');
                }
            }],
        ];
    }

    /**
     * @param  object  $stay  With id and code.
     * @param  array{method: string, image?: ?string}  $signature
     */
    public function save(Property $property, object $stay, array $signature, ?int $userId): void
    {
        DB::table('reservations')->where('id', $stay->id)->update([
            // A paper signature replaces an earlier drawing, so the card never shows one that no longer applies.
            'precheckin_signature' => $signature['method'] === 'screen' ? $signature['image'] : null,
            'updated_at' => now(),
        ]);
        $this->history->record($property, (int) $stay->id, self::ACTION, null, null, ['reason' => self::METHODS[$signature['method']], 'user_id' => $userId]);
        $this->audit->record('reservation.card_signed', null, ['code' => $stay->code, 'method' => $signature['method']], $property);
    }

    /**
     * @return array{method: string, image: ?string, by: ?string, at: string}|null
     */
    public static function latest(int $reservationId): ?array
    {
        $row = DB::table('reservation_changes')
            ->join('reservations', 'reservations.id', '=', 'reservation_changes.reservation_id')
            ->leftJoin('users', 'users.id', '=', 'reservation_changes.user_id')
            ->where('reservation_changes.reservation_id', $reservationId)
            ->where('reservation_changes.action', self::ACTION)
            ->orderByDesc('reservation_changes.id')
            ->first(['reservation_changes.reason', 'reservation_changes.created_at', 'reservations.precheckin_signature', 'users.name']);

        return $row === null ? null : [
            'method' => (string) (array_search($row->reason, self::METHODS, true) ?: 'paper'),
            'image' => $row->precheckin_signature,
            'by' => $row->name,
            'at' => (string) $row->created_at,
        ];
    }

    private static function isPng(string $value): bool
    {
        if (! str_starts_with($value, self::PNG_PREFIX)) {
            return false;
        }

        $bytes = base64_decode(substr($value, strlen(self::PNG_PREFIX)), true);
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);

        return $size !== false && $size[2] === IMAGETYPE_PNG;
    }
}
