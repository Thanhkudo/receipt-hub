<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Decimal;
use PHPUnit\Framework\TestCase;

final class DecimalTest extends TestCase
{
    public function test_german_and_vietnamese_amounts_round_to_exact_cents(): void
    {
        $this->assertSame('1234.56', Decimal::normalize('1.234,56 €'));
        $this->assertSame('33.12', Decimal::normalize('33,12 EUR'));
        $this->assertSame('7.00', Decimal::normalize('7%'));
        $this->assertSame('19.00', Decimal::normalize('19,0 %'));
        $this->assertSame('1234.56', Decimal::normalize('1,234.56'));
        $this->assertSame('-0.50', Decimal::normalize('-0,50'));
        $this->assertSame('2.400', Decimal::normalize('2,4', 3));
        $this->assertSame(239, Decimal::cents('2,39'));
        $this->assertSame('-1.47', Decimal::fromCents(-147));
    }
}
