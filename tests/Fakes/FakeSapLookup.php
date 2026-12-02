<?php

namespace Tests\Fakes;

use App\Sap\DocumentType;
use App\Sap\SapDocumentLookup;

/**
 * Stands in for the SQL lookup on SAP's tables: a test says which U_CRMUUIDs SAP "has".
 */
class FakeSapLookup implements SapDocumentLookup
{
    /** @var array<string, array{key: string, docNum: int|null}> */
    public array $documents = [];

    public function findByCrmUuid(DocumentType $type, string $uuid): ?array
    {
        return $this->documents[$type->value.':'.$uuid] ?? null;
    }
}
