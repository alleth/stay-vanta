<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model;

use App\Auth\Permissions;
use App\Model\Finance\DepositDateRules;
use Cake\I18n\Date;
use PHPUnit\Framework\TestCase;

/**
 * Which earlier days a deposit may be dated (G1-G5), on fixed dates, and that
 * backdating, voiding and the rules are off in read-only and support access
 * (G10).
 */
class DepositDateRulesTest extends TestCase
{
    private function open(string $day, string $today, ?DepositDateRules $rules = null): bool
    {
        return ($rules ?? new DepositDateRules())->refusal(new Date($day), new Date($today)) === null;
    }

    public function testTodayAndUpToSevenDaysBackNeverTheFuture(): void
    {
        $this->assertTrue($this->open('2026-12-20', '2026-12-20'));
        $this->assertTrue($this->open('2026-12-13', '2026-12-20'));
        $this->assertFalse($this->open('2026-12-12', '2026-12-20'));
        $this->assertFalse($this->open('2026-12-21', '2026-12-20'));
    }

    public function testThePreviousMonthClosesAfterTheThird(): void
    {
        $this->assertTrue($this->open('2026-11-30', '2026-12-03'));
        $this->assertFalse($this->open('2026-11-30', '2026-12-04'));
        $this->assertTrue($this->open('2026-12-01', '2026-12-04'));
        $this->assertTrue($this->open('2026-12-31', '2027-01-02'));
    }

    public function testAPropertysOwnLimits(): void
    {
        $none = new DepositDateRules(0, 3);
        $this->assertTrue($this->open('2026-12-20', '2026-12-20', $none));
        $this->assertFalse($this->open('2026-12-19', '2026-12-20', $none));
        $this->assertFalse($this->open('2026-11-30', '2026-12-01', new DepositDateRules(7, 0)));
        $this->assertTrue($this->open('2026-11-28', '2026-12-10', new DepositDateRules(31, 10)));
        // Never further back than the previous month, whatever the days limit.
        $this->assertFalse($this->open('2026-01-31', '2026-03-02', new DepositDateRules(31, 28)));
    }

    public function testTheEarliestOpenDay(): void
    {
        $rules = new DepositDateRules();
        $this->assertSame('2026-12-13', $rules->earliest(new Date('2026-12-20'))->format('Y-m-d'));
        $this->assertSame('2026-12-01', $rules->earliest(new Date('2026-12-04'))->format('Y-m-d'));
        $this->assertSame('2026-11-26', $rules->earliest(new Date('2026-12-03'))->format('Y-m-d'));
    }

    public function testNeitherReadOnlyNorSupportAccessCanDoAnyOfIt(): void
    {
        foreach (
            [
                Permissions::FINANCE_DEPOSIT_BACKDATE,
                Permissions::FINANCE_DEPOSIT_VOID,
                Permissions::SETTINGS_DEPOSIT_RULE_MANAGE,
            ] as $permission
        ) {
            $this->assertNotContains($permission, Permissions::READ_ONLY_KEEPS);
            $this->assertNotContains($permission, Permissions::supportGrants());
            $this->assertNotContains($permission, Permissions::ROLE_GRANTS['receptionist']);
            $this->assertContains($permission, Permissions::ROLE_GRANTS['admin']);
        }
    }
}
