<?php

namespace Tests\Unit;

use App\Support\UsState;
use PHPUnit\Framework\TestCase;

class UsStateTest extends TestCase
{
    public function test_full_state_names_become_codes(): void
    {
        $this->assertSame('FL', UsState::toCode('Florida'));
        $this->assertSame('FL', UsState::toCode('  florida '));
        $this->assertSame('NY', UsState::toCode('New   York'));
        $this->assertSame('DC', UsState::toCode('District of Columbia'));
    }

    public function test_codes_are_kept_and_uppercased(): void
    {
        $this->assertSame('FL', UsState::toCode('FL'));
        $this->assertSame('FL', UsState::toCode('fl'));
    }

    public function test_unknown_values_are_left_for_validation(): void
    {
        $this->assertSame('Floridaa', UsState::toCode('Floridaa'));
        $this->assertSame('ZZ', UsState::toCode('ZZ'));
        $this->assertSame('', UsState::toCode(null));
        $this->assertFalse(UsState::isCode('ZZ'));
        $this->assertFalse(UsState::isCode('Florida'));
    }

    public function test_common_variants_from_older_links_become_codes(): void
    {
        $this->assertSame('FL', UsState::toCode('Fla.'));
        $this->assertSame('FL', UsState::toCode('fla'));
        $this->assertSame('CA', UsState::toCode('Calif.'));
        $this->assertSame('NY', UsState::toCode('N.Y.'));
        $this->assertSame('NY', UsState::toCode('N. Y.'));
        $this->assertSame('WV', UsState::toCode('W. Va.'));
        $this->assertSame('NM', UsState::toCode('N. Mex.'));
        $this->assertSame('DC', UsState::toCode('Washington, D.C.'));
        $this->assertSame('DC', UsState::toCode('D.C.'));
        $this->assertSame('HI', UsState::toCode("Hawai'i"));
        $this->assertSame('FL', UsState::toCode('US-FL'));
    }

    public function test_territories_and_military_codes_are_accepted(): void
    {
        foreach (['DC', 'PR', 'GU', 'VI', 'AS', 'MP', 'AA', 'AE', 'AP'] as $code) {
            $this->assertTrue(UsState::isCode($code), $code);
        }

        $this->assertSame('PR', UsState::toCode('Puerto Rico'));
        $this->assertSame('VI', UsState::toCode('U.S. Virgin Islands'));
        $this->assertSame('AE', UsState::toCode('Armed Forces Europe'));
    }

    public function test_the_dropdown_lists_every_code_once(): void
    {
        $listed = array_merge(...array_map('array_keys', array_values(UsState::groups())));

        $this->assertSame(UsState::codes(), $listed);
        $this->assertCount(60, $listed); // 50 states + DC, 6 territories, 3 military
    }
}
