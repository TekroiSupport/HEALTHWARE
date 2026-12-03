<?php

namespace App\Reports\Catalogue;

use App\Domain\Quotations\QuoteWorkflow;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R07: overall open quotations: for each open opportunity its PI, or else its latest discounted quote.
 */
class OpenQuotations extends Report
{
    public function code(): string
    {
        return 'R07';
    }

    public function title(): string
    {
        return 'Overall open quotations';
    }

    public function access(): string
    {
        return 'TN';
    }

    public function group(): string
    {
        return 'Quotations and approvals';
    }

    public function filters(): array
    {
        return ['region', 'cluster', 'principal', 'owner'];
    }

    public function description(): string
    {
        return 'One line per open opportunity: its live PI, or else its latest live discounted quote. As of today.';
    }

    public function columns(User $user): array
    {
        return (new OpenProformas)->columns($user);
    }

    public function run(User $user, ReportFilters $f): array
    {
        // the latest version is kept per opportunity: a PI comes after the discounted quote it follows
        return OpenProformas::rowsFor($this, $user, $f,
            fn ($q) => $q->whereIn('category', ['PI', 'DQ'])->whereIn('status', [QuoteWorkflow::APPROVED, QuoteWorkflow::ISSUED]));
    }
}
