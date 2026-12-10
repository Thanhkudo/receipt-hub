<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Vision\Providers\GeminiVisionReceiptProvider;
use App\Services\Vision\VisionManager;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class VisionProviderTest extends TestCase
{
    public function test_gemini_sends_image_and_json_schema_and_parses_response(): void
    {
        config()->set('vision.gemini.api_key', 'test-key');
        config()->set('vision.gemini.model', 'gemini-2.5-flash');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->payload())]]]]],
        ])]);
        $result = app(GeminiVisionReceiptProvider::class)->analyze('image bytes', 'image/png', 'read receipt');
        $this->assertSame('Original text', $result->rawText);
        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return str_contains($request->url(), 'gemini-2.5-flash:generateContent')
                && $body['contents'][0]['parts'][1]['inlineData']['data'] === base64_encode('image bytes')
                && $body['generationConfig']['responseMimeType'] === 'application/json'
                && $body['generationConfig']['responseJsonSchema']['properties']['raw_text']['type'] === 'string';
        });
    }

    public function test_gemini_skips_thought_parts(): void
    {
        config()->set('vision.gemini.api_key', 'test-key');
        config()->set('vision.gemini.model', 'gemini-3.5-flash-lite');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [
                ['thought' => true, 'text' => 'internal reasoning'],
                ['text' => json_encode($this->payload())],
            ]]]],
        ])]);
        $result = app(GeminiVisionReceiptProvider::class)->analyze('image bytes', 'image/png', 'read receipt');
        $this->assertSame('Original text', $result->rawText);
    }

    public function test_gemini_surfaces_friendly_vietnamese_error_message_on_failure(): void
    {
        config()->set('vision.gemini.api_key', 'test-key');
        config()->set('vision.gemini.model', 'gemini-3.5-flash-lite');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['code' => 503, 'message' => 'Model overloaded'],
        ], 503)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Hệ thống AI đang quá tải tạm thời. Vui lòng thử quét lại sau ít giây.');
        app(GeminiVisionReceiptProvider::class)->analyze('image bytes', 'image/png', 'read receipt');
    }

    public function test_openai_sends_responses_schema_and_parses_output_text(): void
    {
        config()->set('vision.openai.api_key', 'test-key');
        config()->set('vision.driver', 'openai');
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($this->payload())]]]],
        ])]);
        $result = app(VisionManager::class)->driver()->analyze('image bytes', 'image/jpeg', 'read receipt');
        $this->assertSame('openai', app(VisionManager::class)->driver()->name());
        $this->assertSame('Original text', $result->rawText);
        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $body['text']['format']['type'] === 'json_schema'
                && $body['text']['format']['strict'] === true
                && $body['input'][0]['content'][1]['type'] === 'input_image'
                && str_starts_with($body['input'][0]['content'][1]['image_url'], 'data:image/jpeg;base64,');
        });
    }

    public function test_veryfi_sends_credentials_and_parses_german_kassenbon(): void
    {
        config()->set('vision.driver', 'veryfi');
        config()->set('vision.veryfi.client_id', 'vrfClient123');
        config()->set('vision.veryfi.username', 'demo.user');
        config()->set('vision.veryfi.api_key', 'veryfi-secret-key');
        config()->set('vision.veryfi.auto_delete', true);

        $manager = app(VisionManager::class);
        $this->assertTrue($manager->isConfigured('veryfi'));
        $this->assertSame('veryfi', $manager->driver()->name());
        $this->assertSame('veryfi-ocr-v8', $manager->driver()->model());

        $rawText = <<<'TEXT'
Marktkauf 7302 Wilhelmshaven
Flutstr. 94
26388 Wilhelmshaven
G&G Taschentü 1,65 x 2 3,30 B
Bio E.Reg.Peter.TO 1,49 A
SUMME € 71,14
Discount-Ticket € 5,00
Bar € 70,00
Rückgeld
Bar € -3,86
0010665241026001008060
Datum Uhrzeit Pos Bed Bon
24.10.26 14:46 001 036 8060
Steuernummer: DE266067317
TSE Transaktionsnummer: 5325767
TEXT;

        Http::fake([
            'api.veryfi.com/api/v8/partner/documents*' => Http::response([
                'id' => 987654321,
                'ocr_text' => $rawText,
                'date' => '2026-10-24 14:46:00',
                'currency_code' => 'EUR',
                'subtotal' => 60.67,
                'tax' => 10.27,
                'discount' => 5.00,
                'total' => 71.14,
                'invoice_number' => '8060',
                'vendor' => [
                    'name' => 'Marktkauf 7302 Wilhelmshaven',
                    'address' => "Flutstr. 94\n26388 Wilhelmshaven",
                    'vat_number' => 'DE266067317',
                ],
                'payment' => ['type' => 'cash'],
                'barcodes' => [['data' => '0010665241026001008060', 'type' => 'CODE128']],
                'tax_lines' => [
                    ['name' => 'A', 'rate' => 7.0, 'base' => 8.84, 'total' => 0.62],
                    ['name' => 'B', 'rate' => 19.0, 'base' => 51.83, 'total' => 9.65],
                ],
                'line_items' => [
                    [
                        'description' => 'G&G Taschentü',
                        'normalized_description' => 'Taschentücher',
                        'category' => 'Đồ gia dụng',
                        'quantity' => 2.0,
                        'unit_of_measure' => 'pcs',
                        'price' => 1.65,
                        'total' => 3.30,
                        'tax_rate' => 19.0,
                        'text' => 'G&G Taschentü 1,65 x 2 3,30 B',
                    ],
                    [
                        'description' => 'Bio E.Reg.Peter.TO',
                        'normalized_description' => 'Bio Petersilie',
                        'quantity' => 1.0,
                        'total' => 1.49,
                        'text' => 'Bio E.Reg.Peter.TO 1,49 A',
                    ],
                    [
                        'description' => 'Discount-Ticket',
                        'type' => 'discount',
                        'total' => -5.00,
                    ],
                ],
            ], 201),
        ]);

        $result = $manager->driver()->analyze('veryfi-binary-bytes', 'image/jpeg', 'ignored-by-veryfi');

        $this->assertSame('Marktkauf 7302 Wilhelmshaven', $result->supplierName);
        $this->assertSame('Flutstr. 94, 26388 Wilhelmshaven', $result->supplierAddress);
        $this->assertSame('DE266067317', $result->supplierTaxId);
        $this->assertSame('2026-10-24 14:46:00', $result->issuedAt);
        $this->assertSame('EUR', $result->currency);
        $this->assertTrue($result->isTaxable);
        $this->assertSame('71.14', $result->totalAmount);
        $this->assertSame('5.00', $result->discountAmount);
        $this->assertSame('0010665241026001008060', $result->receiptCode);
        $this->assertSame('001', $result->tseInfo['pos_terminal']);
        $this->assertSame('036', $result->tseInfo['cashier_code']);
        $this->assertSame('8060', $result->tseInfo['bon_number']);
        $this->assertSame('5325767', $result->tseInfo['tse_transaction_number']);
        $this->assertSame('cash', $result->paymentDetails['method']);
        $this->assertSame('70.00', $result->paymentDetails['cash_given']);
        $this->assertSame('-3.86', $result->paymentDetails['change_amount']);
        $this->assertCount(2, $result->items);
        $this->assertSame('G&G Taschentü', $result->items[0]->rawName);
        $this->assertSame('G&G Taschentü', $result->items[0]->normalizedName);
        $this->assertSame('19.00', $result->items[0]->taxRate);
        $this->assertSame('Bio E.Reg.Peter.TO', $result->items[1]->rawName);
        $this->assertSame('Bio E.Reg.Peter.TO', $result->items[1]->normalizedName);
        $this->assertSame('7.00', $result->items[1]->taxRate);
        $this->assertSame('1.49', $result->items[1]->unitPrice);

        Http::assertSent(function ($req): bool {
            $body = $req->data();

            return $req->method() === 'POST'
                && $req->url() === 'https://api.veryfi.com/api/v8/partner/documents/'
                && $req->hasHeader('CLIENT-ID', 'vrfClient123')
                && $req->hasHeader('AUTHORIZATION', 'apikey demo.user:veryfi-secret-key')
                && $body['file_name'] === 'receipt.jpg'
                && $body['file_data'] === base64_encode('veryfi-binary-bytes')
                && $body['auto_delete'] === true;
        });
    }

    public function test_veryfi_config_check_and_friendly_vietnamese_quota_error(): void
    {
        config()->set('vision.driver', 'veryfi');
        config()->set('vision.veryfi.client_id', 'vrfClient123');
        config()->set('vision.veryfi.username', '');
        config()->set('vision.veryfi.api_key', 'secret');
        $this->assertFalse(app(VisionManager::class)->isConfigured('veryfi'));

        config()->set('vision.veryfi.username', 'demo.user');
        Http::fake([
            'api.veryfi.com/*' => Http::response([
                'error' => 'Monthly document limit exceeded',
            ], 429),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Đã chạm giới hạn lượt quét gói Veryfi Free (100 hóa đơn/tháng)');
        app(VisionManager::class)->driver()->analyze('bytes', 'image/jpeg', 'prompt');
    }

    public function test_veryfi_normalizes_vat_inclusive_brutto_subtotal_and_maps_item_tax_rates_from_legend(): void
    {
        config()->set('vision.driver', 'veryfi');
        config()->set('vision.veryfi.client_id', 'vrfClient123');
        config()->set('vision.veryfi.username', 'demo.user');
        config()->set('vision.veryfi.api_key', 'veryfi-secret-key');

        $rawText = <<<'TEXT'
Marktkauf 7302 Wilhelmshaven
Bio E.Reg.Peter.TO 1,49 A
G&G Taschentü 1,65 € x 2 3,30 B
SUMME € 71,14
Discount-Ticket € 5,00
Bar € 70,00
Rückgeld Bar € -3,86
MwSt NETTO MwSt UMSATZ
A 7% 8,84 0,62 9,46
B 19% 51,83 9,85 61,68
TEXT;

        // Reproduces exact Veryfi German receipt behavior: subtotal == total (71.14 Brutto) and tax_lines[].name == null.
        Http::fake([
            'api.veryfi.com/api/v8/partner/documents*' => Http::response([
                'ocr_text' => $rawText,
                'currency_code' => 'EUR',
                'subtotal' => 71.14,
                'tax' => 10.47,
                'discount' => 5.00,
                'total' => 71.14,
                'vendor' => ['name' => 'Marktkauf 7302 Wilhelmshaven'],
                'tax_lines' => [
                    ['name' => null, 'rate' => 7.0, 'base' => 8.84, 'total' => 0.62],
                    ['name' => null, 'rate' => 19.0, 'base' => 51.83, 'total' => 9.85],
                ],
                'line_items' => [
                    ['description' => 'Bio E.Reg.Peter.TO', 'quantity' => 1, 'price' => 1.49, 'total' => 1.49, 'text' => 'Bio E.Reg.Peter.TO 1,49 A'],
                    ['description' => 'G&G Taschentü', 'quantity' => 2, 'price' => 1.65, 'total' => 3.30, 'text' => 'G&G Taschentü 1,65 € x 2 3,30 B'],
                ],
            ], 201),
        ]);

        $result = app(VisionManager::class)->driver()->analyze('bytes', 'image/jpeg', 'prompt');

        $this->assertSame('60.67', $result->subtotalNet);
        $this->assertSame('10.47', $result->taxTotal);
        $this->assertSame('71.14', $result->totalAmount);
        $this->assertSame('A', $result->taxBreakdown[0]['code']);
        $this->assertSame('B', $result->taxBreakdown[1]['code']);
        $this->assertSame('7.00', $result->items[0]->taxRate);
        $this->assertSame('19.00', $result->items[1]->taxRate);
    }

    public function test_mindee_v1_predicts_and_parses_german_kassenbon(): void
    {
        config()->set('vision.driver', 'mindee');
        config()->set('vision.mindee.api_key', 'mindee-v1-secret');
        config()->set('vision.mindee.model_id', '');

        $manager = app(VisionManager::class);
        $this->assertTrue($manager->isConfigured('mindee'));
        $this->assertSame('mindee', $manager->driver()->name());
        $this->assertSame('expense_receipts-v5', $manager->driver()->model());

        $rawText = <<<'TEXT'
Marktkauf 7302 Wilhelmshaven
Flutstr. 94
26388 Wilhelmshaven
Bio E.Reg.Peter.TO 1,49 A
G&G Taschentü 1,65 € x 2 3,30 B
SUMME € 71,14
Discount-Ticket € 5,00
Bar € 70,00
Rückgeld Bar € -3,86
MwSt NETTO MwSt UMSATZ
A 7% 8,84 0,62 9,46
B 19% 51,83 9,85 61,68
0010665241026001008060
Datum Uhrzeit Pos Bed Bon
24.10.26 14:46 001 036 8060
Steuernummer: DE266067317
TSE Transaktionsnummer: 5325767
TEXT;

        Http::fake([
            'api.mindee.net/v1/products/mindee/expense_receipts/v5/predict*' => Http::response([
                'document' => [
                    'inference' => [
                        'extras' => ['full_text_ocr' => ['content' => $rawText]],
                        'prediction' => [
                            'supplier_name' => ['value' => 'Marktkauf 7302 Wilhelmshaven'],
                            'supplier_address' => ['value' => "Flutstr. 94\n26388 Wilhelmshaven"],
                            'date' => ['value' => '2026-10-24'],
                            'time' => ['value' => '14:46'],
                            'locale' => ['currency' => 'EUR'],
                            'total_net' => ['value' => 71.14],
                            'total_tax' => ['value' => 10.47],
                            'total_amount' => ['value' => 71.14],
                            'taxes' => [
                                ['rate' => 7.0, 'value' => 0.62],
                                ['rate' => 19.0, 'value' => 9.85],
                            ],
                            'line_items' => [
                                ['description' => 'Bio E.Reg.Peter.TO A', 'quantity' => 1, 'unit_price' => 1.49, 'total_amount' => 1.49],
                                ['description' => 'G&G Taschentü B', 'quantity' => 2, 'unit_price' => 1.65, 'total_amount' => 3.30],
                            ],
                        ],
                    ],
                ],
            ], 201),
        ]);

        $result = $manager->driver()->analyze('mindee-v1-bytes', 'image/jpeg', 'ignored');

        $this->assertSame('Marktkauf 7302 Wilhelmshaven', $result->supplierName);
        $this->assertSame('DE266067317', $result->supplierTaxId);
        $this->assertSame('2026-10-24 14:46:00', $result->issuedAt);
        $this->assertSame('60.67', $result->subtotalNet);
        $this->assertSame('10.47', $result->taxTotal);
        $this->assertSame('71.14', $result->totalAmount);
        $this->assertSame('5.00', $result->discountAmount);
        $this->assertSame('001', $result->tseInfo['pos_terminal']);
        $this->assertSame('036', $result->tseInfo['cashier_code']);
        $this->assertSame('8060', $result->tseInfo['bon_number']);
        $this->assertSame('cash', $result->paymentDetails['method']);
        $this->assertSame('70.00', $result->paymentDetails['cash_given']);
        $this->assertSame('-3.86', $result->paymentDetails['change_amount']);
        $this->assertSame('7.00', $result->items[0]->taxRate);
        $this->assertSame('19.00', $result->items[1]->taxRate);

        Http::assertSent(fn ($req): bool => $req->method() === 'POST'
            && str_contains($req->url(), 'api.mindee.net/v1/products/mindee/expense_receipts/v5/predict')
            && $req->hasHeader('Authorization', 'Token mindee-v1-secret'));
    }

    public function test_mindee_v2_enqueues_polls_and_parses_v2_result_fields(): void
    {
        config()->set('vision.driver', 'mindee');
        config()->set('vision.mindee.api_key', 'mindee-v2-secret');
        config()->set('vision.mindee.model_id', '11111111-2222-3333-4444-555555555555');

        $manager = app(VisionManager::class);
        $this->assertSame('mindee-v2:11111111-2222-3333-4444-555555555555', $manager->driver()->model());

        $statusUrl = 'https://api-v2.mindee.net/v2/jobs/job-999';
        $resultUrl = 'https://api-v2.mindee.net/v2/inferences/inf-999';

        Http::fake([
            'api-v2.mindee.net/v2/products/extraction/enqueue*' => Http::response([
                'job' => [
                    'id' => 'job-999',
                    'status' => 'Waiting',
                    'polling_url' => $statusUrl,
                    'result_url' => $resultUrl,
                ],
            ], 202),
            'api-v2.mindee.net/v2/jobs/job-999*' => Http::sequence()
                ->push(['job' => ['id' => 'job-999', 'status' => 'Processing']], 200)
                ->push(['job' => ['id' => 'job-999', 'status' => 'Processed', 'result_url' => $resultUrl]], 200),
            'api-v2.mindee.net/v2/inferences/inf-999*' => Http::response([
                'inference' => [
                    'result' => [
                        'raw_text' => ['pages' => [['content' => "Marktkauf\nPos Bed Bon\n008 019 8402\nBar 40,00\nRückgeld -6,88"]]],
                        'fields' => [
                            'supplier_name' => ['value' => 'Marktkauf 7302 Wilhelmshaven'],
                            'date' => ['value' => '2026-12-03'],
                            'time' => ['value' => '14:46:00'],
                            'locale' => ['fields' => ['currency' => ['value' => 'EUR']]],
                            'total_net' => ['value' => 30.95],
                            'total_tax' => ['value' => 2.17],
                            'total_amount' => ['value' => 33.12],
                            'line_items' => [
                                'items' => [
                                    ['fields' => [
                                        'description' => ['value' => 'G&G Paprika M'],
                                        'quantity' => ['value' => 2],
                                        'unit_price' => ['value' => 2.39],
                                        'total_amount' => ['value' => 4.78],
                                        'tax_rate' => ['value' => 7.0],
                                    ]],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = $manager->driver()->analyze('mindee-v2-bytes', 'image/png', 'ignored');

        $this->assertSame('Marktkauf 7302 Wilhelmshaven', $result->supplierName);
        $this->assertSame('2026-12-03 14:46:00', $result->issuedAt);
        $this->assertSame('30.95', $result->subtotalNet);
        $this->assertSame('2.17', $result->taxTotal);
        $this->assertSame('33.12', $result->totalAmount);
        $this->assertSame('008', $result->tseInfo['pos_terminal']);
        $this->assertSame('019', $result->tseInfo['cashier_code']);
        $this->assertSame('8402', $result->tseInfo['bon_number']);
        $this->assertSame('cash', $result->paymentDetails['method']);
        $this->assertCount(1, $result->items);
        $this->assertSame('G&G Paprika M', $result->items[0]->rawName);
        $this->assertSame('7.00', $result->items[0]->taxRate);

        Http::assertSent(fn ($req): bool => $req->method() === 'POST'
            && str_contains($req->url(), 'api-v2.mindee.net/v2/products/extraction/enqueue')
            && $req->hasHeader('Authorization', 'mindee-v2-secret'));
    }

    public function test_tabscanner_processes_polls_token_and_parses_german_kassenbon(): void
    {
        config()->set('vision.driver', 'tabscanner');
        config()->set('vision.tabscanner.api_key', 'tabscanner-secret');
        config()->set('vision.tabscanner.region', 'de');

        $manager = app(VisionManager::class);
        $this->assertTrue($manager->isConfigured('tabscanner'));
        $this->assertSame('tabscanner', $manager->driver()->name());
        $this->assertSame('tabscanner-v2', $manager->driver()->model());

        $rawText = <<<'TEXT'
Marktkauf 7302 Wilhelmshaven
Flutstr. 94
26388 Wilhelmshaven
Bio E.Reg.Peter.TO 1,49 A
G&G Taschentü 1,65 € x 2 3,30 B
SUMME € 71,14
Discount-Ticket € 5,00
Bar € 70,00
Rückgeld Bar € -3,86
MwSt NETTO MwSt UMSATZ
A 7% 8,84 0,62 9,46
B 19% 51,83 9,85 61,68
0010665241026001008060
Datum Uhrzeit Pos Bed Bon
24.10.26 14:46 001 036 8060
Steuernummer: DE266067317
TSE Transaktionsnummer: 5325767
TEXT;

        Http::fake([
            'api.tabscanner.com/api/2/process*' => Http::response([
                'success' => true,
                'code' => 200,
                'message' => 'Queued',
                'token' => 'tok-tab-123',
            ], 200),
            'api.tabscanner.com/api/result/tok-tab-123*' => Http::sequence()
                ->push(['status' => 'pending', 'code' => 301], 200)
                ->push([
                    'success' => true,
                    'status' => 'done',
                    'code' => 202,
                    'result' => [
                        'establishment' => 'Marktkauf 7302 Wilhelmshaven',
                        'address' => "Flutstr. 94\n26388 Wilhelmshaven",
                        'dateISO' => '2026-10-24T14:46:00',
                        'currency' => 'EUR',
                        'subTotal' => 71.14,
                        'tax' => 0,
                        'taxes' => [0.62, 9.85],
                        'discount' => 5.00,
                        'total' => 71.14,
                        'cash' => 70.00,
                        'change' => -3.86,
                        'paymentMethod' => 'cash',
                        'rawText' => $rawText,
                        'barcodes' => ['0010665241026001008060'],
                        'lineItems' => [
                            ['desc' => 'Bio E.Reg.Peter.TO A', 'descClean' => 'Bio Petersilie', 'qty' => 1, 'price' => 1.49, 'lineTotal' => 1.49],
                            ['desc' => 'G&G Taschentü B', 'descClean' => 'G&G Taschentücher', 'qty' => 2, 'price' => 1.65, 'lineTotal' => 3.30],
                            ['desc' => 'Discount-Ticket', 'qty' => 1, 'lineTotal' => -5.00],
                        ],
                    ],
                ], 200),
        ]);

        $result = $manager->driver()->analyze('tabscanner-bytes', 'image/jpeg', 'ignored');

        $this->assertSame('Marktkauf 7302 Wilhelmshaven', $result->supplierName);
        $this->assertSame('Flutstr. 94, 26388 Wilhelmshaven', $result->supplierAddress);
        $this->assertSame('DE266067317', $result->supplierTaxId);
        $this->assertSame('2026-10-24 14:46:00', $result->issuedAt);
        $this->assertSame('60.67', $result->subtotalNet);
        $this->assertSame('10.47', $result->taxTotal);
        $this->assertSame('71.14', $result->totalAmount);
        $this->assertSame('5.00', $result->discountAmount);
        $this->assertSame('0010665241026001008060', $result->receiptCode);
        $this->assertSame('001', $result->tseInfo['pos_terminal']);
        $this->assertSame('036', $result->tseInfo['cashier_code']);
        $this->assertSame('8060', $result->tseInfo['bon_number']);
        $this->assertSame('cash', $result->paymentDetails['method']);
        $this->assertSame('70.00', $result->paymentDetails['cash_given']);
        $this->assertSame('-3.86', $result->paymentDetails['change_amount']);
        $this->assertCount(2, $result->items);
        $this->assertSame('Bio E.Reg.Peter.TO', $result->items[0]->rawName);
        $this->assertSame('Bio E.Reg.Peter.TO', $result->items[0]->normalizedName);
        $this->assertSame('7.00', $result->items[0]->taxRate);
        $this->assertSame('G&G Taschentü', $result->items[1]->rawName);
        $this->assertSame('G&G Taschentü', $result->items[1]->normalizedName);
        $this->assertSame('19.00', $result->items[1]->taxRate);

        Http::assertSent(fn ($req): bool => $req->method() === 'POST'
            && str_contains($req->url(), 'api.tabscanner.com/api/2/process')
            && $req->hasHeader('apikey', 'tabscanner-secret'));
    }

    public function test_tabscanner_returns_friendly_vietnamese_error_when_out_of_credits(): void
    {
        config()->set('vision.driver', 'tabscanner');
        config()->set('vision.tabscanner.api_key', 'tabscanner-secret');

        Http::fake([
            'api.tabscanner.com/api/2/process*' => Http::response([
                'success' => false,
                'code' => 402,
                'message' => 'Not enough credits remaining',
            ], 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tài khoản Tabscanner đã hết lượt quét (gói miễn phí 200 lượt/tháng)');
        app(VisionManager::class)->driver()->analyze('bytes', 'image/jpeg', 'prompt');
    }

    public function test_gemini_and_openai_preserve_exact_bill_product_names(): void
    {
        $payload = $this->payload();
        $payload['items'] = [
            [
                'raw_name' => 'G&G Eier BDH',
                'normalized_name' => 'Eier Bodenhaltung',
                'category_name' => 'Trứng & Sữa',
                'category_slug' => 'trung-sua',
                'quantity' => '1',
                'unit' => 'pack',
                'unit_price' => '2.49',
                'tax_code' => 'A',
                'tax_rate' => '7.00',
                'line_total' => '2.49',
            ],
            [
                'raw_name' => 'G&G Taschentü 1,65 € x 2',
                'normalized_name' => 'G&G Taschentücher',
                'category_name' => 'Đồ gia dụng',
                'category_slug' => 'do-gia-dung',
                'quantity' => '2',
                'unit' => 'pcs',
                'unit_price' => '1.65',
                'tax_code' => 'B',
                'tax_rate' => '19.00',
                'line_total' => '3.30',
            ],
        ];

        // Gemini giữ nguyên tên trên bill kể cả khi AI trả normalized_name bị viết lại
        config()->set('vision.gemini.api_key', 'test-key');
        config()->set('vision.gemini.model', 'gemini-2.5-flash');
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]]]],
            ]),
            'api.openai.com/*' => Http::response([
                'status' => 'completed',
                'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($payload)]]]],
            ]),
        ]);

        $geminiResult = app(GeminiVisionReceiptProvider::class)->analyze('img', 'image/png', 'prompt');
        $this->assertSame('G&G Eier BDH', $geminiResult->items[0]->rawName);
        $this->assertSame('G&G Eier BDH', $geminiResult->items[0]->normalizedName);
        $this->assertSame('G&G Taschentü', $geminiResult->items[1]->rawName);
        $this->assertSame('G&G Taschentü', $geminiResult->items[1]->normalizedName);

        // OpenAI cũng giữ nguyên tên trên bill
        config()->set('vision.driver', 'openai');
        config()->set('vision.openai.api_key', 'test-key');
        $openaiResult = app(VisionManager::class)->driver()->analyze('img', 'image/jpeg', 'prompt');
        $this->assertSame('G&G Eier BDH', $openaiResult->items[0]->rawName);
        $this->assertSame('G&G Eier BDH', $openaiResult->items[0]->normalizedName);
        $this->assertSame('G&G Taschentü', $openaiResult->items[1]->rawName);
        $this->assertSame('G&G Taschentü', $openaiResult->items[1]->normalizedName);
    }

    private function payload(): array
    {
        return [
            'raw_text' => 'Original text', 'receipt_code' => 'A', 'supplier' => ['name' => 'Test', 'address' => null, 'tax_id' => null],
            'issued_at' => null, 'currency' => 'EUR', 'is_taxable' => false, 'items' => [],
            'subtotal_net' => '1.00', 'tax_total' => '0', 'discount_amount' => '0', 'total_amount' => '1.00',
            'tax_breakdown' => [], 'payment_details' => ['method' => null, 'cash_given' => null, 'change_amount' => null, 'discount_ticket_amount' => null],
            'tse_info' => ['barcode' => null, 'tse_transaction_number' => null, 'pos_terminal' => null, 'bon_number' => null],
        ];
    }
}
