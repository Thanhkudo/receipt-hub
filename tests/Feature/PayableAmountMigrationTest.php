<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PayableAmountMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_invoices_are_backfilled_without_double_subtracting_discount(): void
    {
        $company = Company::query()->create(['name' => 'Migration GmbH']);
        $restaurant = Restaurant::query()->create([
            'company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin',
        ]);
        $after = $this->invoice($restaurant->id, '71.14', '5.00', '71.14', ['discount_ticket_amount' => '5.00']);
        $before = $this->invoice($restaurant->id, '8.00', '2.00', '10.00', ['discount_ticket_amount' => '2.00']);

        $migration = require database_path('migrations/2026_12_09_000001_add_payable_amount_to_invoices.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseHas('invoices', ['id' => $after->id, 'total_amount' => '71.14', 'payable_amount' => '66.14']);
        $this->assertDatabaseHas('invoices', ['id' => $before->id, 'total_amount' => '8.00', 'payable_amount' => '8.00']);
    }

    private function invoice(int $restaurantId, string $total, string $discount, string $line, array $payment): Invoice
    {
        $invoice = Invoice::query()->create([
            'restaurant_id' => $restaurantId, 'type' => 'buy', 'status' => 'confirmed',
            'currency' => 'EUR', 'total_amount' => $total, 'discount_amount' => $discount,
            'tax_total' => '0.00', 'image_path' => 'receipts/migration.png',
            'image_hash' => hash('sha256', $total.$discount.$line),
            'json_params' => ['payment_details' => $payment],
        ]);
        $invoice->items()->create([
            'raw_name' => 'Goods', 'quantity' => '1', 'unit_price' => $line,
            'line_total' => $line,
        ]);

        return $invoice;
    }
}
