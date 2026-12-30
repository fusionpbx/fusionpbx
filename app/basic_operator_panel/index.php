<?php
/*
	FusionPBX
	Version: MPL 1.1

	The contents of this file are subject to the Mozilla Public License Version
	1.1 (the "License"); you may not use this file except in compliance with
	the License. You may obtain a copy of the License at
	http://www.mozilla.org/MPL/

	Software distributed under the License is distributed on an "AS IS" basis,
	WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
	for the specific language governing rights and limitations under the
	License.

	The Original Code is FusionPBX

	The Initial Developer of the Original Code is
	Mark J Crane <markjcrane@fusionpbx.com>
	Portions created by the Initial Developer are Copyright (C) 2008-2023
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
	Luis Daniel Lucio Quiroz <dlucio@okay.com.mx>
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!permission_exists('operator_panel_view')) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//set user status
	if (isset($_REQUEST['status']) && $_REQUEST['status'] != '') {

		//validate the token (the status changes the user record)
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				echo "access denied";
				exit;
			}

		//send a replacement token, the validated token is cleared the next time any token is created
			$token_next = $token->create($_SERVER['PHP_SELF']);
			header('Operator-Panel-Token: '.$token_next['name'].'='.$token_next['hash']);

		//validate the user status
			$user_status = $_REQUEST['status'];
			switch ($user_status) {
				case "Available" :
					break;
				case "Available (On Demand)" :
					break;
				case "On Break" :
					break;
				case "Do Not Disturb" :
					break;
				case "Logged Out" :
					break;
				default :
					$user_status = '';
			}

		//update the status
			if (permission_exists("user_setting_edit")) {
				//add the user_edit permission
				$p = permissions::new();
				$p->add("user_edit", "temp");

				//update the database user_status
				$array['users'][0]['user_uuid'] = $_SESSION['user']['user_uuid'];
				$array['users'][0]['domain_uuid'] = $_SESSION['user']['domain_uuid'];
				$array['users'][0]['user_status'] = $user_status;
				$database->save($array);

				//remove the temporary permission
				$p->delete("user_edit", "temp");

				unset($array);
			}

		//if call center app is installed then update the user_status
			if (is_dir(dirname(__DIR__, 2).'/app/call_centers')) {
				//get the call center agent uuid
					$sql = "select call_center_agent_uuid from v_call_center_agents ";
					$sql .= "where domain_uuid = :domain_uuid ";
					$sql .= "and user_uuid = :user_uuid ";
					$parameters['domain_uuid'] = $_SESSION['user']['domain_uuid'];
					$parameters['user_uuid'] = $_SESSION['user']['user_uuid'];
					$call_center_agent_uuid = $database->select($sql, $parameters, 'column');
					unset($sql, $parameters);

				//update the user_status
					if (is_uuid($call_center_agent_uuid)) {
						$esl = event_socket::create();
						$switch_cmd = "callcenter_config agent set status ".$call_center_agent_uuid." '".$user_status."'";
						$switch_result = event_socket::api($switch_cmd);
					}

				//update the user state
					if (is_uuid($call_center_agent_uuid)) {
						$cmd = "api callcenter_config agent set state ".$call_center_agent_uuid." Waiting";
						$response = event_socket::api($cmd);
					}

				//update do not disturb
					if ($user_status == "Do Not Disturb") {
						$x = 0;
						foreach ($_SESSION['user']['extension'] as $row) {
							//build the array
							$array['extensions'][$x]['extension_uuid'] = $row['extension_uuid'];
							$array['extensions'][$x]['dial_string'] = '!USER_BUSY';
							$array['extensions'][$x]['do_not_disturb'] = 'true';

							//delete extension from the cache
							$cache = new cache;
							if (!empty($row['extension'])) {
								$cache->delete("directory:".$row['extension']."@".$_SESSION['user']['domain_name']);
							}
							if (!empty($number_alias)) {
								$cache->delete("directory:".$row['number_alias']."@".$_SESSION['user']['domain_name']);
							}

							//incrment
							$x++;
						}
					}
					else {
						$x = 0;
						foreach($_SESSION['user']['extension'] as $row) {
							//build the array
							$array['extensions'][$x]['extension_uuid'] = $row['extension_uuid'];
							$array['extensions'][$x]['dial_string'] = null;
							$array['extensions'][$x]['do_not_disturb'] = 'false';

							//delete extension from the cache
							$cache = new cache;
							if (!empty($row['extension'])) {
								$cache->delete("directory:".$row['extension']."@".$_SESSION['user']['domain_name']);
							}
							if (!empty($number_alias)) {
								$cache->delete("directory:".$row['number_alias']."@".$_SESSION['user']['domain_name']);
							}

							//incrment
							$x++;
						}
					}

				//grant temporary permissions
					$p = permissions::new();
					$p->add('extension_edit', 'temp');

				//execute update
					$database->save($array);
					unset($array);

				//revoke temporary permissions
					$p->delete('extension_edit', 'temp');

				//delete extension from the cache
					$cache = new cache;
					if (!empty($extension)) {
						$cache->delete("directory:".$extension."@".$this->domain_name);
						$cache->delete("directory:".$extension."@".$domain_name);
					}
					if (!empty($number_alias)) {
						$cache->delete("directory:".$number_alias."@".$this->domain_name);
					}
			}

		//stop execution
			exit;
	}

//create tokens for the state changing endpoints (each validates against its own path)
	$object = new token;
	$token_exec = $object->create(dirname($_SERVER['PHP_SELF']) . '/exec.php');
	$token_status = $object->create($_SERVER['PHP_SELF']);

//set the title
	$document['title'] = $text['title-operator_panel'];

//include the header
	require_once "resources/header.php";

?>

<!-- virtual_drag function holding elements -->
<input type='hidden' class='formfld' id='vd_call_id' value=''>
<input type='hidden' class='formfld' id='vd_ext_from' value=''>
<input type='hidden' class='formfld' id='vd_ext_to' value=''>
<input type='hidden' class='formfld' id='sort1' value=''>

<script type="text/javascript">

<?php
//determine refresh rate
$refresh_default = 1500; //milliseconds
$refresh = is_numeric($settings->get('operator_panel', 'refresh')) ? $settings->get('operator_panel', 'refresh') : $refresh_default;
if ($refresh >= 0.5 && $refresh <= 120) { //convert seconds to milliseconds
	$refresh = $refresh * 1000;
}
else if ($refresh < 0.5 || ($refresh > 120 && $refresh < 500)) {
	$refresh = $refresh_default; //use default
}
else {
	//>= 500, must be milliseconds
}
unset($refresh_default);
?>

//ajax refresh
	var refresh = <?php echo $refresh; ?>;
	var source_url = 'resources/content.php?' <?php if (isset($_GET['debug'])) { echo " + '&debug'"; } ?>;
	var interval_timer_id;

	function loadXmlHttp(url, id) {
		var f = this;
		f.xmlHttp = null;
		/*@cc_on @*/ // used here and below, limits try/catch to those IE browsers that both benefit from and support it
		/*@if(@_jscript_version >= 5) // prevents errors in old browsers that barf on try/catch & problems in IE if Active X disabled
		try {f.ie = window.ActiveXObject}catch(e){f.ie = false;}
		@end @*/
		if (window.XMLHttpRequest&&!f.ie||/^http/.test(window.location.href))
			f.xmlHttp = new XMLHttpRequest(); // Firefox, Opera 8.0+, Safari, others, IE 7+ when live - this is the standard method
		else if (/(object)|(function)/.test(typeof createRequest))
			f.xmlHttp = createRequest(); // ICEBrowser, perhaps others
		else {
			f.xmlHttp = null;
			 // Internet Explorer 5 to 6, includes IE 7+ when local //
			/*@cc_on @*/
			/*@if(@_jscript_version >= 5)
			try{f.xmlHttp=new ActiveXObject("Msxml2.XMLHTTP");}
			catch (e){try{f.xmlHttp=new ActiveXObject("Microsoft.XMLHTTP");}catch(e){f.xmlHttp=null;}}
			@end @*/
		}
		if(f.xmlHttp != null){
			f.el = document.getElementById(id);
			f.xmlHttp.open("GET",url,true);
			f.xmlHttp.onreadystatechange = function(){f.stateChanged();};
			f.xmlHttp.send(null);
		}
	}

	loadXmlHttp.prototype.stateChanged=function () {
		var url = new URL(this.xmlHttp.responseURL);
		if (/login\.php$/.test(url.pathname)) {
			// You are logged out. Stop refresh!
			refresh_stop();
			url.searchParams.set('path', '<?php echo escape($_SERVER['REQUEST_URI'] ?? ''); ?>');
			window.location.href = url.href;
			return;
		}

		if (this.xmlHttp.readyState == 4 && (this.xmlHttp.status == 200 || !/^http/.test(window.location.href)))
			//this.el.innerHTML = this.xmlHttp.responseText;
			document.getElementById('ajax_response').innerHTML = this.xmlHttp.responseText;
		if (document.getElementById('sort')) {
			if (document.getElementById('sort').value != "")
				document.getElementById('sort1').value=document.getElementById('sort').value;
		}
	}

	var requestTime = function() {
		var url = source_url;
		url += '&vd_ext_from=' + document.getElementById('vd_ext_from').value;
		url += '&vd_ext_to=' + document.getElementById('vd_ext_to').value;
		url += '&group=' + ((document.getElementById('group')) ? document.getElementById('group').value : '');
		url += '&filter=' + ((document.getElementById('search')) ? document.getElementById('search').value : '');
		url += '&eavesdrop_dest=' + ((document.getElementById('eavesdrop_dest')) ? document.getElementById('eavesdrop_dest').value : '');
		if (document.getElementById('sort1'))
			if (document.getElementById('sort1').value == '1') url += '&sort';
		<?php
		if (isset($_GET['debug'])) {
			echo "url += '&debug';";
		}
		?>
		new loadXmlHttp(url, 'ajax_response');
		refresh_start();
	}

	if (window.addEventListener) {
		window.addEventListener('load', requestTime, false);
	}
	else if (window.attachEvent) {
		window.attachEvent('onload', requestTime);
	}


