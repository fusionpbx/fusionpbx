-- Agent voice profiles. Only v_pbx_ci_* objects + our own permission rows. Idempotent. Touches no existing row.
ALTER TABLE v_pbx_ci_settings ADD COLUMN IF NOT EXISTS voice_profiles_enabled boolean NOT NULL DEFAULT false;
ALTER TABLE v_pbx_ci_settings ADD COLUMN IF NOT EXISTS voice_match_threshold numeric NOT NULL DEFAULT 0.80;
ALTER TABLE v_pbx_ci_settings ADD COLUMN IF NOT EXISTS voice_min_samples integer NOT NULL DEFAULT 3;
-- status: ready | requested (set by the page, built by the worker) | insufficient | error
ALTER TABLE v_pbx_ci_voice_profiles ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'ready';
ALTER TABLE v_pbx_ci_voice_profiles ADD COLUMN IF NOT EXISTS detail text;
CREATE UNIQUE INDEX IF NOT EXISTS v_pbx_ci_voice_profiles_ext ON v_pbx_ci_voice_profiles (domain_uuid, extension);
CREATE TABLE IF NOT EXISTS v_pbx_ci_voice_checks (
	uuid uuid PRIMARY KEY,
	domain_uuid uuid NOT NULL,
	call_uuid uuid NOT NULL,
	extension text,
	similarity numeric,
	matched boolean,
	created_at timestamptz NOT NULL DEFAULT now(),
	UNIQUE (call_uuid)
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_voice_checks_ext ON v_pbx_ci_voice_checks (domain_uuid, extension);
BEGIN;
INSERT INTO v_permissions (permission_uuid,application_uuid,application_name,permission_name,permission_description,insert_date) SELECT '8ae5294a-ae68-4e02-8994-7984a13e6be5','8be643d4-62b2-44d5-874f-3b16ce4886e0','Call Intelligence','pbx_call_intel_voice_profile_build','Build or rebuild agent voice profiles',now() WHERE NOT EXISTS (SELECT 1 FROM v_permissions WHERE permission_uuid='8ae5294a-ae68-4e02-8994-7984a13e6be5');
INSERT INTO v_group_permissions (group_permission_uuid,domain_uuid,permission_name,group_name,group_uuid,permission_protected,permission_assigned,insert_date) SELECT 'b4a6600e-dd45-4ca3-9531-37cec2397482',NULL,'pbx_call_intel_voice_profile_build','superadmin','70e83df3-101f-4736-89a8-85b08c7d1e34','false','true',now() WHERE NOT EXISTS (SELECT 1 FROM v_group_permissions WHERE group_permission_uuid='b4a6600e-dd45-4ca3-9531-37cec2397482');
INSERT INTO v_group_permissions (group_permission_uuid,domain_uuid,permission_name,group_name,group_uuid,permission_protected,permission_assigned,insert_date) SELECT 'a447022d-8d08-4044-8aa3-8a69ff2dda6b',NULL,'pbx_call_intel_voice_profile_build','admin','7eca2311-759f-4529-8582-31b82cc1c498','false','true',now() WHERE NOT EXISTS (SELECT 1 FROM v_group_permissions WHERE group_permission_uuid='a447022d-8d08-4044-8aa3-8a69ff2dda6b');
COMMIT;
