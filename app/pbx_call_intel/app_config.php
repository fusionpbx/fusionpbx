<?php

	//application details
		$apps[$x]['name'] = "Call Intelligence";
		$apps[$x]['uuid'] = "8be643d4-62b2-44d5-874f-3b16ce4886e0";
		$apps[$x]['category'] = "Switch";
		$apps[$x]['subcategory'] = "";
		$apps[$x]['version'] = "0.1";
		$apps[$x]['license'] = "Mozilla Public License 1.1";
		$apps[$x]['url'] = "https://github.com/teknoprep/fusionpbx-app-call-intel";
		$apps[$x]['description']['en-us'] = "AI call transcription, scoring, tone, sentiment and topic reports with a review queue.";

	//permission details
		$y=0;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_view";  // permission_uuid d8e05064-7c23-4a51-97d1-b35860d6ce6a
		$apps[$x]['permissions'][$y]['menu']['uuid'] = "618c5efa-01a9-466c-b9fd-e4de9291308d";
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_audio_play";  // permission_uuid 419666b1-dede-4417-a5ab-2fd59396d3fe
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_settings_edit";  // permission_uuid 28a4bba2-6259-483e-a53a-67672b7e6d6b
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_questionnaire_edit";  // permission_uuid b550d500-7a9c-456c-a8b9-91af6ae4696a
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_voice_profile_view";  // permission_uuid 5a8cc2ce-81c0-46d9-a16a-1296529c04b1
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_voice_profile_delete";  // permission_uuid d2800892-6e7b-4b52-a54b-53b4b9c4b9a5
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_voice_profile_build";  // permission_uuid 8ae5294a-ae68-4e02-8994-7984a13e6be5
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_audit_view";  // permission_uuid f74340d7-6f0d-43e5-80e1-2c41a0afee34
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_api_key_edit";  // permission_uuid bf98ad59-0add-41bd-b042-125842dda380 (superadmin only)
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$y++;
		$apps[$x]['permissions'][$y]['name'] = "pbx_call_intel_review";  // permission_uuid a1072edc-ed85-4a1e-bf2f-8a87da7ade21
		$apps[$x]['permissions'][$y]['groups'][] = "superadmin";
		$apps[$x]['permissions'][$y]['groups'][] = "admin";

	//NOTE: no ['db'] section on purpose - tables are created by resources/sql/001_create.sql, never by the schema upgrade.
	//group_permission / menu_item_group uuids are uuid5(app_uuid, "<permission>:<group>") and uuid5(app_uuid, "menu:<group>"); see resources/sql/002_permissions_menu.sql

?>