//drag/drop functionality
	var ie_workaround = false;

	function drag(ev, from_ext) {
		refresh_stop();
		try {
			ev.dataTransfer.setData("Call", ev.target.id);
			ev.dataTransfer.setData("From", from_ext);
			virtual_drag_reset();
		}
		catch (err) {
			// likely internet explorer being used, do workaround
			virtual_drag(ev.target.id, from_ext);
			ie_workaround = true;
		}
	}

	function allowDrop(ev, target_id) {
		ev.preventDefault();
	}

	function discardDrop(ev, target_id) {
		ev.preventDefault();
	}

	function drop(ev, to_ext) {
		ev.preventDefault();
		if (ie_workaround) { // potentially set on drag() function above
			var call_id = document.getElementById('vd_call_id').value;
			var from_ext = document.getElementById('vd_ext_from').value;
			virtual_drag_reset();
		}
		else {
			var call_id = ev.dataTransfer.getData("Call");
			var from_ext = ev.dataTransfer.getData("From");
		}
		var to_ext = to_ext;
		var cmd;

		if (call_id != '') {
			cmd = get_transfer_cmd(call_id, to_ext); //transfer a call
		}
		else {
			if (from_ext != to_ext) { // prevent user from dragging extention onto self
				cmd = get_originate_cmd(from_ext, to_ext); //make a call
			}
		}

		if (cmd != '') { send_cmd(cmd) }

		refresh_start();
	}

