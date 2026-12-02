<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * SapDocumentLookup by SQL on the read-only SAP connection.
 *
 * Table and column names come from DocumentType, a fixed list, never from input;
 * the UUID is a bound parameter (CLAUDE.md rule 2).
 */
class SqlDocumentLookup implements SapDocumentLookup
{
    public function findByCrmUuid(DocumentType $type, string $uuid): ?array
    {
        $key = $type->keyColumn();
        $docNum = $type->hasDocNum() ? ', DocNum' : '';

        $row = DB::connection('sap')->selectOne(
            "SELECT TOP 1 {$key} AS sap_key{$docNum} FROM {$type->table()} WITH (NOLOCK) WHERE U_CRMUUID = ?",
            [$uuid],
        );

        if ($row === null) {
            return null;
        }

        return [
            'key' => (string) $row->sap_key,
            'docNum' => $type->hasDocNum() ? (int) $row->DocNum : null,
        ];
    }
}
