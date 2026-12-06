<?php

if ($domains_processed == 1) {
	// Define the global variable
	global $database;

	// Change minute-of-day start number ending in 0 to 1. Example `540-1020` to 541-1020
    $sql = "UPDATE v_dialplan_details \n";
    $sql .= "SET dialplan_detail_data = \n";
    $sql .= "CASE WHEN position('-' in dialplan_detail_data) > 0 \n";
    $sql .= "    THEN (split_part(dialplan_detail_data,'-',1)::int + 1)::text || '-' || split_part(dialplan_detail_data,'-',2) \n";
    $sql .= "    ELSE (dialplan_detail_data::int + 1)::text END \n";
    $sql .= "WHERE dialplan_detail_type = 'minute-of-day' \n";
    $sql .= "AND dialplan_detail_data ~ '^[0-9]+(-[0-9]+)?\$' \n";
    $sql .= "AND split_part(dialplan_detail_data,'-',1)::int % 10 = 0; \n";
	$database->execute($sql);
	unset($sql);
}