//refresh controls
	function refresh_stop() {
		clearInterval(interval_timer_id);
		if (document.getElementById('refresh_state')) { document.getElementById('refresh_state').innerHTML = "<?php echo button::create(['type'=>'button','title'=>$text['label-refresh_enable'],'icon'=>'pause','onclick'=>'refresh_start()']); ?>"; }
	}

	function refresh_start() {
		if (document.getElementById('refresh_state')) { document.getElementById('refresh_state').innerHTML = "<?php echo button::create(['type'=>'button','title'=>$text['label-refresh_pause'],'icon'=>'sync-alt fa-spin','onclick'=>'refresh_stop()']); ?>"; }
		refresh_stop();
		interval_timer_id = setInterval( function() {
			url = source_url;
			url += '&vd_ext_from=' + document.getElementById('vd_ext_from').value;
			url += '&vd_ext_to=' + document.getElementById('vd_ext_to').value;
			url += '&group=' + ((document.getElementById('group')) ? document.getElementById('group').value : '');
			url += '&filter=' + ((document.getElementById('search')) ? document.getElementById('search').value : '');
			url += '&eavesdrop_dest=' + ((document.getElementById('eavesdrop_dest')) ? document.getElementById('eavesdrop_dest').value : '');
			if (document.getElementById('sort1'))
				if (document.getElementById('sort1').value == '1') url += '&sort';
			<?php
			if (isset($_GET['debug'])) {
				echo "url += '&debug';";
			}
			?>
			new loadXmlHttp(url, 'ajax_response');
		}, refresh);
	}

