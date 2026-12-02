<?php

namespace Tests\Unit\Domain;

use App\Domain\Sap\ItemMapping as M;
use PHPUnit\Framework\TestCase;

/**
 * Item groups, categories and price-list names as they are in HWPL's SAP.
 */
class ItemMappingTest extends TestCase
{
    private const SAP = ['code' => 'HWPL20354', 'name' => 'LOGIC 4K CAMERA CONTROLLER', 'part' => ' 5520.101 ', 'group' => 'RW-Equipment', 'serial' => true, 'sellable' => true, 'mrp' => 980000.0, 'msp' => 820000.0, 'updated' => '2026-11-30'];

    public function test_category_from_the_item_group(): void
    {
        $this->assertSame('Spares', M::category('Lithotripter -Spares'));
        $this->assertSame('Accessories', M::category('RW-Accessories&Spares'), 'accessories first: the Richard Wolf group holds what Sales quotes');
        $this->assertSame('Accessories', M::category('Ultrasound - Accesso'));
        $this->assertSame('Consumables', M::category('URO - Consumables'));
        $this->assertSame('Consumables', M::category('Ultrasound - Consuma'));
        $this->assertSame('Equipment', M::category('Ultrasound - Equipt'));
        $this->assertSame('Equipment', M::category('Lithotripter - Delta'));
    }

    public function test_msp_list_name(): void
    {
        $this->assertSame('BK Equipment MSP', M::mspListName('BK', 'Ultrasound - Equipt'));
        $this->assertSame('DAMS Spares MSP', M::mspListName('DAMS', 'Lithotripter -Spares'));
    }

    public function test_ultrasound_is_ultrasound_equipment(): void
    {
        $this->assertTrue(M::isUltrasound('Ultrasound - Equipt'));
        $this->assertTrue(M::isUltrasound('Fuji Ultrasound - Equipment'));
        $this->assertFalse(M::isUltrasound('Ultrasound - Spares'));
        $this->assertFalse(M::isUltrasound('Ultrasound - Accesso'));
        $this->assertFalse(M::isUltrasound('RW-Equipment'));
    }

    public function test_row_takes_sap_values_and_keeps_msp_until_the_list_is_filled(): void
    {
        $row = M::row(self::SAP, 'RW', 700000.0);
        $this->assertSame(['HWPL20354', 'RW', '5520.101', 980000.0, 820000.0, true, true, 'sap'],
            [$row['item_code'], $row['principal_code'], $row['part_number'], $row['mrp'], $row['msp'], $row['serial_managed'], $row['active'], $row['source']]);
        $this->assertArrayNotHasKey('gst_rate', $row, 'the CRM owns the GST rate');
        $this->assertArrayNotHasKey('cost', $row, 'cost is never cached from SAP');

        $this->assertSame(700000.0, M::row(['msp' => null] + self::SAP, 'RW', 700000.0)['msp'], 'no SAP MSP: the imported one stays');
        $this->assertSame(700000.0, M::row(['msp' => 0.0] + self::SAP, 'RW', 700000.0)['msp']);
        $this->assertNull(M::row(['msp' => 990000.0] + self::SAP, 'RW', null)['msp'], 'MSP above MRP is a SAP data error');
    }

    public function test_items_without_mrp_or_not_for_sale_are_inactive(): void
    {
        $noMrp = M::row(['mrp' => 0.0] + self::SAP, 'RW', null);
        $this->assertFalse($noMrp['active']);
        $this->assertSame(0, $noMrp['mrp']);
        $this->assertFalse(M::row(['sellable' => false] + self::SAP, 'RW', null)['active']);
        $this->assertNull(M::row(['part' => '  '] + self::SAP, 'RW', null)['part_number']);
    }
}
