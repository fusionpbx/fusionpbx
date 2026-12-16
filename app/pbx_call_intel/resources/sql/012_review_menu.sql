-- "Review" tab: menu item under AI Call Analysis (superadmin + admin) and its menu-language rows. Only our own menu rows. Idempotent.
BEGIN;
INSERT INTO v_menu_items (menu_item_uuid,menu_uuid,menu_item_parent_uuid,menu_item_title,menu_item_link,menu_item_category,menu_item_protected,menu_item_order,uuid,insert_date) SELECT 'b52465a4-9e16-46c1-a46c-e47c15b9cc71','b4750c3f-2a86-b00d-b7d0-345c14eca286','618c5efa-01a9-466c-b9fd-e4de9291308d','Review','/app/pbx_call_intel/review.php','internal','false',NULL,'02832c3b-b184-4995-924c-0f905ca44639',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_items WHERE menu_item_uuid='b52465a4-9e16-46c1-a46c-e47c15b9cc71');
INSERT INTO v_menu_item_groups (menu_item_group_uuid,menu_uuid,menu_item_uuid,group_name,group_uuid,insert_date) SELECT 'a444cab2-f969-4c52-861f-750d9eb44d4a','b4750c3f-2a86-b00d-b7d0-345c14eca286','b52465a4-9e16-46c1-a46c-e47c15b9cc71','superadmin','70e83df3-101f-4736-89a8-85b08c7d1e34',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_item_groups WHERE menu_item_group_uuid='a444cab2-f969-4c52-861f-750d9eb44d4a');
INSERT INTO v_menu_item_groups (menu_item_group_uuid,menu_uuid,menu_item_uuid,group_name,group_uuid,insert_date) SELECT '315d0629-9f33-4dff-85bd-2301d03b4b38','b4750c3f-2a86-b00d-b7d0-345c14eca286','b52465a4-9e16-46c1-a46c-e47c15b9cc71','admin','7eca2311-759f-4529-8582-31b82cc1c498',now() WHERE NOT EXISTS (SELECT 1 FROM v_menu_item_groups WHERE menu_item_group_uuid='315d0629-9f33-4dff-85bd-2301d03b4b38');
-- one title row per existing menu language (FusionPBX skips items without one), for this item only
INSERT INTO v_menu_languages (menu_language_uuid, menu_uuid, menu_item_uuid, menu_language, menu_item_title, insert_date)
SELECT md5(i.menu_item_uuid::text || '|' || l.menu_language)::uuid, i.menu_uuid, i.menu_item_uuid, l.menu_language, i.menu_item_title, now()
FROM v_menu_items i
JOIN (SELECT DISTINCT menu_uuid, menu_language FROM v_menu_languages) l ON l.menu_uuid = i.menu_uuid
WHERE i.menu_item_uuid = 'b52465a4-9e16-46c1-a46c-e47c15b9cc71'
  AND NOT EXISTS (SELECT 1 FROM v_menu_languages x WHERE x.menu_uuid = i.menu_uuid AND x.menu_item_uuid = i.menu_item_uuid AND x.menu_language = l.menu_language);
COMMIT;
