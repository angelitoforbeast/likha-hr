<?php

namespace App\Services\PayrollExcel;

/**
 * The uploaded file cannot be used (spec 023). The message is shown to the person who uploaded
 * it, so it says what to do and holds nothing of what is in the file.
 */
class ExcelRefused extends \RuntimeException
{
    public const NOT_EXCEL = 'This is not an Excel (.xlsx) file. Choose the payroll Excel.';
    public const OLD = 'This is an old Excel file (.xls). Open it in Excel, choose Save As, pick "Excel Workbook (.xlsx)", and upload that one.';
    public const PASSWORD = 'This file has a password. Open it in Excel, remove the password, save it, and upload it again.';
    public const DAMAGED = 'This file is damaged and cannot be read. Open it in Excel, save it again, and upload it.';
    public const TOO_BIG = 'This file is too big. The limit is 2 MB. Upload only the payroll Excel, without pictures.';
    public const TOO_MUCH = 'This file has too much in it to be the payroll Excel. Upload only the payroll Excel of one cutoff.';
    public const NO_PAYSLIPS = 'No payslip tabs were found in this file. A payslip tab has "Name:", EARNINGS, DEDUCTIONS and "Net Pay". Choose the payroll Excel.';
    public const NOT_SAVED = 'The numbers are not saved in this file. Open it in Excel, press Save, and upload it again.';
    public const CHOOSE = 'Choose the payroll Excel first.';
    public const AGAIN = 'Please upload the Excel again.';
}
