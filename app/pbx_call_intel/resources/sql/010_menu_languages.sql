-- FusionPBX builds the menu by joining v_menu_items with v_menu_languages on (menu_item_uuid, menu_uuid, menu_language).
-- Menu items without a language row are silently skipped. Add one title row per existing menu language for our items only.
-- Idempotent; touches no other menu item.
BEGIN;
INSERT INTO v_menu_languages (menu_language_uuid, menu_uuid, menu_item_uuid, menu_language, menu_item_title, insert_date)
SELECT md5(i.menu_item_uuid::text || '|' || l.menu_language)::uuid, i.menu_uuid, i.menu_item_uuid, l.menu_language, i.menu_item_title, now()
FROM v_menu_items i
JOIN (SELECT DISTINCT menu_uuid, menu_language FROM v_menu_languages) l ON l.menu_uuid = i.menu_uuid
WHERE (i.menu_item_link LIKE '/app/pbx_call_intel/%' OR i.menu_item_title = 'AI Call Analysis')
  AND NOT EXISTS (SELECT 1 FROM v_menu_languages x WHERE x.menu_uuid = i.menu_uuid AND x.menu_item_uuid = i.menu_item_uuid AND x.menu_language = l.menu_language);
COMMIT;
