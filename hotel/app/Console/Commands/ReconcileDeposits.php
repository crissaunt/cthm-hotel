<?php

namespace App\Console\Commands;

use App\Models\Property;
use App\Support\Folio\DepositReconciliation;
use Illuminate\Console\Command;

/**
 * Reports, and on request moves, security deposits that were recorded as folio payments.
 */
class ReconcileDeposits extends Command
{
    protected $signature = 'folios:reconcile-deposits
        {--property= : Short code of one hotel}
        {--apply : Move the rows marked "move". Without this nothing is changed}
        {--payment=* : Only these folio payment ids (with --apply)}';

    protected $description = 'Report security deposits recorded as folio payments, and move the safe ones to the deposit ledger';

    public function handle(DepositReconciliation $reconciliation): int
    {
        $property = $this->option('property') !== null
            ? Property::query()->where('short_code', $this->option('property'))->firstOrFail()
            : null;

        $report = $reconciliation->inspect($property);

        if ($report === []) {
            $this->info('No security deposits are recorded as folio payments. Nothing to reconcile.');

            return self::SUCCESS;
        }

        $this->table(
            ['Payment', 'Hotel', 'Folio', 'Booking', 'Stay', 'Folio status', 'Date', 'Mode', 'Amount', 'Balance now', 'Balance after', 'Action', 'Why'],
            array_map(fn (array $row): array => array_values($row), $report),
        );

        $moves = count(array_filter($report, fn (array $row): bool => $row['action'] === 'move'));
        $this->line(sprintf('%d row(s): %d can be moved, %d need a person to review. Rows to review are never changed.', count($report), $moves, count($report) - $moves));

        if (! $this->option('apply')) {
            $this->comment('Nothing was changed. Run again with --apply to move the rows marked "move".');

            return self::SUCCESS;
        }

        $ids = $this->option('payment') === [] ? null : array_map('intval', $this->option('payment'));
        $moved = $reconciliation->apply($property, $ids);
        $this->info(count($moved).' deposit(s) moved to the deposit ledger: folio payment '.(implode(', ', $moved) ?: 'none').'.');

        return self::SUCCESS;
    }
}
