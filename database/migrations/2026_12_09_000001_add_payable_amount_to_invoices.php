<?php

declare(strict_types=1);

use App\Support\Decimal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->decimal('payable_amount', 12, 2)->nullable()->after('total_amount');
        });

        // Preserve historical totals and only subtract discounts that follow the printed total.
        DB::table('invoices')->select(['id', 'total_amount', 'discount_amount', 'json_params'])
            ->orderBy('id')->chunkById(200, function ($invoices): void {
                $lineTotals = DB::table('invoice_items')
                    ->select('invoice_id')
                    ->selectRaw('COUNT(*) AS line_count, SUM(line_total) AS line_total')
                    ->whereIn('invoice_id', $invoices->pluck('id')->all())
                    ->groupBy('invoice_id')->get()->keyBy('invoice_id');

                foreach ($invoices as $invoice) {
                    $total = Decimal::cents($invoice->total_amount);
                    $discount = Decimal::cents($invoice->discount_amount ?? '0');
                    $params = json_decode((string) ($invoice->json_params ?? ''), true);
                    $payment = is_array($params) && is_array($params['payment_details'] ?? null)
                        ? $params['payment_details'] : [];
                    $position = $payment['discount_position'] ?? null;
                    $ticket = $payment['discount_ticket_amount'] ?? null;
                    $lines = $lineTotals->get($invoice->id);
                    $lineAmount = $lines !== null && (int) $lines->line_count > 0
                        ? Decimal::cents($lines->line_total) : null;

                    $hasTicket = false;
                    if (is_string($ticket) || is_int($ticket) || is_float($ticket)) {
                        try {
                            $hasTicket = Decimal::cents($ticket) > 0;
                        } catch (\InvalidArgumentException) {
                            // Old metadata may contain unreadable OCR text; use the line totals instead.
                        }
                    }

                    $matchesBeforeTotal = $lineAmount !== null && abs($lineAmount - $discount - $total) <= 2;
                    $matchesAfterTotal = $lineAmount !== null && abs($lineAmount - $total) <= 2;
                    $afterTotal = $discount > 0 && $discount <= $total && (
                        $position === 'after_total'
                        || ($position !== 'before_total' && ! $matchesBeforeTotal
                            && ($matchesAfterTotal || $hasTicket))
                    );
                    DB::table('invoices')->where('id', $invoice->id)->update([
                        'payable_amount' => Decimal::fromCents($afterTotal ? $total - $discount : $total),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('payable_amount');
        });
    }
};
