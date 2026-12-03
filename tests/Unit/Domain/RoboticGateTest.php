<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Opportunities\RoboticGate as R;
use App\Domain\Opportunities\Stage;
use App\Domain\Opportunities\StageGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RoboticGateTest extends TestCase
{
    /**
     * Everything C5 needs.
     *
     * @return array<string, mixed>
     */
    private function full(): array
    {
        return [
            'account' => true, 'contact' => true, 'principal' => true, 'bomLines' => 1, 'value' => 180000000.0, 'closeDate' => true,
            'country' => 'India', 'city' => 'Hyderabad', 'cityType' => 'T1', 'hotspot' => true, 'leader' => 'Rajiv Menon', 'accountType' => 'CORPORATE',
            'surgeonDiscussion' => true, 'user' => 'Dr. A', 'influencer' => 'Dr. B', 'gatekeeper' => 'Mr. C', 'decisionMaker' => 'Dr. D', 'competition' => 2,
            'riskAppetite' => 'HIGH', 'financialCapability' => 'MEDIUM',
            'conviction' => true, 'doi' => 'EARLY_ADOPTER', 'convictionConfirmed' => true,
            'negoSurgeon' => true, 'negoPurchase' => true, 'negoFinance' => true, 'probability' => 75, 'purchaseMonth' => '2027-02', 'dqIssued' => true,
            'customerPo' => true, 'advance' => true,
        ];
    }

    public function test_everything_in_place_passes_every_stage(): void
    {
        foreach ([Stage::C1, Stage::C2, Stage::C3, Stage::C4, Stage::C5] as $s) {
            $this->assertSame([], StageGate::missing($s, $this->full()), $s->value);
        }
    }

    /**
     * @return array<string, array{0: Stage, 1: array<string, mixed>, 2: string}>
     */
    public static function oneMissing(): array
    {
        return [
            'C1 country' => [Stage::C1, ['country' => ''], 'Country and city'],
            'C1 city' => [Stage::C1, ['city' => null], 'Country and city'],
            'C1 city type' => [Stage::C1, ['cityType' => null], 'City type'],
            'C1 hotspot' => [Stage::C1, ['hotspot' => null], 'Hotspot (yes or no)'],
            'C1 leader' => [Stage::C1, ['leader' => ''], 'Leader'],
            'C1 account type' => [Stage::C1, ['accountType' => null], 'Account type (the account\'s classification)'],
            'C1 account (as A)' => [Stage::C1, ['account' => false], 'Account linked (with Region and Cluster)'],
            'C1 HCP (as A)' => [Stage::C1, ['contact' => false], 'Contact linked'],
            'C2 surgeon discussion' => [Stage::C2, ['surgeonDiscussion' => false], 'Surgeon discussion or presentation logged'],
            'C2 decision maker' => [Stage::C2, ['decisionMaker' => ''], 'User, influencer, gatekeeper and decision maker named'],
            'C2 gatekeeper' => [Stage::C2, ['gatekeeper' => null], 'User, influencer, gatekeeper and decision maker named'],
            'C2 competition' => [Stage::C2, ['competition' => 0], 'Competition recorded'],
            'C2 risk appetite' => [Stage::C2, ['riskAppetite' => null], 'Risk appetite and financial capability rated'],
            'C2 financial capability' => [Stage::C2, ['financialCapability' => ''], 'Risk appetite and financial capability rated'],
            'C3 conviction' => [Stage::C3, ['conviction' => false], 'Demo, case video or CoE visit logged'],
            'C3 DoI' => [Stage::C3, ['doi' => null], 'DoI curve set'],
            'C3 confirmed' => [Stage::C3, ['convictionConfirmed' => false], 'Confirmed by the Sales Exec'],
            'C3 needs C1 too' => [Stage::C3, ['hotspot' => null], 'Hotspot (yes or no)'],
            'C4 finance negotiation' => [Stage::C4, ['negoFinance' => false], 'Negotiations with surgeon, purchase and finance logged'],
            'C4 probability' => [Stage::C4, ['probability' => 0], 'Probability and month of purchase set'],
            'C4 month' => [Stage::C4, ['purchaseMonth' => ''], 'Probability and month of purchase set'],
            'C4 discounted quote' => [Stage::C4, ['dqIssued' => false], 'Discounted quote issued'],
            'C5 PO' => [Stage::C5, ['customerPo' => false], 'Customer PO uploaded'],
            'C5 advance' => [Stage::C5, ['advance' => false], 'Advance received in SAP'],
            'C5 advance with SAP\'s figures' => [Stage::C5, ['advance' => false, 'advanceProblem' => '10% advance received in SAP (₹0 so far of ₹1,000)'], '10% advance received in SAP (₹0 so far of ₹1,000)'],
        ];
    }

    #[DataProvider('oneMissing')]
    public function test_each_missing_item_is_named(Stage $stage, array $change, string $expected): void
    {
        $this->assertSame([$expected], StageGate::missing($stage, [...$this->full(), ...$change]));
    }

    public function test_robotic_moves_are_one_stage_at_a_time(): void
    {
        $this->assertSame([Stage::C2, Stage::E], StageGate::choices(Stage::C1, Role::Exec));
        $this->assertSame([Stage::C5, Stage::E], StageGate::choices(Stage::C4, Role::Exec));
        $this->assertSame([], StageGate::choices(Stage::C5, Role::Exec));
        $this->assertSame(Stage::openRobotic(), StageGate::choices(Stage::C5, Role::Rm), 'the RM reopens a won robotic deal');
        $this->assertSame(Stage::openRobotic(), StageGate::choices(Stage::E, Role::Nsm, true));
        $this->assertSame([Stage::A, Stage::B, Stage::C, Stage::D], StageGate::choices(Stage::E, Role::Nsm, false));
        $this->assertSame(['An opportunity in C2 Prospect cannot move to C4 Stakeholder negotiations.'], StageGate::check(Stage::C2, Stage::C4, Role::Exec, $this->full(), null, true));
        $this->assertSame([], StageGate::check(Stage::C4, Stage::C5, Role::Exec, $this->full(), null, true));
    }

    public function test_advance_and_probabilities(): void
    {
        $this->assertNull(R::advanceProblem(1000000.0, 100000.0, 10.0));
        $this->assertNull(R::advanceProblem(1000000.0, 250000.0, 10.0));
        $this->assertSame('10% advance received in SAP (₹99,999 so far of ₹100,000)', R::advanceProblem(1000000.0, 99999.0, 10.0));
        $this->assertSame('Customer PO uploaded, for the advance', R::advanceProblem(0.0, 0.0, 10.0));
        $this->assertSame([10, 25, 50, 75, 100], array_map(fn ($s) => R::defaultProbability($s), [Stage::C1, Stage::C2, Stage::C3, Stage::C4, Stage::C5]));
        $this->assertTrue(Stage::C5->isWon());
        $this->assertFalse(Stage::C5->isOpen());
        $this->assertTrue(Stage::C3->isRobotic());
        $this->assertFalse(Stage::D->isRobotic());
        $this->assertSame('Mentally convinced', Stage::C3->label());
    }
}
