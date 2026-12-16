-- Rename the empathy question to understanding, update its wording and anchors, and set weight 1.5.
-- Idempotent; only our own v_pbx_ci_* rows.
WITH upd AS (
  SELECT qn.uuid,
         jsonb_agg(
           CASE WHEN q->>'id' IN ('empathy','understanding') THEN
             q || jsonb_build_object(
               'id', 'understanding',
               'text', 'Did the agent show understanding of the issue and non-interruptive assistance?',
               'guidance', '1 = dismissive, rushed or interrupts the customer. 2 = minimal acknowledgement, scripted. 3 = polite and standard, listens without much warmth. 4 = names the customer''s concern and reassures them. 5 = consistently patient, reflects what the customer said and follows through on it.',
               'weight', 1.5,
               'type', 'scale_1_5')
           ELSE q END ORDER BY ord) AS qs
  FROM v_pbx_ci_questionnaires qn,
       LATERAL jsonb_array_elements(qn.definition->'questions') WITH ORDINALITY AS t(q, ord)
  WHERE jsonb_typeof(qn.definition->'questions') = 'array'
    AND EXISTS (SELECT 1 FROM jsonb_array_elements(qn.definition->'questions') e WHERE e->>'id' IN ('empathy','understanding'))
  GROUP BY qn.uuid
)
UPDATE v_pbx_ci_questionnaires qn
SET definition = jsonb_set(qn.definition, '{questions}', upd.qs), update_date = now()
FROM upd WHERE qn.uuid = upd.uuid;

UPDATE v_pbx_ci_score_items SET item_key = 'understanding' WHERE item_key = 'empathy';
