<?php

namespace App\Http\Controllers;

use App\Models\FeaturePermission;
use App\Models\PayrollRun;
use App\Services\PayrollExcel\ExcelRefused;
use App\Services\PayrollExcel\PayrollExcelCheck;
use App\Services\PayrollExcel\PayrollWorkbook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * Checks the payroll Excel of HR against a payroll run (spec 023). It changes and keeps
 * nothing: the uploaded file is PHP's own temporary one, and what was read from it goes back
 * to the page encrypted, so picking a name or checking again needs no second upload.
 */
class PayrollExcelCheckController extends Controller
{
    public function form(Request $request, PayrollRun $run)
    {
        return $this->page($request, $run, ['refused' => $request->boolean('too_large') ? ExcelRefused::TOO_BIG : null]);
    }

    public function check(Request $request, PayrollRun $run)
    {
        $user = $request->user();
        try {
            $book = $this->workbook($request, $user->id);
            $check = new PayrollExcelCheck($run, $book, $user);
            $read = $book->seal($user->id);
            $anyCutoff = $request->boolean('any_cutoff');
            if (($otherCutoff = $check->otherCutoff()) && !$anyCutoff) {
                return $this->page($request, $run, [
                    'read' => $read, 'mismatch' => $otherCutoff, 'cutoff' => $book->cutoff, 'rightRun' => $this->runFor($book->cutoff),
                ]);
            }
            $who = $request->input('who');

            return $this->page($request, $run, [
                'read' => $read, 'anyCutoff' => $anyCutoff, 'answer' => $check->answer(is_array($who) ? $who : []),
            ]);
        } catch (ExcelRefused $e) {
            return redirect()->route('payroll.check-excel', $run)->withErrors(['excel' => $e->getMessage()]);
        }
    }

    /** From the file just uploaded, else from what the page kept of the last one. */
    private function workbook(Request $request, int $userId): PayrollWorkbook
    {
        $file = $request->file('excel');
        if (!$file instanceof UploadedFile) {
            $read = $request->input('read');
            if (!is_string($read) || $read === '') {
                throw new ExcelRefused(ExcelRefused::CHOOSE);
            }

            return PayrollWorkbook::unseal($read, $userId);
        }
        if (!$file->isValid()) {
            $isTooBig = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            throw new ExcelRefused($isTooBig ? ExcelRefused::TOO_BIG : ExcelRefused::DAMAGED);
        }
        if (!in_array(strtolower($file->getClientOriginalExtension()), ['xlsx', 'xls'], true)) {
            throw new ExcelRefused(ExcelRefused::NOT_EXCEL);
        }

        return PayrollWorkbook::fromFile($file->getPathname());
    }

    /** The run to check a cutoff with: the final one, else the newest draft. */
    private function runFor(?array $cutoff): ?PayrollRun
    {
        return !$cutoff ? null : PayrollRun::whereDate('cutoff_start', $cutoff[0])->whereDate('cutoff_end', $cutoff[1])
            ->orderByRaw("CASE WHEN status = 'final' THEN 0 ELSE 1 END")->orderByDesc('id')->first();
    }

    private function page(Request $request, PayrollRun $run, array $data): Response
    {
        $role = $request->user()->role;

        // Pay amounts: never kept by the browser or anything between.
        return response()->view('payroll.check-excel', $data + [
            'run' => $run, 'people' => $run->items()->count(),
            'answer' => null, 'mismatch' => null, 'refused' => null, 'read' => null, 'anyCutoff' => false,
            'opensPayroll' => FeaturePermission::canAccessNav($role, 'nav_payroll'),
            'canCreate' => FeaturePermission::canCreatePayroll($role),
        ])->header('Cache-Control', 'no-store, private');
    }
}
