--sanitize a caller id name or number for use in a FreeSWITCH dial string or API command
--
--the caller id name and number of an incoming call are controlled by the caller
--(for example the display name of a SIP INVITE). FreeSWITCH parses a dial string
--by splitting it at the separators , ; [ ] { } and by honoring quoted values, so
--a value that contains a quote or a separator can close the intended value and
--inject additional channel variables (for example api_hangup_hook) into the
--dial string; the injected variables are then executed when the call ends. this
--allows an unauthenticated caller to run API commands, for example lua with
--inline code, as the user that runs FreeSWITCH.
--
--the characters with a special meaning in a dial string are removed instead of
--escaped, because escaping is not reliable across FreeSWITCH versions. the
--caller id name is only used for display, so removing these characters keeps
--names readable: letters (including UTF-8), digits, spaces and most punctuation
--are preserved. the caller id number is restricted to the characters that are
--valid in a telephone number.
--
--a manual byte scan is used instead of gsub with a character class, because
--pattern classes for control characters are not reliable across all Lua builds
--(see resources.functions.shell_esc).

--keep all bytes of a caller id name except the control characters (0-31, 127)
--and the characters that are special in a FreeSWITCH dial string:
--" $ % ' , ; < = > [ \ ] { | }
	local function dial_string_name_is_kept(byte)
		if (byte <= 31 or byte == 127) then
			return false
		end
		if (byte == 34 or --"
				byte == 36 or --$
				byte == 37 or --%
				byte == 39 or --'
				byte == 44 or --,
				byte == 59 or --;
				byte == 60 or --<
				byte == 61 or --=
				byte == 62 or -->
				byte == 91 or --[
				byte == 92 or --\
				byte == 93 or --]
				byte == 123 or --{
				byte == 124 or --|
				byte == 125) then --}
			return false
		end
		return true
	end

--keep only the bytes that are valid in a telephone number:
--digits, letters and + - * # . _ @
	local function dial_string_number_is_kept(byte)
		if (byte >= 48 and byte <= 57 or --0-9
				byte >= 65 and byte <= 90 or --A-Z
				byte >= 97 and byte <= 122 or --a-z
				byte == 43 or --+
				byte == 42 or --*
				byte == 35 or --#
				byte == 45 or -- -
				byte == 46 or --.
				byte == 95 or --_
				byte == 64) then --@
			return true
		end
		return false
	end

--remove the bytes that are not kept from the value
	local function dial_string_filter(value, is_kept)
		local result = {}
		for index = 1, #value do
			if (is_kept(value:byte(index))) then
				table.insert(result, value:sub(index, index))
			end
		end
		return table.concat(result)
	end

--sanitize a caller id name for use in a FreeSWITCH dial string or API command
	function dial_string_name(value)
		if (value == nil) then
			return ''
		end
		return dial_string_filter(tostring(value), dial_string_name_is_kept)
	end

--sanitize a caller id number for use in a FreeSWITCH dial string or API command
	function dial_string_number(value)
		if (value == nil) then
			return ''
		end
		return dial_string_filter(tostring(value), dial_string_number_is_kept)
	end