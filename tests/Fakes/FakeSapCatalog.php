<?php

namespace Tests\Fakes;

use App\Sap\SapCatalog;
use RuntimeException;

/**
 * SAP as the sync and preflight see it, held in memory. Shaped like HWPL's SAP.
 */
class FakeSapCatalog extends SapCatalog
{
    /** @var array<string, int> */
    public array $lists = ['GI Equipment MRP' => 2, 'BK Equipment MSP' => 60, 'BK Spares MSP' => 64, 'BK Accessories MSP' => 68, 'BK Consumables MSP' => 72];

    /** @var list<array<string, mixed>> */
    public array $items = [];

    /** @var array<string, array<int, float>> */
    public array $prices = [];

    /** @var list<array{code: int, name: string, active: bool}> */
    public array $employees = [];

    /** @var list<string> */
    public array $fields = [];

    /** @var list<string> */
    public array $tables = [];

    /** @var array<string, list<string>> */
    public array $codes = [];

    /** @var array<int, array{name: string, locked: bool}> */
    public array $series = [];

    /** @var list<array<string, mixed>> */
    public array $partners = [];

    public string $state = 'TS';

    /** @var list<array{code: int, name: string}> */
    public array $terms = [['code' => 1, 'name' => '100% Adv.'], ['code' => 22, 'name' => '30 Days from the date of Invoice']];

    /** @var array<string, array{number: int, name: string}> card code => price list */
    public array $partnerLists = [];

    /** @var array<string, array{type: string, bill: string|null, ship: string|null}> card code => header */
    public array $headers = [];

    public bool $broken = false;

    /** @var list<array{after: string, since: string|null}> */
    public array $calls = [];

    public function configured(): bool
    {
        return true;
    }

    public function priceLists(): array
    {
        if ($this->broken) {
            throw new RuntimeException('Login failed for user crm_read.');
        }

        return $this->lists;
    }

    public function items(array $firms, int $mrpList, string $after, ?string $since, int $limit): array
    {
        $this->calls[] = ['after' => $after, 'since' => $since];
        $rows = array_values(array_filter($this->items, fn ($i) => in_array($i['firm'], $firms, true) && $i['code'] > $after
            && ($since === null || ($i['updated'] ?? '') >= $since)));
        usort($rows, fn ($a, $b) => strcmp($a['code'], $b['code']));

        return array_slice($rows, 0, $limit);
    }

    public function prices(array $items, array $lists): array
    {
        $out = [];
        foreach ($items as $i) {
            foreach ($lists as $l) {
                if (($this->prices[$i][$l] ?? 0) > 0) {
                    $out[$i][$l] = $this->prices[$i][$l];
                }
            }
        }

        return $out;
    }

    public function salesEmployees(): array
    {
        return $this->employees;
    }

    public function userFields(): array
    {
        return $this->fields;
    }

    public function userTables(): array
    {
        return $this->tables;
    }

    public function existing(string $what, array $codes): array
    {
        return array_values(array_intersect($codes, $this->codes[$what] ?? []));
    }

    public function partnerSeries(int $series): ?array
    {
        return $this->series[$series] ?? null;
    }

    public function companyState(): ?string
    {
        return $this->state;
    }

    public function partners(string $after, ?string $since, int $limit): array
    {
        $rows = array_values(array_filter($this->partners, fn ($p) => $p['card_code'] > $after && ($since === null || ($p['sap_updated_on'] ?? '') >= $since)));
        usort($rows, fn ($a, $b) => strcmp($a['card_code'], $b['card_code']));

        return array_slice($rows, 0, $limit);
    }

    public function paymentTerms(): array
    {
        if ($this->broken) {
            throw new RuntimeException('Login failed for user crm_read.');
        }

        return $this->terms;
    }

    public function partnerHeader(string $cardCode): ?array
    {
        if ($this->broken) {
            throw new RuntimeException('Login failed for user crm_read.');
        }

        return $this->headers[$cardCode] ?? null;
    }

    public function partnerPriceList(string $cardCode): ?array
    {
        if ($this->broken) {
            throw new RuntimeException('Login failed for user crm_read.');
        }

        return $this->partnerLists[$cardCode] ?? null;
    }
}
