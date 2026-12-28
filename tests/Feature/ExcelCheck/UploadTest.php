<?php

namespace Tests\Feature\ExcelCheck;

use App\Models\PayrollRun;
use ZipArchive;

/** S-023.1: the upload, the cutoff, and files that cannot be read. */
class UploadTest extends ExcelCheckTestCase
{
    public function test_s_023_1_1_the_buttons_and_the_form(): void
    {
        $address = "/payroll/{$this->nov->id}/check-excel";
        foreach (['/payroll', "/payroll/{$this->nov->id}"] as $page) {
            $html = $this->actingAs($this->c)->get($page)->assertStatus(200)->getContent();
            $this->assertStringContainsString($address . '"', $html, $page);
            $this->assertStringContainsString('Check with Excel', $this->text($html), $page);
        }
        $html = $this->get($address)->assertStatus(200)->getContent();
        $this->assertStringContainsString('Nov 11, 2026 to Nov 25, 2026', $this->text($html));
        $this->assertStringContainsString('accept=".xlsx', $html);
    }

    public function test_s_023_1_2_another_cutoff_is_said_before_comparing(): void
    {
        $this->worker('Lito Ramos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito B.');
        $file->cutoff = 'October 1, 2026 - October 15, 2026';

        $response = $this->upload($file)->assertStatus(200);
        $text = $this->text($response->getContent());

        $this->assertStringContainsString('This Excel is for Oct 1, 2026 to Oct 15, 2026. This payroll run is for Nov 11, 2026 to Nov 25, 2026.', $text);
        $this->assertStringContainsString("Check it with run #{$this->run->id}", $text);
        $this->assertStringNotContainsString('5,720.00', $text);
        $this->assertStringNotContainsString('the same', $text);

        // The other run is one click away, without uploading again.
        $other = $this->again($this->readBack($response), [], null, $this->run)->assertStatus(200);
        $this->assertStringNotContainsString('This payroll run is for', $this->text($other->getContent()));
    }

    public function test_s_023_1_2_no_run_for_the_cutoff_of_the_file(): void
    {
        $file = (new PayrollXlsx())->person('Ramos, Lito B.');
        $file->cutoff = 'March 11, 2026 - March 25, 2026';
        $text = $this->answer($file);

        $this->assertStringContainsString('There is no payroll run for Mar 11, 2026 to Mar 25, 2026 yet.', $text);
    }

    public function test_s_023_1_3_check_anyway(): void
    {
        $this->worker('Lito Ramos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito B.');
        $file->cutoff = 'October 1, 2026 - October 15, 2026';
        $read = $this->readBack($this->upload($file));

        $text = $this->text($this->again($read, ['any_cutoff' => '1'])->assertStatus(200)->getContent());
        $this->assertStringContainsString('Everyone has the same net pay', $text);
        $this->assertStringContainsString('This Excel is for Oct 1, 2026 to Oct 15, 2026', $text);
    }

    public function test_s_023_1_3_one_payslip_with_another_cutoff(): void
    {
        $this->worker('Lito Ramos');
        $this->worker('Nena Santos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito B.')->person('Dizon, Omar')
            ->person('Santos, Nena', ['cutoff' => 'October 26, 2026 - November 10, 2026']);

        $this->assertStringContainsString('The payslip tab "Santos" says another cutoff: Oct 26, 2026 to Nov 10, 2026.', $this->answer($file));
    }

    public function test_s_023_1_4_files_that_are_not_the_payroll_excel(): void
    {
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 600);
        $good = file_get_contents($this->path((new PayrollXlsx())->person('Ramos, Lito')));
        $unsaved = new PayrollXlsx();
        $unsaved->savedValues = false;
        $other = $this->path('');
        PayrollXlsx::write($other, ['Sheet1' => ['A1' => 'Groceries', 'B1' => 3]]);

