<?php

namespace App\Domain\Identity;

/**
 * Data scope levels of docs/SPEC.md section 3.2.
 */
enum Scope: string
{
    /** Records the user owns, plus accounts in their clusters. */
    case Own = 'I';

    /** Everything owned by the RM's reporting line, in their regions. */
    case Team = 'T';

    /** Everything, drilling NSM to RM to Exec to transaction. */
    case National = 'N';

    /** Only the dealer's own business partner. */
    case Dealer = 'D';
}
