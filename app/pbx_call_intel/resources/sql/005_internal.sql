-- internal-call flag (both legs are extensions of the same domain). Idempotent.
ALTER TABLE v_pbx_ci_calls ADD COLUMN IF NOT EXISTS internal boolean NOT NULL DEFAULT false;
UPDATE v_pbx_ci_calls c SET internal = true
 FROM v_xml_cdr x
 WHERE x.xml_cdr_uuid = c.xml_cdr_uuid AND NOT c.internal
   AND (c.agent_extension IS NOT NULL AND c.agent_source = 'extension_uuid' AND c.direction <> 'inbound' OR EXISTS (SELECT 1 FROM v_extensions e WHERE e.domain_uuid = c.domain_uuid AND e.extension = x.caller_id_number))
   AND EXISTS (SELECT 1 FROM v_extensions e WHERE e.domain_uuid = c.domain_uuid AND e.extension = x.destination_number);
UPDATE v_pbx_ci_calls SET status = 'internal' WHERE internal AND status IN ('queued','dsp_done','transcribed','error');
