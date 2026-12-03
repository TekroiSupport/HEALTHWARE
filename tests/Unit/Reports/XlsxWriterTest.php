<?php

namespace Tests\Unit\Reports;

use App\Reports\XlsxWriter;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class XlsxWriterTest extends TestCase
{
    public function test_text_stays_text_and_numbers_stay_numbers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        XlsxWriter::write($path, 'R06 / open', ['Name', 'Value'], [['=HYPERLINK("x")', 1.5], ["A & B <x>\x01", null], ['Total', 3]]);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<c r="A2" t="inlineStr"><is><t xml:space="preserve">=HYPERLINK(&quot;x&quot;)</t></is></c>', $sheet, 'a formula-looking text is a string');
        $this->assertStringContainsString('<c r="B2"><v>1.5</v></c>', $sheet);
        $this->assertStringContainsString('A &amp; B &lt;x&gt;</t>', $sheet, 'escaped, control character dropped');
        $this->assertStringNotContainsString('r="B3"', $sheet, 'empty cells are left out');
        $this->assertStringContainsString('<c r="A1" t="inlineStr" s="1">', $sheet, 'bold header');
        $this->assertStringContainsString('name="R06   open"', $zip->getFromName('xl/workbook.xml'), 'no / in a sheet name');
        $this->assertStringContainsString('<cellStyle name="Normal"', $zip->getFromName('xl/styles.xml'));
        $zip->close();
        unlink($path);
    }
}
