-- Stars 2.0 • Лише для читання, перша публікація, схема п. 12.13.
-- Виконувати чотири SELECT окремо через параметризовані запити.
-- :class_id визначити на сервері з доступу вчителя. :run_uuid є UUID конкретного ПЕРШОГО повного запуску.
-- Перед публікацією та відразу після неї звіряти ТОЙ САМИЙ UUID.
-- Не передавати ці запити в універсальну HTTP-консоль. Не виконувати як міграцію.
-- 1. Учні та підготовлені коди. До першої активації очікуємо 30 / 30 / 0 / 0 / 0.
SELECT COUNT(*) AS active_students,
       COALESCE(SUM(COALESCE(ac.n, 0) = 1), 0) AS exactly_one_live_code,
       COALESCE(SUM(s.telegram_id IS NOT NULL), 0) AS linked,
       COALESCE(SUM(s.balance), 0) AS balance_sum,
       COALESCE(SUM(s.total_earned_stars), 0) AS earned_sum
FROM stars_students s
LEFT JOIN (
  SELECT class_id, student_id, COUNT(*) AS n
  FROM stars_activation_codes
  WHERE used_at IS NULL AND revoked_at IS NULL
    AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
  GROUP BY class_id, student_id
) ac ON ac.class_id = s.class_id AND ac.student_id = s.id
WHERE s.class_id = :class_id AND s.is_active = 1;

-- 2. Одна ревізія на учня. Спершу preview, потім confirmed.
-- Кожен рядок ревізії містить підсумок за учня, тому тут не приєднуємо окремі оцінки.
SELECT t.year_start, t.term_no, r.status AS run_status, v.status AS revision_status,
       COUNT(*) AS revisions, COUNT(DISTINCT v.student_id) AS students,
       SUM(v.base_points) AS base_points, SUM(v.progress_points) AS progress_points,
       SUM(v.streak_points) AS streak_points,
       SUM(v.base_points + v.progress_points + v.streak_points) AS calculated,
       SUM(v.diff) AS first_delta, COUNT(v.transaction_id) AS postings,
       COALESCE(SUM(p.delta), 0) AS posted,
       SUM(CASE WHEN v.transaction_id IS NOT NULL AND
              (p.id IS NULL OR p.kind <> 'human' OR p.delta <> v.diff OR
               p.earned_delta <> v.diff OR p.limit_delta <> v.diff)
              THEN 1 ELSE 0 END) AS bad_links
FROM stars_human_runs r
JOIN stars_human_terms t ON t.class_id = r.class_id AND t.id = r.term_id
JOIN stars_human_revisions v ON v.class_id = r.class_id AND v.run_id = r.id AND v.term_id = t.id
LEFT JOIN stars_transactions p ON p.class_id = v.class_id AND p.id = v.transaction_id AND p.student_id = v.student_id
WHERE r.class_id = :class_id AND r.run_uuid = :run_uuid
GROUP BY t.year_start, t.term_no, r.status, v.status;

-- 3. Оцінки. Для контрольного зрізу 882 числові, жодного запису вимкненого курсу.
SELECT COUNT(CASE WHEN g.mark_kind = 'number' THEN 1 END) AS numeric_marks,
       COUNT(CASE WHEN g.mark_kind = 'na' THEN 1 END) AS na_in_received_courses,
       COUNT(CASE WHEN c.is_enabled = 0 THEN 1 END) AS disabled_course_rows
FROM stars_human_runs r
JOIN stars_human_revisions v ON v.class_id = r.class_id AND v.run_id = r.id AND v.term_id = r.term_id
JOIN stars_human_grades g ON g.class_id = v.class_id AND g.revision_id = v.id AND g.term_id = v.term_id
JOIN stars_human_courses c ON c.class_id = g.class_id AND c.id = g.course_id AND c.term_id = g.term_id
WHERE r.class_id = :class_id AND r.run_uuid = :run_uuid;

-- 4. До доступу учнів і будь-яких інших операцій. Результат має бути порожнім.
-- Порівнює облік КОЖНОГО активного учня з його власною ревізією і ловить зайві проведення.
SELECT s.id AS internal_student_id
FROM stars_students s
LEFT JOIN (
  SELECT v.class_id, v.student_id, v.status, v.transaction_id,
         v.base_points + v.progress_points + v.streak_points AS points
  FROM stars_human_revisions v
  JOIN stars_human_runs r ON r.class_id = v.class_id AND r.id = v.run_id AND r.term_id = v.term_id
  WHERE r.run_uuid = :run_uuid
) v ON v.class_id = s.class_id AND v.student_id = s.id
LEFT JOIN (
  SELECT class_id, student_id, COUNT(*) AS n, SUM(delta) AS balance,
         SUM(earned_delta) AS earned, SUM(limit_delta) AS quota
  FROM stars_transactions
  GROUP BY class_id, student_id
) p ON p.class_id = s.class_id AND p.student_id = s.id
WHERE s.class_id = :class_id AND s.is_active = 1 AND (
    v.student_id IS NULL OR v.status NOT IN ('preview','confirmed')
    OR s.balance <> COALESCE(p.balance,0)
    OR s.total_earned_stars <> COALESCE(p.earned,0)
    OR (v.status = 'preview' AND (v.transaction_id IS NOT NULL OR COALESCE(p.n,0) <> 0))
    OR (v.status = 'confirmed' AND (
       COALESCE(p.n,0) <> CASE WHEN v.points > 0 THEN 1 ELSE 0 END
       OR (v.points > 0 AND v.transaction_id IS NULL)
       OR s.balance <> v.points OR s.total_earned_stars <> v.points
       OR COALESCE(p.quota,0) <> v.points
    ))
);
