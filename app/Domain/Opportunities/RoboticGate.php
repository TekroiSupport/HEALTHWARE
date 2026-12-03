<?php

namespace App\Domain\Opportunities;

/**
 * What a robotic system opportunity needs to be in each of the stages C1 to C5
 * (docs/SPEC.md section 7.4). Cumulative: a stage needs everything the earlier ones needed,
 * so reopening at C3, or clearing a field later, cannot skip a gate. Pure.
 */
final class RoboticGate
{
    /** How a surgeon was convinced (C3): spec values, not a master list. */
    public const CONVICTION = ['DEMO' => 'Demo', 'CASE_VIDEO' => 'Case video', 'COE_VISIT' => 'CoE visit'];

    /**
     * @param  array<string, mixed>  $f  facts: country, city, cityType, hotspot (bool|null), leader, accountType,
     *                                   surgeonDiscussion, user, influencer, gatekeeper, decisionMaker, competition (int),
     *                                   riskAppetite, financialCapability, conviction, doi, convictionConfirmed,
     *                                   negoSurgeon, negoPurchase, negoFinance, probability, purchaseMonth, dqIssued,
     *                                   customerPo, advance (bool), advanceProblem (string|null)
     * @return list<string>
     */
    public static function missing(Stage $target, array $f): array
    {
        $order = Stage::openRobotic();
        $order[] = Stage::C5;
        $level = array_search($target, $order, true);
        if ($level === false) {
            return [];
        }
        $out = [];
        $need = function (bool $ok, string $what) use (&$out) {
            if (! $ok) {
                $out[] = $what;
            }
        };
        $set = fn (string $k) => trim((string) ($f[$k] ?? '')) !== '';

        // C1 Lead
        $need($set('country') && $set('city'), 'Country and city');
        $need($set('cityType'), 'City type');
        $need(($f['hotspot'] ?? null) !== null, 'Hotspot (yes or no)');
        $need($set('leader'), 'Leader');
        $need($set('accountType'), 'Account type (the account\'s classification)');
        if ($level >= 1) { // C2 Prospect
            $need((bool) ($f['surgeonDiscussion'] ?? false), 'Surgeon discussion or presentation logged');
            $need($set('user') && $set('influencer') && $set('gatekeeper') && $set('decisionMaker'), 'User, influencer, gatekeeper and decision maker named');
            $need((int) ($f['competition'] ?? 0) > 0, 'Competition recorded');
            $need($set('riskAppetite') && $set('financialCapability'), 'Risk appetite and financial capability rated');
        }
        if ($level >= 2) { // C3 Mentally convinced
            $need((bool) ($f['conviction'] ?? false), 'Demo, case video or CoE visit logged');
            $need($set('doi'), 'DoI curve set');
            $need((bool) ($f['convictionConfirmed'] ?? false), 'Confirmed by the Sales Exec');
        }
        if ($level >= 3) { // C4 Stakeholder negotiations
            $need((bool) ($f['negoSurgeon'] ?? false) && (bool) ($f['negoPurchase'] ?? false) && (bool) ($f['negoFinance'] ?? false), 'Negotiations with surgeon, purchase and finance logged');
            $need((int) ($f['probability'] ?? 0) > 0 && $set('purchaseMonth'), 'Probability and month of purchase set');
            $need((bool) ($f['dqIssued'] ?? false), 'Discounted quote issued');
        }
        if ($level >= 4) { // C5 Close
            $need((bool) ($f['customerPo'] ?? false), 'Customer PO uploaded');
            $need((bool) ($f['advance'] ?? false), ($f['advanceProblem'] ?? null) ?: 'Advance received in SAP');
        }

        return $out;
    }

    /**
     * The robotic advance (section 13, step 1): at least the percentage of the PO value, received in SAP.
     */
    public static function advanceProblem(float $poValue, float $received, float $percent): ?string
    {
        $needed = round($poValue * $percent / 100, 2);
        if ($poValue <= 0) {
            return 'Customer PO uploaded, for the advance';
        }

        return $received + 0.005 >= $needed ? null
            : sprintf('%s%% advance received in SAP (%s so far of %s)', rtrim(rtrim(number_format($percent, 2), '0'), '.'), self::inr($received), self::inr($needed));
    }

    /**
     * The probability a stage starts with (decision D9), in percent.
     */
    public static function defaultProbability(Stage $stage): int
    {
        return (int) round($stage->weight() * 100);
    }

    private static function inr(float $v): string
    {
        return '₹'.number_format($v, 0);
    }
}
