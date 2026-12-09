<?php

namespace Tests\Unit;

use App\Services\WhatsApp\SupabaseStoreGateway;
use PHPUnit\Framework\TestCase;

/**
 * 42 live stores means 42 records entered by 42 different people. The wa_id a
 * store must receive its orders on has to survive every shape they typed.
 */
class StorePhoneNumberTest extends TestCase
{
    private function gateway(): SupabaseStoreGateway
    {
        // No constructor and no framework: the normaliser is pure.
        return new SupabaseStoreGateway;
    }

    public function test_national_format_with_leading_zero(): void
    {
        $this->assertSame('2348158286352', $this->gateway()->toWaId('08158286352'));
    }

    public function test_national_format_without_the_leading_zero(): void
    {
        $this->assertSame('2348158286352', $this->gateway()->toWaId('8158286352'));
    }

    public function test_country_code_with_plus_and_spaces(): void
    {
        $this->assertSame('2348158286352', $this->gateway()->toWaId('+234 815 828 6352'));
    }

    public function test_country_code_with_dashes(): void
    {
        $this->assertSame('2348158286352', $this->gateway()->toWaId('234-815-828-6352'));
    }

    public function test_a_cell_holding_two_numbers_uses_the_first(): void
    {
        $this->assertSame('2348158286352', $this->gateway()->toWaId('08158286352 / 08031234567'));
    }

    public function test_other_nigerian_prefixes_are_kept(): void
    {
        $this->assertSame('2347031234567', $this->gateway()->toWaId('0703 123 4567'));
        $this->assertSame('2349012345678', $this->gateway()->toWaId('09012345678'));
    }

    public function test_country_coded_landline_is_passed_through_not_guessed(): void
    {
        $this->assertSame('2345412345678', $this->gateway()->toWaId('+234 54 1234 5678'));
    }

    public function test_a_truncated_number_is_refused_rather_than_mis_dialled(): void
    {
        // 10 digits starting 0 with a digit missing: normalising it would send a
        // customer's address to a stranger.
        $this->assertNull($this->gateway()->toWaId('0803123456'));
    }

    public function test_junk_and_empty_are_refused(): void
    {
        $this->assertNull($this->gateway()->toWaId(null));
        $this->assertNull($this->gateway()->toWaId(''));
        $this->assertNull($this->gateway()->toWaId('not a phone'));
    }

    public function test_a_foreign_number_is_not_silently_treated_as_nigerian(): void
    {
        // UK mobile: no Nigerian pattern, and not 234-prefixed.
        $this->assertNull($this->gateway()->toWaId('+44 7700 900123'));
    }
}
