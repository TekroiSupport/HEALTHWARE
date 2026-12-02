<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The CRM's copy of a SAP customer or lead (OCRD), refreshed by crm:sync-partners.
 * Read-only in the CRM.
 */
class SapPartner extends Model
{
    protected $table = 'sap_bps';

    protected $primaryKey = 'card_code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['frozen' => 'boolean', 'sap_updated_on' => 'date'];
    }

    public function typeLabel(): string
    {
        return $this->card_type === 'C' ? 'Customer' : 'Lead';
    }

    /**
     * As DuplicateCheck compares them.
     *
     * @return array{id: string, name: string, city: string, gstin: string|null, phones: list<string|null>}
     */
    public function asCandidate(): array
    {
        return [
            'id' => 'sap:'.$this->card_code, 'name' => $this->name, 'city' => (string) $this->city,
            'gstin' => $this->gstin, 'phones' => [$this->phone1, $this->phone2, $this->cellular],
        ];
    }
}
