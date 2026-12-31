-- Installment plan: the remaining balance is now always due on the first day
-- of the semester's fifth week (four weeks after the start date). The portal
-- derives it from start_date; bring every semester's stored date in line.
UPDATE semesters
   SET second_installment_due_date = DATE_ADD(start_date, INTERVAL 4 WEEK);
