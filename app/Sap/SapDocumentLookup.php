<?php

namespace App\Sap;

/**
 * Finds a document in SAP by the CRM's U_CRMUUID, so a posting that reached SAP
 * but whose answer was lost is never sent twice (docs/SPEC.md section 6).
 */
interface SapDocumentLookup
{
    /**
     * @return array{key: string, docNum: int|null}|null
     */
    public function findByCrmUuid(DocumentType $type, string $uuid): ?array;
}
