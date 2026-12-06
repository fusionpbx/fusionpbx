<?php

//application details
	$apps[$x]['name'] = 'AI Call Control';
	$apps[$x]['uuid'] = '78fdcf15-e3ae-4cec-8dba-2790d9a1e4ed';
	$apps[$x]['category'] = 'Switch';
	$apps[$x]['subcategory'] = '';
	$apps[$x]['version'] = '1.0';
	$apps[$x]['license'] = 'Mozilla Public License 1.1';
	$apps[$x]['url'] = '';
	$apps[$x]['description']['en-us'] = 'Control and monitor sip-to-ai voice calls from FusionPBX.';

//permission details
	$y = 0;
	$apps[$x]['permissions'][$y]['name'] = 'ai_call_control_view';
	$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
	$apps[$x]['permissions'][$y]['groups'][] = 'admin';
	$y++;
	$apps[$x]['permissions'][$y]['name'] = 'ai_call_control_manage';
	$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
	$y++;
	$apps[$x]['permissions'][$y]['name'] = 'ai_call_control_hangup';
	$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
	$apps[$x]['permissions'][$y]['groups'][] = 'admin';

?>
