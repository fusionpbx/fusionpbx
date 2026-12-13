local xml = {}

function xml:new(o)
    o = o or {}
    setmetatable(o, self);
    self.__index = self;
    self.xml = {};
    return o;
end

function xml:append(data)
    table.insert(self.xml, data);
end

function xml:build()
    return table.concat(self.xml, "\n");
end

--escape the xml special characters and remove the $ used by freeswitch variables
function xml.sanitize(s)
    return (string.gsub(s, "[\"><&'$]", {
        ["&"] = "&amp;",
        ["<"] = "&lt;",
        [">"] = "&gt;",
        ['"'] = "&quot;",
        ["'"] = "&apos;",
        ["$"] = ""
    }))
end

--escape the xml special characters but keep the $ so freeswitch variables and
--regex menu keys are preserved; this mirrors the php xml::escape() helper
function xml.escape(s)
    return (string.gsub(s, "[\"><&']", {
        ["&"] = "&amp;",
        ["<"] = "&lt;",
        [">"] = "&gt;",
        ['"'] = "&quot;",
        ["'"] = "&apos;",
    }))
end

return xml;