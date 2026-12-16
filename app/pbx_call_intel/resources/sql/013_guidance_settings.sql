-- Questionnaire guidance for the five default questions; agent_channel = -1 (AI Analysis); internal_numbers normalised.
-- Only our own v_pbx_ci_* rows. Idempotent: guidance is only added where a question has none; agent_channel moves 0 -> -1 only while
-- nobody has saved the settings page since (a saved choice is audited with its agent_channel value and is never overwritten).
UPDATE v_pbx_ci_questionnaires qn SET update_date = now(), definition = jsonb_set(qn.definition, '{questions}', (
  SELECT jsonb_agg(CASE WHEN g.guidance IS NOT NULL AND NOT (q ? 'guidance') THEN q || jsonb_build_object('guidance', g.guidance) ELSE q END ORDER BY ord)
  FROM jsonb_array_elements(qn.definition->'questions') WITH ORDINALITY AS t(q, ord)
  LEFT JOIN (VALUES
    ('greeting', 'Yes if the agent greets the caller AND states their own name and the company name near the start of the live conversation. A greeting from an automated attendant or IVR does not count. No if the name or the company is missing.'),
    ('need', 'Yes if the agent asks about, or clearly restates, what the caller needs and the call then addresses that need. No if the agent never finds out why the customer called or works on the wrong problem.'),
    ('empathy', '1 = dismissive, rushed or interrupts the customer. 2 = minimal acknowledgement, scripted. 3 = polite and standard, listens without much warmth. 4 = names the customer''s concern and reassures them. 5 = consistently empathetic, reflects what the customer said and follows through on it.'),
    ('resolution', 'Yes if the problem is fixed on the call, or the agent states a concrete next step with an owner or a time (for example a ticket, a callback or a transfer that is confirmed). No if the call ends with the issue open and nothing agreed.'),
    ('closing', 'Yes if the agent recaps what was done or agreed, asks if anything else is needed, and ends courteously (thanks, goodbye). No if the call just stops or ends abruptly.')
  ) AS g(id, guidance) ON g.id = q->>'id'))
WHERE jsonb_typeof(qn.definition->'questions') = 'array'
  AND EXISTS (SELECT 1 FROM jsonb_array_elements(qn.definition->'questions') e WHERE e->>'id' IN ('greeting','need','empathy','resolution','closing') AND NOT (e ? 'guidance'));
-- AI Analysis becomes the default channel mode (-1). The old stored 0 was only the placeholder default.
UPDATE v_pbx_ci_settings SET agent_channel = -1, update_date = now() WHERE agent_channel = 0 AND NOT EXISTS (SELECT 1 FROM v_pbx_ci_audit a WHERE a.action = 'settings_update' AND a.detail ? 'agent_channel');
