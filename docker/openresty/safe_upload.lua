-- Judges the files of one buffered upload before any byte of it reaches the origin. Verdicts follow
-- core/resources/contracts/security-verdicts.json: only "allowed" means every file was inspected and found clean.
local M = {}

local MAX_PARTS = 100
local MAX_PART_HEADER_BYTES = 8192
local SCAN_CHUNK_BYTES = 65536

-- Upload protocols that send one file over several requests, so no single request holds a whole file.
local SPLIT_HEADERS = {"content-range", "tus-resumable", "upload-offset", "upload-length", "x-goog-upload-protocol", "x-goog-upload-command", "x-upload-content-length"}
local SPLIT_ARGUMENTS = {"partnumber", "uploadid", "upload_id", "flowchunknumber", "resumablechunknumber", "dzchunkindex", "qqpartindex"}

local EXECUTABLE_MAGIC = {"MZ", "\127ELF", "\254\237\250\206", "\254\237\250\207", "\206\250\237\254", "\207\250\237\254", "\202\254\186\190", "dex\n", "#!"}

local KNOWN_TYPES = {
    png = {"\137PNG\r\n\26\n"}, jpg = {"\255\216\255"}, jpeg = {"\255\216\255"}, gif = {"GIF87a", "GIF89a"}, pdf = {"%PDF-"},
    zip = {"PK\3\4", "PK\5\6"}, docx = {"PK\3\4"}, xlsx = {"PK\3\4"}, pptx = {"PK\3\4"}, gz = {"\31\139"},
}