//call or transfer to destination
	function go_destination(from_ext, destination, which, call_id) {
		call_id = typeof call_id !== 'undefined' ? call_id : '';
		if (destination != '') {
			if (!isNaN(parseFloat(destination)) && isFinite(destination)) {
				if (call_id == '') {
					cmd = get_originate_cmd(from_ext, destination); //make a call
				}
				else {
					cmd = get_transfer_cmd(call_id, destination);
				}
				if (cmd != '') {
					send_cmd(cmd);
					var destination_input = document.getElementById('destination_'+from_ext+'_'+which);
					if (destination_input) { destination_input.removeAttribute('onblur'); }
					toggle_destination(from_ext, which);
				}
			}
		}
	}

//hangup call
	function hangup_call(call_id) {
		if (call_id != '') {
			send_cmd('exec.php?cmd=uuid_kill&call_id=' + call_id)
		}
	}

//eavesdrop call
	function eavesdrop_call(ext, chan_uuid) {
		if (ext != '' && chan_uuid != '') {
			cmd = get_eavesdrop_cmd(ext, chan_uuid, document.getElementById('eavesdrop_dest').value);
			if (cmd != '') {
				send_cmd(cmd);
			}
		}
	}

//record call
	function record_call(chan_uuid) {
		if (chan_uuid != '') {
			cmd = get_record_cmd(chan_uuid);
			if (cmd != '') {
				send_cmd(cmd);
			}
		}
	}

//current token for each endpoint, replaced after each command
	var token_exec = '<?php echo $token_exec['name']; ?>=<?php echo $token_exec['hash']; ?>';
	var token_status = '<?php echo $token_status['name']; ?>=<?php echo $token_status['hash']; ?>';

//used by call control and ajax refresh functions
	function send_cmd(url) {
		//add the token for the endpoint being called (prevents cross site requests)
		if (url.indexOf('exec.php') == 0) {
			url += '&' + token_exec;
		}
		else if (url.indexOf('index.php') == 0) {
			url += '&' + token_status;
		}
		if (window.XMLHttpRequest) {// code for IE7+, Firefox, Chrome, Opera, Safari
			xmlhttp=new XMLHttpRequest();
		}
		else {// code for IE6, IE5
			xmlhttp=new ActiveXObject("Microsoft.XMLHTTP");
		}
		xmlhttp.open("GET",url,false);
		xmlhttp.send(null);

		//keep the replacement token for the next command
		var token_next = xmlhttp.getResponseHeader('Operator-Panel-Token');
		if (token_next) {
			if (url.indexOf('exec.php') == 0) { token_exec = token_next; }
			else if (url.indexOf('index.php') == 0) { token_status = token_next; }
		}

		document.getElementById('cmd_response').innerHTML=xmlhttp.responseText;
	}

