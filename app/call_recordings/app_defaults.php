<?php

if ($domains_processed == 1) {

	// Prompt to Install Zip
	if (PHP_SAPI === 'cli') {
		$ffmpeg_path = shell_exec('which zip');
		if (empty($ffmpeg_path)) {
			echo "Please install zip\n";
			echo "On Debian / Ubuntu Linux, install zip with this command.\n";
			echo "apt install zip\n";
		}
	}
	//the transcription email template is defined in
	//resources/templates/email/ and is installed by
	//core/email_templates/app_defaults.php


}
