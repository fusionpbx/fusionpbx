-- Manager alerts, internal numbers, manual internal override, alerts menu item. Only v_pbx_ci_* objects + our own menu rows. Idempotent.
ALTER TABLE v_pbx_ci_settings ADD COLUMN IF NOT EXISTS internal_numbers text NOT NULL DEFAULT '';
ALTER TABLE v_pbx_ci_calls ADD COLUMN IF NOT EXISTS internal_override boolean;
CREATE TABLE IF NOT EXISTS v_pbx_ci_alerts (
	uuid uuid PRIMARY KEY,
	domain_uuid uuid NOT NULL,
	call_uuid uuid NOT NULL,
	rule text NOT NULL,
	severity text NOT NULL DEFAULT 'medium',
	state text NOT NULL DEFAULT 'new',
	detail jsonb,
	created_at timestamptz NOT NULL DEFAULT now(),
	updated_at timestamptz NOT NULL DEFAULT now(),
	UNIQUE (call_uuid, rule)
);
CREATE INDEX IF NOT EXISTS v_pbx_ci_alerts_domain_state ON v_pbx_ci_alerts (domain_uuid, state, created_at DESC);
-- seed the staff numbers once (only while the field is still empty)
-- Staff numbers are configured in the app Settings page (internal_numbers); none are pre-filled.
BEGIN;
INSERT INTO v_menu_items (menu_item_uuid,menu_uuid,menu_item_parent_uuid,menu_item_title,menu_item_link,menu_item_category,menu_item_protected,menu_item_order,uuid,insert_date) SELECT 'a3f6d9c2-5b71-4e08-8c1d-7e2b9a4f6d15','b4750c3f-2a86-b00d-b7d0-345c14eca286','618c5efa-01a9-466c-b9fd-e4de9291308d','Alerts','/app/pbx_call_intel/alerts.php','internal','false',NULL,'8be643d4-62b2-44d5-874f-3b16ce4886e0',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_items WHERE menu_item_uuid='a3f6d9c2-5b71-4e08-8c1d-7e2b9a4f6d15');
INSERT INTO v_menu_item_groups (menu_item_group_uuid,menu_uuid,menu_item_uuid,group_name,group_uuid,insert_date) SELECT 'd1e47b60-8a2f-4c39-9b5e-3f6a0c8d2e71','b4750c3f-2a86-b00d-b7d0-345c14eca286','a3f6d9c2-5b71-4e08-8c1d-7e2b9a4f6d15','superadmin','70e83df3-101f-4736-89a8-85b08c7d1e34',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_item_groups WHERE menu_item_group_uuid='d1e47b60-8a2f-4c39-9b5e-3f6a0c8d2e71');
INSERT INTO v_menu_item_groups (menu_item_group_uuid,menu_uuid,menu_item_uuid,group_name,group_uuid,insert_date) SELECT 'e92c5a18-3d6b-4f70-a8e4-1b7c9d0f4a26','b4750c3f-2a86-b00d-b7d0-345c14eca286','a3f6d9c2-5b71-4e08-8c1d-7e2b9a4f6d15','admin','7eca2311-759f-4529-8582-31b82cc1c498',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_item_groups WHERE menu_item_group_uuid='e92c5a18-3d6b-4f70-a8e4-1b7c9d0f4a26');
COMMIT;