//hide/show destination input field
	function toggle_destination(ext, which) {
		refresh_stop();
		var field = document.getElementById('destination_'+ext+'_'+which);
		if (!field) { return; }
		var form_id = 'frm_destination_'+ext+'_'+which;

		if (which == 'call') {
			if (field.style.display != 'none') {
				field.value = '';
				autocomplete_destroy(field);
				field.style.display = 'none';
				set_destination_onmouseout('add');
				refresh_start();
			}
			else {
				field.style.display = '';
				field.focus();
				autocomplete_init(field, form_id);
				set_destination_onmouseout('remove');
			}
		}
		else if (which == 'transfer') {
			var caller_details = document.getElementById('op_caller_details_'+ext);
			if (field.style.display != 'none') {
				field.value = '';
				autocomplete_destroy(field);
				field.style.display = 'none';
				if (caller_details) { caller_details.style.display = ''; }
				set_destination_onmouseout('add');
				refresh_start();
			}
			else {
				if (caller_details) { caller_details.style.display = 'none'; }
				field.style.display = '';
				field.focus();
				autocomplete_init(field, form_id);
				set_destination_onmouseout('remove');
			}
		}
	}

	//add or remove the onmouseout attribute on the call controls and the destination controls
	function set_destination_onmouseout(action) {
		var elements = [];
		var call_controls = document.querySelectorAll('.call_control');
		for (var i = 0; i < call_controls.length; i++) {
			var children = call_controls[i].children;
			for (var j = 0; j < children.length; j++) {
				elements.push(children[j]);
			}
		}
		var destination_controls = document.querySelectorAll('.destination_control');
		for (var k = 0; k < destination_controls.length; k++) {
			elements.push(destination_controls[k]);
		}
		for (var x = 0; x < elements.length; x++) {
			if (action == 'add') {
				elements[x].setAttribute('onmouseout', 'refresh_start();');
			}
			else {
				elements[x].removeAttribute('onmouseout');
			}
		}
	}

