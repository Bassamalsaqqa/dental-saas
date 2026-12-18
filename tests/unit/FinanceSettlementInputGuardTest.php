<?php

namespace Tests\unit;

use App\Controllers\Finance;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;

final class FinanceSettlementInputGuardTest extends CIUnitTestCase
{
    private function invokeSettlementInput(array $posted): void
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getPost')->willReturnCallback(static fn ($key = null) => $posted[$key] ?? null);
        $controller = (new \ReflectionClass(Finance::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        $method = new \ReflectionMethod($controller, 'normalizeFinanceSettlementInput');
        $method->invoke($controller, ['payment_method' => 'cash'], 100.0);
    }

    public function testMalformedAmountsAreRejectedBeforeAnySettingsQuery(): void
    {
        foreach (['10garbage', '1e999', INF, NAN, ['nested'], -1, 0] as $amount) {
            try {
                $this->invokeSettlementInput(['amount_original' => $amount]);
                $this->fail('Malformed or nonpositive cash input was accepted.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('Settlement amount', $e->getMessage());
            }
        }
    }

    public function testMalformedMethodsAreRejectedBeforeAnySettingsQuery(): void
    {
        foreach (['crypto', ['cash'], [], '0', 0, false] as $method) {
            try {
                $this->invokeSettlementInput(['amount_original' => '10.00', 'payment_method' => $method]);
                $this->fail('Unsupported payment method was accepted.');
            } catch (\DomainException $e) {
                $this->assertSame('Invalid payment method.', $e->getMessage());
            }
        }
    }

    public function testMalformedExchangeRatesAreRejectedBeforeAnySettingsQuery(): void
    {
        foreach (['3garbage', '1e999', INF, ['rate'], -1, 0] as $rate) {
            try {
                $this->invokeSettlementInput(['amount_original' => '10.00', 'exchange_rate' => $rate]);
                $this->fail('Malformed or nonpositive rate was accepted.');
            } catch (\DomainException $e) {
                $this->assertSame('Exchange rate must be a finite positive number.', $e->getMessage());
            }
        }
    }

    public function testLinkedRefundAndVoidRetainTheFinalCent(): void
    {
        foreach ([[0.30, 0.10, 0.20], [4.11, 4.10, 0.01], [3.00, 3.00, 0.00],
            [3.00, 3.01, 0.00], [10000000000.01, 10000000000.00, 0.01]] as [$paid, $reversed, $expected]) {
            $this->assertSame($expected, \App\Models\FinancePaymentModel::receiptRemaining($paid, $reversed));
        }
    }

    public function testReversibleReceiptsRespectBothCaps(): void
    {
        $entries = [
            ['id'=>1, 'type'=>'payment', 'amount'=>'20.00', 'payment_date'=>'2026-12-01'],
            ['id'=>2, 'type'=>'refund', 'amount'=>'3.50', 'related_payment_id'=>1],
            ['id'=>3, 'type'=>'adjustment', 'amount'=>'5.00'],
        ];
        $preview = static fn($rows, $cap) => \App\Models\FinancePaymentModel::reversibleReceipts($rows, $cap);
        self::assertSame([1=>['amount'=>'16.50', 'date'=>'2026-12-01']], $preview($entries, 25));
        self::assertSame('4.01', $preview($entries, 4.01)[1]['amount']);
        self::assertSame([], $preview($entries, 0));
        $entries[] = ['id'=>4, 'type'=>'void', 'amount'=>'16.50', 'related_payment_id'=>1];
        self::assertSame([], $preview($entries, 10));
    }

    public function testConversionUsesReceiptRatePrecision(): void
    {
        $rate = new \ReflectionMethod(Finance::class, 'settlementRate');
        $this->assertSame(75000.0, round(25000 * $rate->invoke(null, 3.0000004), 2));
        $this->assertSame(3.000001, $rate->invoke(null, 3.0000005));
        $this->expectException(\DomainException::class);
        $rate->invoke(null, 0.0000004);
    }

    private function document(float $amount, string $rate, bool $base, string $tax = '0', string $discount = '0'): array
    {
        $posted = ['exchange_rate' => $rate, 'tax_percentage' => $tax, 'discount_amount' => $discount];
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getPost')->willReturnCallback(static fn ($key) => $posted[$key] ?? null);
        $controller = (new \ReflectionClass(Finance::class))->newInstanceWithoutConstructor();
        $model = (new \ReflectionClass(\App\Models\FinanceModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        (new \ReflectionProperty($controller, 'financeModel'))->setValue($controller, $model);
        return (new \ReflectionMethod($controller, 'documentTotals'))->invoke($controller, $amount, $base);
    }

    public function testDocumentAndReceiptUseTheSameRoundedConversion(): void
    {
        foreach (['3.0000004', '2.9999996', '3.123456', '0.004999', '1e2'] as $input) {
            foreach (['document', 'receipt'] as $type) {
                try {
                    if ($type === 'document') {
                        $this->document(25000.0, $input, false);
                    } else {
                        $this->invokeSettlementInput(['amount_original'=>'1.00', 'exchange_rate'=>$input]);
                    }
                    self::fail('Fresh rate was accepted');
                } catch (\DomainException $e) {
                    self::assertSame(lang('Finance.invalidDocumentRate'), $e->getMessage());
                }
            }
        }
        self::assertSame('3.46', \App\Services\FinanceWebMoney::rate('3.456789'));
        self::assertSame(lang('Finance.rateBelowCent'), \App\Services\FinanceWebMoney::rate('0.004999'));
        self::assertSame('', \App\Services\FinanceWebMoney::rate(null));
        self::assertSame(346.0, $this->document(100, '3.46', false)[2]);
        $this->assertSame([1.04, 3.6, 3.74, 0.0, 10.0, 0.37, 4.11], $this->document(1.04, '3.60', false, '10'));
    }

    public function testConvertedCentsAndTaxRoundSeparatelyWithinStorageBounds(): void
    {
        self::assertSame(18.87, $this->document(17.15, '1', true, '10')[6]);
        self::assertSame(1502.66, $this->document(6223.84, '1', true, '5', '4792.74')[6]);
        foreach ([[5000, '3.000031', 15000.16], [20005303.03, '3.000033', 60016569.26]] as [$original, $rate, $expected]) {
            self::assertSame($expected, \App\Models\FinanceModel::convertedAmount($original, (float) $rate));
            $api = \App\Services\FinanceApiMutationService::moneyFields('ILS', [
                'currency' => 'USD', 'exchange_rate' => $rate, 'amount_original' => $original,
            ]);
            self::assertSame($expected, $api['amount']);
        }
        self::assertSame(99999999.99, $this->document(90909090.90, '1', true, '10')[6]);
        $this->expectException(\InvalidArgumentException::class);
        $this->document(90000000, '1', true, '20');
    }

    public function testClinicCurrencyCannotBeMultipliedByAForeignRate(): void
    {
        $this->assertSame(100.0, $this->document(100.0, '', true)[6]);
        $this->expectException(\DomainException::class);
        $this->document(100.0, '2', true);
    }

    public function testApiCreationAndPartialEditsUsePostedCurrencyAndRatePrecision(): void
    {
        $normalize = \App\Services\FinanceApiMutationService::moneyFields(...);
        self::assertSame('USD', $normalize('USD', ['amount' => 15])['currency']);
        $foreign = $normalize('ILS', ['currency' => 'USD', 'amount_original' => 1.04, 'exchange_rate' => 3.60]);
        self::assertSame(3.74, $foreign['amount']);
        self::assertSame(7.2, $normalize('ILS', ['amount_original' => 2], $foreign)['amount']);
        self::assertSame(3.12, $normalize('ILS', ['exchange_rate' => 3], $foreign)['amount']);
        foreach ([
            [['currency' => 'USD', 'amount' => 20], []],
            [['amount' => 20, 'exchange_rate' => 2], []],
            [['amount' => 20, 'amount_original' => 21], []],
            [['amount' => 0.01], $foreign],
            [['amount' => 5], ['amount' => 2, 'currency' => null]],
            [['currency' => 'ILS', 'exchange_rate' => 2, 'amount_original' => 5], $foreign],
            [['amount_original' => 1, 'exchange_rate' => 0.0000001], $foreign],
        ] as [$input, $existing]) {
            try {
                $normalize('ILS', $input, $existing);
                self::fail('Invalid FX terms were accepted.');
            } catch (\App\Services\FinanceValidationException $error) {
                self::assertNotEmpty($error->getErrors());
            }
        }
    }
}
