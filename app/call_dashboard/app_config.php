<?php

//application details
	$apps[$x]['name'] = 'Call Dashboard';
	$apps[$x]['uuid'] = 'f1a2b3c4-d5e6-7890-abcd-ef1234567890';
	$apps[$x]['category'] = 'Switch';
	$apps[$x]['subcategory'] = '';
	$apps[$x]['version'] = '1.0';
	$apps[$x]['license'] = 'Mozilla Public License 1.1';
	$apps[$x]['url'] = '';
	$apps[$x]['description']['en-us'] = 'IP PBX Call Dashboard with charts and agent performance metrics.';

//permission details
	$y = 0;
	$apps[$x]['permissions'][$y]['name'] = 'call_dashboard_view';
	$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
	$apps[$x]['permissions'][$y]['groups'][] = 'admin';
	$y++;
	$apps[$x]['permissions'][$y]['name'] = 'call_dashboard_domain';
	$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';

?>