//simple autocomplete
	var autocomplete_instances = {};

	function autocomplete_init(input, form_id) {
		//destroy any existing instance for this input
		autocomplete_destroy(input);

		//create the suggestion menu
		var menu = document.createElement('ul');
		menu.className = 'op_autocomplete';
		menu.style.display = 'none';
		document.body.appendChild(menu);

		//store the instance with references to the event handlers so they can be removed later
		var instance = {
			input: input,
			menu: menu,
			form_id: form_id,
			items: [],
			selected: -1,
			request: 0
		};
		instance.on_input = function() { autocomplete_search(instance); };
		instance.on_keydown = function(event) { autocomplete_keydown(instance, event); };
		instance.on_blur = function() {
			window.setTimeout(function() {
				if (autocomplete_instances[input.id] === instance) { autocomplete_close(instance); }
			}, 200);
		};
		autocomplete_instances[input.id] = instance;

		input.addEventListener('input', instance.on_input);
		input.addEventListener('keydown', instance.on_keydown);
		input.addEventListener('blur', instance.on_blur);
	}

	function autocomplete_destroy(input) {
		var instance = autocomplete_instances[input.id];
		if (!instance) { return; }
		input.removeEventListener('input', instance.on_input);
		input.removeEventListener('keydown', instance.on_keydown);
		input.removeEventListener('blur', instance.on_blur);
		if (instance.menu.parentNode) { instance.menu.parentNode.removeChild(instance.menu); }
		delete autocomplete_instances[input.id];
	}

	function autocomplete_search(instance) {
		var term = instance.input.value.replace(/^\s+|\s+$/g, '');
		if (term.length < 3) { autocomplete_close(instance); return; }

		//ignore stale responses from previous requests
		var request = ++instance.request;
		var xmlHttp = new XMLHttpRequest();
		xmlHttp.open('GET', 'autocomplete.php?term=' + encodeURIComponent(term), true);
		xmlHttp.onreadystatechange = function() {
			if (xmlHttp.readyState == 4) {
				if (request !== instance.request) { return; } //stale response
				if (xmlHttp.status == 200 && xmlHttp.responseText != '') {
					try {
						autocomplete_render(instance, JSON.parse(xmlHttp.responseText));
					}
					catch (err) {
						autocomplete_close(instance);
					}
				}
				else {
					autocomplete_close(instance);
				}
			}
		};
		xmlHttp.send(null);
	}

	function autocomplete_render(instance, items) {
		//the input may have been removed from the page by an ajax refresh
		if (!document.body.contains(instance.input)) { autocomplete_destroy(instance.input); return; }

		instance.items = items;
		instance.selected = -1;

		var menu = instance.menu;
		menu.innerHTML = '';
		if (!Array.isArray(items) || items.length < 1) { autocomplete_close(instance); return; }

		for (var i = 0; i < items.length; i++) {
			var item = document.createElement('li');
			item.textContent = items[i].label;
			item.setAttribute('data-index', i);
			//use mousedown so the selection happens before the input blurs
			item.addEventListener('mousedown', function(event) {
				event.preventDefault();
				autocomplete_select(instance, parseInt(this.getAttribute('data-index'), 10));
			});
			menu.appendChild(item);
		}

		//position the menu below the input
		var rect = instance.input.getBoundingClientRect();
		menu.style.left = (rect.left + window.pageXOffset) + 'px';
		menu.style.top = (rect.bottom + window.pageYOffset) + 'px';
		menu.style.minWidth = rect.width + 'px';
		menu.style.display = 'block';
	}

	function autocomplete_keydown(instance, event) {
		if (instance.menu.style.display == 'none') { return; }
		if (event.key === 'ArrowDown' || event.keyCode === 40) {
			event.preventDefault();
			instance.selected = (instance.selected + 1) % instance.items.length;
			autocomplete_highlight(instance);
		}
		else if (event.key === 'ArrowUp' || event.keyCode === 38) {
			event.preventDefault();
			instance.selected = (instance.selected - 1 + instance.items.length) % instance.items.length;
			autocomplete_highlight(instance);
		}
		else if (event.key === 'Enter' || event.keyCode === 13) {
			if (instance.selected > -1) {
				event.preventDefault();
				autocomplete_select(instance, instance.selected);
			}
			//otherwise allow the form to submit normally
		}
		else if (event.key === 'Escape' || event.keyCode === 27) {
			autocomplete_close(instance);
		}
	}

	function autocomplete_highlight(instance) {
		var items = instance.menu.children;
		for (var i = 0; i < items.length; i++) {
			items[i].className = (i === instance.selected) ? 'op_autocomplete_selected' : '';
		}
	}

	function autocomplete_close(instance) {
		instance.items = [];
		instance.selected = -1;
		instance.menu.innerHTML = '';
		instance.menu.style.display = 'none';
	}

	function autocomplete_select(instance, index) {
		var item = instance.items[index];
		if (!item) { return; }
		instance.input.value = item.value;
		autocomplete_close(instance);
		var form = document.getElementById(instance.form_id);
		if (!form) { return; }
		//trigger the form's submit event so the onsubmit handler runs
		var event;
		try {
			event = new Event('submit', {bubbles: true, cancelable: true});
		}
		catch (err) {
			event = document.createEvent('Event');
			event.initEvent('submit', true, true);
		}
		form.dispatchEvent(event);
		if (!event.defaultPrevented) { form.submit(); }
	}

	function get_transfer_cmd(uuid, destination) {
		url = "exec.php?cmd=uuid_transfer&uuid=" + uuid + "&destination=" + destination
		return url;
	}

	function get_originate_cmd(source, destination) {
		url = "exec.php?cmd=originate&source=" + source + "&destination=" + destination
		return url;
	}

	function get_eavesdrop_cmd(ext, chan_uuid, destination) {
		url = "exec.php?cmd=uuid_eavesdrop&ext=" + ext + "&chan_uuid=" + chan_uuid + "&destination=" + destination;
		return url;
	}

	function get_record_cmd(uuid) {
		url = "exec.php?cmd=uuid_record&uuid=" + uuid;
		return url;
	}

