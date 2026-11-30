-- Read-only. Totals and checksums only: no names, notes or single amounts.
-- Amounts are used as stored decimals. Run before and after the migration: the outputs must be the same.
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

SELECT 'items' AS part, i.payroll_run_id AS run, COUNT(*) AS row_count,
       SUM(i.adjustments) AS adjustments, SUM(i.gross_pay) AS gross_pay, SUM(i.final_pay) AS final_pay,
       BIT_XOR(CAST(CONV(LEFT(SHA2(CONCAT_WS('|', i.id, i.payroll_run_id, i.employee_id,
           i.adjustments, i.gross_pay, i.final_pay), 256), 15), 16, 10) AS UNSIGNED)) AS checksum
FROM payroll_items i
GROUP BY i.payroll_run_id ORDER BY i.payroll_run_id;

SELECT 'runs' AS part, COUNT(*) AS row_count, COALESCE(SUM(status = 'final'), 0) AS final_runs,
       BIT_XOR(CAST(CONV(LEFT(SHA2(CONCAT_WS('|', id, cutoff_start, cutoff_end, status), 256), 15), 16, 10) AS UNSIGNED)) AS checksum
FROM payroll_runs;

-- One row per employee and cutoff before and after the migration; the row count is not compared after a rollback.
SELECT 'adjustments' AS part, COUNT(*) AS groups_count, SUM(total) AS amount,
       BIT_XOR(CAST(CONV(LEFT(SHA2(CONCAT_WS('|', employee_id, cutoff_start, cutoff_end, total), 256), 15), 16, 10) AS UNSIGNED)) AS checksum
FROM (SELECT employee_id, cutoff_start, cutoff_end, SUM(amount) AS total
      FROM payroll_adjustments GROUP BY employee_id, cutoff_start, cutoff_end) AS per_cutoff;

SELECT 'adjustment rows' AS part, COUNT(*) AS row_count, COALESCE(SUM(amount <> 0), 0) AS non_zero, SUM(amount) AS amount
FROM payroll_adjustments;

COMMIT;