        foreach ([
            [['Name,Net', 'payroll.xlsx'], 'This is not an Excel (.xlsx) file.'],
            [['', 'payroll.xlsx'], 'This is not an Excel (.xlsx) file.'],
            [[$good, 'payroll.csv'], 'This is not an Excel (.xlsx) file.'],
            [[$ole, 'payroll.xls'], 'This is an old Excel file (.xls).'],
            [[$ole . mb_convert_encoding('EncryptedPackage', 'UTF-16LE'), 'payroll.xlsx'], 'This file has a password.'],
            [[substr($good, 0, 1500), 'payroll.xlsx'], 'This file is damaged and cannot be read.'],
            [[$good . str_repeat("\0", 2100 * 1024), 'payroll.xlsx'], 'This file is too big. The limit is 2 MB.'],
            [[file_get_contents($other), 'payroll.xlsx'], 'No payslip tabs were found in this file.'],
            [[$unsaved->person('Ramos, Lito'), 'payroll.xlsx'], 'The numbers are not saved in this file.'],
        ] as [[$file, $name], $message]) {
            $this->assertStringContainsString($message, $this->refusal($this->upload($file, null, [], $name)));
        }
        $this->assertSame('Choose the payroll Excel first.', $this->refusal(
            $this->from("/payroll/{$this->nov->id}/check-excel")->post("/payroll/{$this->nov->id}/check-excel")
        ));
    }

    public function test_s_023_1_4_a_file_above_what_the_server_takes(): void
    {
        $response = $this->actingAs($this->c)->call('POST', "/payroll/{$this->nov->id}/check-excel", [], [], [], ['CONTENT_LENGTH' => 900 * 1024 * 1024]);
        $response->assertRedirect();
        $this->assertStringContainsString('<div class="alert alert-danger">This file is too big. The limit is 2 MB.', $this->get($response->headers->get('Location'))->assertStatus(200)->getContent());
    }

    public function test_s_023_1_5_hostile_files(): void
    {
        $sheet = fn (string $xml) => $this->changedPart('xl/worksheets/sheet4.xml', $xml);
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $secret = $this->path('TOP-SECRET');
        $entity = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///' . str_replace('\\', '/', $secret) . '">]>'
            . "<worksheet xmlns=\"{$main}\"><sheetData><row r=\"1\"><c r=\"A1\" t=\"str\"><v>&e;</v></c></row></sheetData></worksheet>";
        $this->assertStringContainsString('This file is damaged', $this->refusal($this->upload($sheet($entity))));
        $this->assertStringContainsString('This file is damaged', $this->refusal($this->upload($sheet(mb_convert_encoding($entity, 'UTF-16LE')))));

        // A small file that unpacks to 60 MB.
        $this->assertStringContainsString('This file has too much in it', $this->refusal($this->upload($sheet(str_repeat(' ', 60 * 1024 * 1024)))));

        $rows = implode('', array_map(fn ($r) => "<row r=\"{$r}\"><c r=\"A{$r}\"><v>1</v></c></row>", range(1, 6000)));
        $this->assertStringContainsString('This file has too much in it', $this->refusal($this->upload($sheet("<worksheet xmlns=\"{$main}\"><sheetData>{$rows}</sheetData></worksheet>"))));
    }

    public function test_s_023_1_6_a_moved_layout_reads_the_same(): void
    {
        $this->worker('Lito Ramos', ['2026-11-13' => null]);
        $this->computeRun();
        $moved = new PayrollXlsx();
        $moved->moveRows = 5;
        $moved->moveColumns = 2;
        $moved->person('Ramos, Lito B.', ['absences' => 1, 'summary' => 5280.0]);

        $this->assertStringContainsString('Everything is the same', $this->answer($moved));
    }

    public function test_s_023_1_6_formulas_and_tags_are_only_text(): void
    {
        $file = (new PayrollXlsx())->person('<img src=x onerror=alert(1)>, Lito')
            ->replace('SUMMARY', 'F2', ['f' => 'WEBSERVICE("http://example.test")', 'v' => 'x']);
        $html = $this->upload($file)->assertStatus(200)->getContent();

        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x', $html);
        $this->assertStringNotContainsString('example.test', $html);
    }

    /** A good file with one of its parts replaced. */
    private function changedPart(string $part, string $content): string
    {
        $path = $this->path((new PayrollXlsx())->person('Ramos, Lito'));
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->addFromString($part, $content);
        $zip->close();

        return file_get_contents($path);
    }
}