//virtual functions
	function virtual_drag(call_id, ext) {
		if (document.getElementById('vd_ext_from').value != '' && document.getElementById('vd_ext_to').value != '') {
			virtual_drag_reset();
		}

		if (call_id != '') {
			document.getElementById('vd_call_id').value = call_id;
		}

		if (ext != '') {
			if (document.getElementById('vd_ext_from').value == '') {
				document.getElementById('vd_ext_from').value = ext;
				document.getElementById(ext).style.borderStyle = 'dotted';
				if (document.getElementById('vd_ext_to').value != '') {
					document.getElementById(document.getElementById('vd_ext_to').value).style.borderStyle = '';
					document.getElementById('vd_ext_to').value = '';
				}
			}
			else {
				document.getElementById('vd_ext_to').value = ext;
				if (document.getElementById('vd_ext_from').value != document.getElementById('vd_ext_to').value) {
					if (document.getElementById('vd_call_id').value != '') {
						cmd = get_transfer_cmd(document.getElementById('vd_call_id').value, document.getElementById('vd_ext_to').value); //transfer a call
					}
					else {
						cmd = get_originate_cmd(document.getElementById('vd_ext_from').value, document.getElementById('vd_ext_to').value); //originate a call
					}
					if (cmd != '') {
						//alert(cmd);
						send_cmd(cmd);
					}
				}
				virtual_drag_reset();
			}
		}
	}

	function virtual_drag_reset(vd_var) {
		if (!(vd_var === undefined)) {
			document.getElementById(vd_var).value = '';
		}
		else {
			document.getElementById('vd_call_id').value = '';
			if (document.getElementById('vd_ext_from').value != '') {
				document.getElementById(document.getElementById('vd_ext_from').value).style.borderStyle = '';
				document.getElementById('vd_ext_from').value = '';
			}
			if (document.getElementById('vd_ext_to').value != '') {
				document.getElementById(document.getElementById('vd_ext_to').value).style.borderStyle = '';
				document.getElementById('vd_ext_to').value = '';
			}
		}
	}

</script>

<style type="text/css">
	TABLE {
		border-spacing: 0px;
		border-collapse: collapse;
		border: none;
		}
	.op_autocomplete {
		position: absolute;
		z-index: 9999;
		margin: 0;
		padding: 0;
		list-style: none;
		background-color: #ffffff;
		border: 1px solid #cccccc;
		box-shadow: 0 2px 5px rgba(0, 0, 0, 0.3);
		cursor: pointer;
	}
	.op_autocomplete li {
		padding: 3px 8px;
		white-space: nowrap;
	}
	.op_autocomplete li.op_autocomplete_selected {
		background-color: #dbe5f0;
	}
</style>

<?php

//create simple array of users own extensions
unset($_SESSION['user']['extensions']);
if (is_array($_SESSION['user']['extension'])) {
	foreach ($_SESSION['user']['extension'] as $assigned_extensions) {
		$_SESSION['user']['extensions'][] = $assigned_extensions['user'];
	}
}

echo "<div id='ajax_response'></div>\n";
echo "<div id='cmd_response' style='display: none;'></div>\n";
echo "<br><br>\n";

//include the footer
	require_once "resources/footer.php";

?>