local function starts_with(data, prefix)
    return data:sub(1, #prefix) == prefix
end

function M.split_upload(headers, args)
    for _, name in ipairs(SPLIT_HEADERS) do
        if headers[name] ~= nil then return true end
    end
    local lowered = {}
    for name in pairs(args or {}) do lowered[tostring(name):lower()] = true end
    for _, name in ipairs(SPLIT_ARGUMENTS) do
        if lowered[name] then return true end
    end
    return tostring((args or {}).uploadType or ""):lower() == "resumable"
end

-- The parameters of a header value such as Content-Disposition. A repeated parameter is refused: the cell and the origin
-- could each believe a different one.
local function parameters(value)
    local found = {}
    local rest = value:match("^[^;]*(.*)$") or ""
    while rest ~= "" do
        local name, after = rest:match("^%s*;%s*([%w%*%-_]+)%s*=%s*(.*)$")
        if not name then
            if rest:match("^%s*;?%s*$") then return found end
            return nil
        end
        local text
        if after:sub(1, 1) == '"' then
            local index, out = 2, {}
            while true do
                local char = after:sub(index, index)
                if char == "" then return nil end
                if char == '"' then break end
                if char == "\\" and (after:sub(index + 1, index + 1) == '"' or after:sub(index + 1, index + 1) == "\\") then
                    index = index + 1
                    char = after:sub(index, index)
                end
                out[#out + 1] = char
                index = index + 1
            end
            text, rest = table.concat(out), after:sub(index + 1)
        else
            text = after:match("^([^;]*)")
            rest = after:sub(#text + 1)
            text = text:gsub("%s+$", "")
        end
        name = name:lower()
        if found[name] ~= nil then return nil end
        found[name] = text
    end
    return found
end

local function part_filename(disposition)
    local values = parameters(disposition)
    if not values then return nil, "malformed" end
    local extended = values["filename*"]
    if extended then
        local encoded = extended:match("^[%w%-]*'[%w%-]*'(.*)$")
        if not encoded then return nil, "malformed" end
        local decoded = encoded:gsub("%%(%x%x)", function(hex) return string.char(tonumber(hex, 16)) end)
        -- Both forms present and different is the same ambiguity as a repeated parameter.
        if values.filename and values.filename ~= decoded then return nil, "malformed" end
        return decoded
    end
    return values.filename
end

local function multipart_files(boundary, body)
    local delimiter = "--" .. boundary
    if not starts_with(body, delimiter) then return nil, "malformed" end
    local files, position, parts = {}, #delimiter + 1, 0
    while true do
        local marker = body:sub(position, position + 1)
        if marker == "--" then
            -- Anything but a line ending after the closing delimiter could be a second body to a lenient origin.
            local tail = body:sub(position + 2)
            if tail ~= "" and tail ~= "\r\n" then return nil, "malformed" end
            return files
        end
        if marker ~= "\r\n" then return nil, "malformed" end
        parts = parts + 1
        if parts > MAX_PARTS then return nil, "too_many_parts" end
        local header_end = body:find("\r\n\r\n", position, true)
        if not header_end or header_end - position > MAX_PART_HEADER_BYTES then return nil, "malformed" end
        local disposition, content_type
        for line in body:sub(position + 2, header_end + 1):gmatch("(.-)\r\n") do
            local name, value = line:match("^([%w!#$%%&'*+%-.^_`|~]+):%s*(.-)%s*$")
            if not name then return nil, "malformed" end
            name = name:lower()
            if name == "content-disposition" then
                if disposition then return nil, "malformed" end
                disposition = value
            elseif name == "content-type" then
                if content_type then return nil, "malformed" end
                content_type = value:lower()
            elseif name == "content-transfer-encoding" and value:lower() ~= "binary" and value:lower() ~= "8bit" and value:lower() ~= "7bit" then
                return nil, "unsupported_format"
            end
        end
        if not disposition then return nil, "malformed" end
        local filename, failure = part_filename(disposition)
        if failure then return nil, failure end
        if content_type and starts_with(content_type, "multipart/") then return nil, "unsupported_format" end
        local data_end = body:find("\r\n" .. delimiter, header_end + 4, true)
        if not data_end then return nil, "malformed" end
        if filename ~= nil then
            files[#files + 1] = {name = filename, data = body:sub(header_end + 4, data_end - 1)}
        end
        position = data_end + 2 + #delimiter
    end
end

-- The files a request carries: a list (possibly empty), or nil and why the cell cannot tell.
function M.files(content_type, body, raw)
    if raw then
        return body == "" and {} or {{name = "", data = body}}
    end
    local media = (content_type or ""):match("^%s*([^;%s]*)"):lower()
    if media == "multipart/form-data" then
        local values = parameters(content_type)
        local boundary = values and values.boundary
        if not boundary or boundary == "" or #boundary > 70 or boundary:find("[\r\n]") then return nil, "malformed" end
        return multipart_files(boundary, body)
    end
    if body == "" or media == "application/x-www-form-urlencoded" or media == "application/json" then return {} end
    return nil, "unsupported_format"
end

local function extensions(name)
    local base = name:match("([^/\\]*)$"):lower():gsub("[%s%.]+$", "")
    local found = {}
    for extension in base:gmatch("%.([^%.]+)") do found[#found + 1] = extension:gsub("[%s:].*$", "") end
    return found
end

local function listed(list, value)
    for _, entry in ipairs(list or {}) do
        if entry == value then return true end
    end
    return false
end

-- The policy checks that need no scanner. Returns nil when the files pass, or the reason they do not.
function M.judge(files, policy)
    if #files > policy.max_files then return "too_many_files" end
    local total = 0
    for _, file in ipairs(files) do
        total = total + #file.data
        if #file.data > policy.max_file_bytes then return "file_too_large" end
        if total > policy.max_total_bytes then return "upload_too_large" end
        if file.name:find("%z") then return "malformed" end
        local found = extensions(file.name)
        -- Every extension is checked, so "shell.php.jpg" cannot hide a denied one.
        for _, extension in ipairs(found) do
            if listed(policy.denied_extensions, extension) then return "denied_extension" end
        end
        local last = found[#found]
        if file.name ~= "" and policy.allowed_extensions and #policy.allowed_extensions > 0 and not listed(policy.allowed_extensions, last) then
            return "extension_not_allowed"
        end
        if policy.deny_executables then
            for _, magic in ipairs(EXECUTABLE_MAGIC) do
                if starts_with(file.data, magic) then return "executable" end
            end
        end
        local expected = last and KNOWN_TYPES[last]
        if expected then
            local matches = false
            for _, magic in ipairs(expected) do matches = matches or starts_with(file.data, magic) end
            if not matches then return "type_mismatch" end
        end
    end
    return nil
end

-- An archive may expand to this many times its own size, once it is past the floor.
local MAX_EXPANSION_RATIO, EXPANSION_FLOOR_BYTES = 100, 4 * 1048576

-- What a zip says it expands to, from its central directory. Nil for anything that is not a readable zip: clamd judges
-- those, and it enforces its own size limits whatever a zip declares.
local function declared_expansion(data)
    local record, from = nil, math.max(1, #data - 65557)
    while true do
        local found = data:find("PK\5\6", from, true)
        if not found then break end
        record, from = found, found + 1
    end
    if not record or record + 21 > #data then return nil end
    local function number(offset, size)
        local value = 0
        for index = size - 1, 0, -1 do value = value * 256 + data:byte(offset + index) end
        return value
    end
    local entries, offset, total = number(record + 10, 2), number(record + 16, 4) + 1, 0
    for _ = 1, math.min(entries, 2000) do
        if offset + 45 > #data or data:sub(offset, offset + 3) ~= "PK\1\2" then return nil end
        total = total + number(offset + 24, 4)
        offset = offset + 46 + number(offset + 28, 2) + number(offset + 30, 2) + number(offset + 32, 2)
    end
    return total
end

function M.expands_too_far(data)
    if data:sub(1, 4) ~= "PK\3\4" then return false end
    local total = declared_expansion(data)
    return total ~= nil and total > EXPANSION_FLOOR_BYTES and total > MAX_EXPANSION_RATIO * #data
end

local function length_prefix(size)
    return string.char(math.floor(size / 16777216) % 256, math.floor(size / 65536) % 256, math.floor(size / 256) % 256, size % 256)
end

-- One file over clamd's INSTREAM command on an already connected socket. Returns a verdict and a reason.
function M.scan(socket, data)
    local function broken(err)
        if err == "timeout" then return "timed_out", "scanner_timeout" end
        return "failed", "scanner_unavailable"
    end
    local ok, err = socket:send("zINSTREAM\0")
    if not ok then return broken(err) end
    for offset = 1, #data, SCAN_CHUNK_BYTES do
        local chunk = data:sub(offset, offset + SCAN_CHUNK_BYTES - 1)
        ok, err = socket:send(length_prefix(#chunk) .. chunk)
        if not ok then return broken(err) end
    end
    ok, err = socket:send(length_prefix(0))
    if not ok then return broken(err) end
    local reply, receive_error = socket:receiveuntil("\0")()
    if not reply then return broken(receive_error) end
    if reply:match("^stream: OK$") then return "allowed", "clean" end
    local signature = reply:match("^stream: (.+) FOUND$")
    if not signature then return "failed", "scanner_error" end
    -- clamd reports what it could not open or finish as a heuristic "finding". It is not malware, and it is not clean.
    if signature:find("^Heuristics%.Limits%.Exceeded") then return "unsupported", "archive_limit" end
    if signature:find("^Heuristics%.Encrypted") then return "unsupported", "encrypted_archive" end
    return "blocked", "malware"
end

-- What clamd says it is running: its version, its signature database number and when that database was built. clamd
-- prints the build time in its own clock, which is UTC in the shipped image. Returns nil when it does not answer.
function M.version(socket, parse_http_time)
    if not socket:send("zVERSION\0") then return nil end
    local reply = socket:receiveuntil("\0")()
    if not reply then return nil end
    local engine = reply:match("^ClamAV ([%w%.%-]+)")
    if not engine then return nil end
    local report = {engine = engine:sub(1, 20)}
    local number, weekday, month, day, clock, year = reply:match("^[^/]+/(%d+)/(%a+) (%a+) +(%d+) (%d+:%d+:%d+) (%d+)")
    if number then
        report.signatures = tonumber(number)
        report.signatures_at = parse_http_time(string.format("%s, %02d %s %s %s GMT", weekday, tonumber(day), month, year, clock))
    end
    return report
end

-- The whole decision for one request. scanner() returns a connected socket, or nil and an error.
function M.inspect(request, policy, scanner)
    if M.split_upload(request.headers, request.args) then return "unsupported", "split_upload" end
    local files, failure = M.files(request.headers["content-type"], request.body, policy.raw)
    if not files then return "unsupported", failure end
    if #files == 0 then return "skipped", "no_file" end
    local reason = M.judge(files, policy)
    if reason then return "blocked", reason end
    for _, file in ipairs(files) do
        if M.expands_too_far(file.data) then return "unsupported", "archive_limit" end
    end
    for _, file in ipairs(files) do
        local socket, err = scanner()
        if not socket then
            if err == "timeout" then return "timed_out", "scanner_timeout" end
            return "failed", "scanner_unavailable"
        end
        local verdict, detail = M.scan(socket, file.data)
        socket:close()
        if verdict ~= "allowed" then return verdict, detail end
    end
    return "allowed", "clean"
end

return M
